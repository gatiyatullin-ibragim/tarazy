//! One sandboxed execution (brief 6.1).
//!
//! ```text
//! handler (root, single-threaded)
//!   │ clone(NEWUSER|NEWPID|NEWNS|NEWNET|NEWIPC|NEWUTS)
//!   ▼
//! init  = pid 1 of the new pid namespace, uid 0 *inside* (outside: uid_base+2·slot, no host privileges)
//!   builds the read-only view and pivot_root()s into it, then
//!   │ fork
//!   ▼
//! program  uid 1000 inside (outside: uid_base+2·slot+1), no capabilities, rlimits, seccomp, clean env
//! ```
//! When the program exits, init reports its wait status and exits; the end of pid 1 kills everything
//! left in the pid namespace, and `cgroup.kill` kills everything left in the cgroup.

use std::collections::HashMap;
use std::ffi::CString;
use std::fs::{self, File, OpenOptions};
use std::io::{Read, Write};
use std::os::fd::{AsRawFd, OwnedFd};
use std::os::unix::fs::{OpenOptionsExt, PermissionsExt, chown};
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};

use anyhow::Context as _;
use tarazy_sys as sys;

use crate::cgroup::{Hierarchy, RunCgroup, RunLimits};
use crate::config::Config;
use crate::language::{Manifest, within};
use crate::spec::{OutputFile, REPORT_SCHEMA, RunReport, Stage, Termination, ValidSpec, encode};

/// Inside the user namespace: init is root, the program is this uid/gid.
pub const SANDBOX_UID: u32 = 1000;
const MAX_ARTIFACT_BYTES: u64 = 64 * 1024 * 1024;
const POLL: Duration = Duration::from_millis(5);

/// A request that is well-formed but not acceptable for this language/stage.
#[derive(Debug, thiserror::Error)]
pub enum Refusal {
    #[error("unknown language {0:?}")]
    Language(String),
    #[error("language {0:?} has no {1:?} stage")]
    Stage(String, Stage),
    #[error("limits exceed the ceilings of this language stage")]
    Limits,
    #[error("artifact {0:?} is not declared by the language manifest")]
    Artifact(String),
}

/// Paths and ids of one run.
struct Run<'a> {
    config: &'a Config,
    dir: PathBuf,
    work: PathBuf,
    io: PathBuf,
    init_id: u32,
    user_id: u32,
}

impl Run<'_> {
    fn mounts(&self) -> [&Path; 2] {
        [&self.work, &self.io]
    }
}

/// Unmounts and removes the run's directories even when the run fails half-way.
struct Cleanup<'a> {
    run: &'a Run<'a>,
    cgroup: Option<RunCgroup>,
}

impl Drop for Cleanup<'_> {
    fn drop(&mut self) {
        if let Some(cg) = self.cgroup.take()
            && let Err(e) = cg.remove()
        {
            eprintln!("sandbox-runner: removing {}: {e}", cg.path.display());
        }
        for m in self.run.mounts() {
            if m.exists()
                && let Err(e) = sys::umount2(m, libc::MNT_DETACH)
            {
                eprintln!("sandbox-runner: umount {}: {e}", m.display());
            }
        }
        if let Err(e) = fs::remove_dir_all(&self.run.dir) {
            eprintln!("sandbox-runner: removing {}: {e}", self.run.dir.display());
        }
    }
}

/// Removes run directories and mounts left by a crashed runner. Returns their names.
pub fn cleanup_stale_dirs(config: &Config) -> std::io::Result<Vec<String>> {
    let mut removed = Vec::new();
    fs::create_dir_all(&config.runs_dir)?;
    for entry in fs::read_dir(&config.runs_dir)? {
        let dir = entry?.path();
        for m in ["work", "io"] {
            let p = dir.join(m);
            // Not mounted (EINVAL) or already gone (ENOENT) are both fine for a stale directory.
            match sys::umount2(&p, libc::MNT_DETACH) {
                Ok(()) => {}
                Err(e) if matches!(e.raw_os_error(), Some(libc::EINVAL | libc::ENOENT)) => {}
                Err(e) => return Err(e),
            }
        }
        fs::remove_dir_all(&dir)?;
        removed.push(
            dir.file_name()
                .map_or_else(String::new, |n| n.to_string_lossy().into_owned()),
        );
    }
    Ok(removed)
}

fn random_id() -> String {
    let bytes: [u8; 12] = rand::random();
    bytes.iter().fold(String::with_capacity(24), |mut s, b| {
        use std::fmt::Write as _;
        let _ = write!(s, "{b:02x}");
        s
    })
}

fn mount_tmpfs(target: &Path, size_kib: u64, inodes: u64, mode: u32, owner: u32) -> std::io::Result<()> {
    fs::create_dir(target)?;
    let data = format!("size={size_kib}k,nr_inodes={inodes},mode={mode:o},uid={owner},gid={owner}");
    sys::mount(
        Some(Path::new("tmpfs")),
        target,
        Some("tmpfs"),
        libc::MS_NOSUID | libc::MS_NODEV,
        Some(&data),
    )
}

fn write_owned(path: &Path, bytes: &[u8], mode: u32, owner: u32) -> std::io::Result<()> {
    let mut f = OpenOptions::new().write(true).create_new(true).mode(mode).open(path)?;
    f.write_all(bytes)?;
    chown(path, Some(owner), Some(owner))?;
    fs::set_permissions(path, fs::Permissions::from_mode(mode))
}

/// Reads at most `limit` bytes; the bool tells whether the file was longer.
/// A missing file (init failed before creating it) reads as empty.
fn read_capped(path: &Path, limit: u64) -> std::io::Result<(Vec<u8>, bool)> {
    let f = match File::open(path) {
        Ok(f) => f,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok((Vec::new(), false)),
        Err(e) => return Err(e),
    };
    let len = f.metadata()?.len();
    let mut buf = Vec::new();
    f.take(limit).read_to_end(&mut buf)?;
    Ok((buf, len > limit))
}

/// Opens a file the sandboxed program may have tampered with: no symlinks, no FIFOs, regular files only.
fn read_artifact(path: &Path) -> std::io::Result<Option<(Vec<u8>, bool)>> {
    let f = match OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_NOFOLLOW | libc::O_NONBLOCK)
        .open(path)
    {
        Ok(f) => f,
        Err(e) if matches!(e.raw_os_error(), Some(libc::ENOENT | libc::ELOOP)) => return Ok(None),
        Err(e) => return Err(e),
    };
    let meta = f.metadata()?;
    if !meta.is_file() || meta.len() > MAX_ARTIFACT_BYTES {
        return Ok(None);
    }
    let mut buf = Vec::with_capacity(meta.len() as usize);
    f.take(MAX_ARTIFACT_BYTES).read_to_end(&mut buf)?;
    Ok(Some((buf, meta.permissions().mode() & 0o111 != 0)))
}

/// Checks the request against the manifest, then executes it in CPU slot `slot`.
pub fn execute(
    config: &Config,
    hierarchy: &Hierarchy,
    manifests: &HashMap<String, Manifest>,
    spec: &ValidSpec,
    slot: usize,
) -> Result<RunReport, Refusal> {
    let manifest = manifests
        .get(&spec.language)
        .ok_or_else(|| Refusal::Language(spec.language.clone()))?;
    let stage = manifest
        .stage(spec.stage)
        .ok_or_else(|| Refusal::Stage(spec.language.clone(), spec.stage))?;
    if !within(&spec.limits, &stage.max) {
        return Err(Refusal::Limits);
    }
    if let Some(a) = spec.artifacts.iter().find(|a| !stage.artifacts.contains(a)) {
        return Err(Refusal::Artifact(a.clone()));
    }
    let (init_id, user_id) = config.slot_ids(slot);
    let dir = config.runs_dir.join(random_id());
    let run = Run {
        config,
        work: dir.join("work"),
        io: dir.join("io"),
        dir,
        init_id,
        user_id,
    };
    Ok(match run_prepared(&run, hierarchy, stage, spec, config.cpus[slot]) {
        Ok(report) => report,
        Err(e) => RunReport::internal_error(format!("{e:#}")),
    })
}

#[allow(
    clippy::too_many_lines,
    reason = "one linear sequence: prepare, release, watch, account, collect"
)]
fn run_prepared(
    run: &Run<'_>,
    hierarchy: &Hierarchy,
    stage: &crate::language::StageConfig,
    spec: &ValidSpec,
    cpu: u32,
) -> anyhow::Result<RunReport> {
    let c = run.config;
    fs::create_dir(&run.dir).with_context(|| format!("creating {}", run.dir.display()))?;
    let mut cleanup = Cleanup { run, cgroup: None };

    let out_kib = u64::from(spec.limits.output_kib);
    mount_tmpfs(&run.work, c.disk_kib, c.inodes, 0o755, run.user_id).context("mounting /work tmpfs")?;
    let io_kib = 2 * out_kib + (spec.stdin.len() as u64).div_ceil(1024) + 64;
    mount_tmpfs(&run.io, io_kib, 16, 0o700, run.init_id).context("mounting io tmpfs")?;
    for (name, bytes, exec) in &spec.files {
        write_owned(
            &run.work.join(name),
            bytes,
            if *exec { 0o755 } else { 0o644 },
            run.user_id,
        )
        .with_context(|| format!("writing {name}"))?;
    }
    write_owned(&run.io.join("stdin"), &spec.stdin, 0o600, run.init_id).context("writing stdin")?;

    let cg = RunCgroup::create(
        hierarchy,
        run.dir.file_name().and_then(|n| n.to_str()).unwrap_or("run"),
        RunLimits {
            memory_bytes: spec.limits.memory_kib * 1024,
            pids: stage.pids,
            cpu,
        },
    )
    .context("creating the run cgroup")?;
    let cg = cleanup.cgroup.insert(cg);

    let child = ChildPlan::new(run, stage, spec)?;
    let (go_r, go_w) = sys::pipe()?;
    let (err_r, err_w) = sys::pipe()?;
    let (rep_r, rep_w) = sys::pipe()?;
    let flags = libc::CLONE_NEWUSER
        | libc::CLONE_NEWPID
        | libc::CLONE_NEWNS
        | libc::CLONE_NEWNET
        | libc::CLONE_NEWIPC
        | libc::CLONE_NEWUTS;
    let pid = match sys::clone_namespaces(flags)? {
        sys::Forked::Child => {
            drop((go_w, err_r, rep_r));
            sandbox_init(&child, go_r, err_w, rep_w)
        }
        sys::Forked::Parent(pid) => pid,
    };
    drop((go_r, err_w, rep_w));

    // The child waits on `go` until it is inside the cgroup and its id maps exist.
    let setup = (|| -> std::io::Result<()> {
        cg.add(pid)?;
        let map = format!("0 {} 1\n{SANDBOX_UID} {} 1\n", run.init_id, run.user_id);
        fs::write(format!("/proc/{pid}/uid_map"), &map)?;
        fs::write(format!("/proc/{pid}/gid_map"), &map)?;
        Ok(())
    })();
    if let Err(e) = setup {
        // SIGKILL cannot be caught; the child is ours and has not been reaped yet.
        sys::kill(pid, libc::SIGKILL)?;
        sys::wait_pid(pid, false)?;
        anyhow::bail!("preparing the sandbox: {e}");
    }

    let started = Instant::now();
    File::from(go_w).write_all(b"g")?;
    let cpu_limit = u64::from(spec.limits.cpu_ms) * 1000;
    let wall_limit = Duration::from_millis(u64::from(spec.limits.wall_ms));
    let mut killed: Option<Termination> = None;
    let exit = loop {
        if let Some(exit) = sys::wait_pid(pid, true)? {
            break exit;
        }
        if killed.is_none() {
            if cg.cpu_usec()? >= cpu_limit {
                killed = Some(Termination::CpuLimit);
            } else if started.elapsed() >= wall_limit {
                killed = Some(Termination::WallLimit);
            }
            if killed.is_some() {
                cg.kill()?;
            }
        }
        std::thread::sleep(POLL);
    };
    let wall = started.elapsed();
    cg.kill()?;

    let cpu_usec = cg.cpu_usec().context("cpu.stat")?;
    let memory = cg.memory_peak().context("memory.peak")?;
    let oom_killed = cg.oom_kills().context("memory.events")? > 0;
    let pids_limit_hit = cg.pids_limit_events().context("pids.events")? > 0;

    let mut setup_error = String::new();
    File::from(err_r).read_to_string(&mut setup_error)?;
    let mut status = String::new();
    File::from(rep_r).read_to_string(&mut status)?;

    let program_status = status
        .strip_prefix("status ")
        .and_then(|s| s.trim().parse::<i32>().ok());
    let termination = if let Some(k) = killed {
        k
    } else if !setup_error.is_empty() {
        Termination::InternalError {
            message: setup_error.trim().to_owned(),
        }
    } else if let Some(raw) = program_status {
        let e = sys::Exit { pid, status: raw };
        match (e.code(), e.signal()) {
            (Some(code), _) => Termination::Exited { code },
            (_, Some(signal)) => Termination::Signaled { signal },
            _ => Termination::InternalError {
                message: format!("unexpected wait status {raw}"),
            },
        }
    } else if oom_killed {
        // The OOM killer took init itself: still the program's memory use.
        Termination::Signaled { signal: libc::SIGKILL }
    } else {
        Termination::InternalError {
            message: format!("sandbox init ended without a report ({exit:?})"),
        }
    };

    let limit_bytes = out_kib * 1024;
    let (stdout, out_cut) = read_capped(&run.io.join("stdout"), limit_bytes).context("reading stdout")?;
    let (stderr, err_cut) = read_capped(&run.io.join("stderr"), limit_bytes).context("reading stderr")?;
    let output_limit_hit = out_cut
        || err_cut
        || stdout.len() as u64 >= limit_bytes
        || matches!(termination, Termination::Signaled { signal } if signal == libc::SIGXFSZ);

    let mut artifacts = Vec::new();
    if termination == (Termination::Exited { code: 0 }) {
        for name in &spec.artifacts {
            if let Some((bytes, executable)) = read_artifact(&run.work.join(name))? {
                artifacts.push(OutputFile {
                    name: name.clone(),
                    content_b64: encode(&bytes),
                    executable,
                });
            }
        }
    }
    drop(cleanup);

    Ok(RunReport {
        schema: REPORT_SCHEMA.into(),
        termination,
        oom_killed,
        pids_limit_hit,
        output_limit_hit,
        cpu_us: cpu_usec,
        wall_us: wall.as_micros() as u64,
        memory_kib: memory / 1024,
        stdout_b64: encode(&stdout),
        stderr_b64: encode(&stderr),
        artifacts,
    })
}

/// Everything the forked processes need, prepared (allocated) before the fork.
struct ChildPlan {
    rootfs: PathBuf,
    work: PathBuf,
    io: PathBuf,
    tmp_kib: u64,
    argv: Vec<CString>,
    env: Vec<CString>,
    seccomp: Vec<sys::SockFilter>,
    cpu_ms: u64,
    /// `RLIMIT_FSIZE`. Run stage: the output limit, so endless output ends with SIGXFSZ (OLE). Compile
    /// stage: the disk size, so the linker can write the binary; compiler output is bounded by the io tmpfs.
    file_bytes: u64,
    memory_bytes: u64,
}

impl ChildPlan {
    fn new(run: &Run<'_>, stage: &crate::language::StageConfig, spec: &ValidSpec) -> anyhow::Result<Self> {
        let cs = |s: &str| CString::new(s).map_err(|_| anyhow::anyhow!("NUL byte in {s:?}"));
        let mut env = vec![
            cs("PATH=/usr/local/bin:/usr/bin:/bin")?,
            cs("HOME=/work")?,
            cs("LANG=C.UTF-8")?,
            cs("TMPDIR=/tmp")?,
        ];
        for e in &stage.env {
            env.push(cs(e)?);
        }
        Ok(Self {
            rootfs: run.config.rootfs.clone(),
            work: run.work.clone(),
            io: run.io.clone(),
            tmp_kib: run.config.tmp_kib,
            argv: stage.argv.iter().map(|a| cs(a)).collect::<anyhow::Result<_>>()?,
            env,
            seccomp: stage.profile.program(),
            cpu_ms: u64::from(spec.limits.cpu_ms),
            file_bytes: match spec.stage {
                Stage::Run => u64::from(spec.limits.output_kib) * 1024,
                Stage::Compile => run.config.disk_kib * 1024,
            },
            memory_bytes: spec.limits.memory_kib * 1024,
        })
    }
}

/// Writes a setup error for the runner and ends the process. Never returns.
fn fail(err: &OwnedFd, what: &str, e: &dyn std::fmt::Display) -> ! {
    // A failed write cannot be reported anywhere else; the runner then reports "no report".
    let _ = File::from(err.try_clone().unwrap_or_else(|_| sys::exit_now(125)))
        .write_all(format!("{what}: {e:#}").as_bytes());
    sys::exit_now(126)
}

/// pid 1 inside the sandbox. Runs only our code; never returns.
#[allow(
    clippy::needless_pass_by_value,
    reason = "the descriptors are owned so that they close when init exits"
)]
fn sandbox_init(plan: &ChildPlan, go: OwnedFd, err: OwnedFd, report: OwnedFd) -> ! {
    macro_rules! must {
        ($e:expr, $what:expr) => {
            match $e {
                Ok(v) => v,
                Err(e) => fail(&err, $what, &e),
            }
        };
    }
    must!(sys::set_parent_death_signal(libc::SIGKILL), "pdeathsig");
    let mut byte = [0u8; 1];
    if !matches!(File::from(go).read(&mut byte), Ok(1)) {
        sys::exit_now(125); // the runner went away before releasing us
    }
    // Until now this process kept the host uid it was cloned with, which is not in the id map. Becoming
    // uid 0 *inside* moves it to the slot's unprivileged outside id (uid_base + 2·slot).
    must!(sys::set_gid(0), "setgid 0");
    must!(sys::clear_groups(), "setgroups");
    must!(sys::set_uid(0), "setuid 0");
    must!(sys::unshare(libc::CLONE_NEWCGROUP), "unshare cgroup");
    must!(sys::set_dumpable(false), "dumpable");
    must!(build_root(plan), "building the sandbox root");

    let stdin = must!(File::open(plan.io.join("stdin")), "stdin");
    let open_out = |name: &str| {
        OpenOptions::new()
            .write(true)
            .create_new(true)
            .mode(0o600)
            .open(plan.io.join(name))
    };
    let stdout = must!(open_out("stdout"), "stdout");
    let stderr = must!(open_out("stderr"), "stderr");

    must!(std::env::set_current_dir(&plan.rootfs), "chdir rootfs");
    must!(sys::pivot_root(Path::new("."), Path::new(".")), "pivot_root");
    must!(sys::umount2(Path::new("."), libc::MNT_DETACH), "detach old root");
    must!(std::env::set_current_dir("/work"), "chdir /work");
    must!(sys::sethostname("sandbox"), "sethostname");

    let program = match must!(sys::fork(), "fork") {
        sys::Forked::Child => program(plan, &stdin, &stdout, &stderr, &err),
        sys::Forked::Parent(pid) => pid,
    };
    drop((stdin, stdout, stderr));
    // Reap everything (orphans are re-parented to pid 1) until the program itself ends.
    loop {
        match sys::wait_pid(-1, false) {
            Ok(Some(e)) if e.pid == program => {
                let _ = File::from(report).write_all(format!("status {}\n", e.status).as_bytes());
                sys::exit_now(0);
            }
            Ok(_) => {}
            Err(e) => fail(&err, "wait", &e),
        }
    }
}

fn build_root(plan: &ChildPlan) -> anyhow::Result<()> {
    let root = &plan.rootfs;
    sys::mount(None, Path::new("/"), None, libc::MS_REC | libc::MS_PRIVATE, None).context("step 1")?;
    sys::mount(Some(root), root, None, libc::MS_BIND | libc::MS_REC, None).context("step 2")?;
    let keep = sys::mount_flags(root).context("step 3")?;
    let ro = libc::MS_BIND | libc::MS_REMOUNT | libc::MS_RDONLY | libc::MS_NOSUID | libc::MS_NODEV;
    sys::mount(None, root, None, ro | keep, None).context("step 4")?;

    sys::mount(Some(&plan.work), &root.join("work"), None, libc::MS_BIND, None).context("step 5")?;
    let tmp = format!("size={}k,nr_inodes=1024,mode=1777", plan.tmp_kib);
    sys::mount(
        Some(Path::new("tmpfs")),
        &root.join("tmp"),
        Some("tmpfs"),
        libc::MS_NOSUID | libc::MS_NODEV | libc::MS_NOEXEC,
        Some(&tmp),
    )
    .context("step 6")?;

    let dev = root.join("dev");
    sys::mount(
        Some(Path::new("tmpfs")),
        &dev,
        Some("tmpfs"),
        libc::MS_NOSUID | libc::MS_NOEXEC,
        Some("size=64k,mode=755"),
    )
    .context("step 7")?;
    for name in ["null", "zero", "random", "urandom"] {
        let node = dev.join(name);
        File::create(&node).context("step 8")?;
        sys::mount(Some(&Path::new("/dev").join(name)), &node, None, libc::MS_BIND, None).context("step 9")?;
    }
    for (link, target) in [
        ("fd", "/proc/self/fd"),
        ("stdin", "/proc/self/fd/0"),
        ("stdout", "/proc/self/fd/1"),
        ("stderr", "/proc/self/fd/2"),
    ] {
        std::os::unix::fs::symlink(target, dev.join(link)).context("step 10")?;
    }
    sys::mount(
        None,
        &dev,
        None,
        libc::MS_REMOUNT | libc::MS_RDONLY | libc::MS_NOSUID | libc::MS_NOEXEC,
        None,
    )
    .context("step 11")?;

    sys::mount(
        Some(Path::new("proc")),
        &root.join("proc"),
        Some("proc"),
        libc::MS_NOSUID | libc::MS_NODEV | libc::MS_NOEXEC,
        Some("hidepid=invisible"),
    )
    .context("mount /proc")?;
    Ok(())
}

/// The sandboxed program's last steps before `execve`. Never returns.
fn program(plan: &ChildPlan, stdin: &File, stdout: &File, stderr: &File, err: &OwnedFd) -> ! {
    for (fd, target, what) in [
        (stdin.as_raw_fd(), 0, "dup stdin"),
        (stdout.as_raw_fd(), 1, "dup stdout"),
        (stderr.as_raw_fd(), 2, "dup stderr"),
        (err.as_raw_fd(), 3, "dup err"),
    ] {
        if let Err(e) = sys::dup2(fd, target) {
            fail(err, what, &e);
        }
    }
    // From here on the error pipe is fd 3 (close-on-exec); every other descriptor is closed.
    macro_rules! must {
        ($e:expr, $what:expr) => {
            if let Err(e) = $e {
                // Nothing else can carry the message; the runner reports a missing status as IE.
                let _ = sys::write_fd(3, format!("{}: {e}", $what).as_bytes());
                sys::exit_now(126)
            }
        };
    }
    must!(sys::set_cloexec(3), "cloexec err");
    must!(sys::close_fds_from(4), "close fds");
    must!(sys::set_parent_death_signal(libc::SIGKILL), "pdeathsig");

    let cpu_s = plan.cpu_ms.div_ceil(1000) + 1;
    for (res, soft, hard) in [
        (libc::RLIMIT_FSIZE, plan.file_bytes, plan.file_bytes),
        (libc::RLIMIT_NOFILE, 64, 64),
        (libc::RLIMIT_CORE, 0, 0),
        (libc::RLIMIT_MEMLOCK, 0, 0),
        (libc::RLIMIT_MSGQUEUE, 0, 0),
        (libc::RLIMIT_STACK, plan.memory_bytes, plan.memory_bytes),
        // Backstop only: the runner measures CPU on the whole cgroup and kills at the exact limit.
        (libc::RLIMIT_CPU, cpu_s, cpu_s + 1),
    ] {
        must!(sys::set_rlimit(res, soft, hard), "rlimit");
    }
    must!(sys::clear_groups(), "setgroups");
    must!(sys::set_gid(SANDBOX_UID), "setgid");
    must!(sys::drop_capabilities(), "drop capabilities");
    must!(sys::set_uid(SANDBOX_UID), "setuid");
    must!(sys::install_seccomp(&plan.seccomp), "seccomp");
    let e = sys::execve(&plan.argv[0], &plan.argv, &plan.env);
    let _ = sys::write_fd(3, format!("execve {:?}: {e}", plan.argv[0]).as_bytes());
    sys::exit_now(127)
}
