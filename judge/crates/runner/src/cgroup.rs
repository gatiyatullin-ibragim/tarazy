//! cgroups v2 for runs: limits, accounting and guaranteed cleanup.
//!
//! Layout under the runner's own cgroup `R` (a systemd unit with `Delegate=yes`, or the container root):
//! ```text
//! R/                 controllers enabled in subtree_control, no processes ("no internal processes" rule)
//! ├── supervisor/    the runner itself and its connection handlers
//! └── runs/          controllers enabled again
//!     └── <run-id>/  one sandboxed run: memory.max, memory.swap.max=0, pids.max, cpu.max, cpuset.cpus
//! ```

use std::fs;
use std::io;
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};

const CONTROLLERS: [&str; 4] = ["cpu", "cpuset", "memory", "pids"];

#[derive(Debug, Clone)]
pub struct Hierarchy {
    pub runs: PathBuf,
}

fn write(path: &Path, value: &str) -> io::Result<()> {
    fs::write(path, value).map_err(|e| io::Error::new(e.kind(), format!("{}: {e}", path.display())))
}

fn own_cgroup() -> io::Result<PathBuf> {
    let text = fs::read_to_string("/proc/self/cgroup")?;
    let rel = text
        .lines()
        .find_map(|l| l.strip_prefix("0::"))
        .ok_or_else(|| io::Error::other("not on a cgroups v2 unified hierarchy"))?;
    let own = Path::new("/sys/fs/cgroup").join(rel.trim_start_matches('/'));
    // A runner restarted from a process that already sits in `R/supervisor/` (an earlier runner moved
    // it there) must still use `R`, or it would nest a new hierarchy and miss the stale runs in `R/runs`.
    Ok(match (own.file_name(), own.parent()) {
        (Some(name), Some(parent)) if name == "supervisor" && parent.join("runs").is_dir() => parent.to_path_buf(),
        _ => own,
    })
}

fn enable_controllers(dir: &Path) -> io::Result<()> {
    for c in CONTROLLERS {
        write(&dir.join("cgroup.subtree_control"), &format!("+{c}"))?;
    }
    Ok(())
}

impl Hierarchy {
    /// Moves every process of the runner's cgroup into `supervisor/`, then enables the controllers.
    pub fn setup() -> io::Result<Self> {
        let own = own_cgroup()?;
        let supervisor = own.join("supervisor");
        fs::create_dir_all(&supervisor)?;
        // Controllers can be enabled only when the cgroup itself holds no process ("no internal
        // processes"). Processes started concurrently (by a wrapper script, say) can land there between
        // the move and the write, so retry a few times.
        let mut attempt = 0;
        loop {
            let procs = fs::read_to_string(own.join("cgroup.procs"))?;
            for pid in procs.split_whitespace() {
                match fs::write(supervisor.join("cgroup.procs"), pid) {
                    Ok(()) => {}
                    // The process exited meanwhile, or is a kernel thread that cannot move: nothing to do.
                    Err(e) if matches!(e.raw_os_error(), Some(libc::ESRCH | libc::EINVAL)) => {}
                    Err(e) => return Err(io::Error::new(e.kind(), format!("moving pid {pid}: {e}"))),
                }
            }
            match enable_controllers(&own) {
                Err(e) if e.kind() == io::ErrorKind::ResourceBusy && attempt < 50 => {
                    attempt += 1;
                    std::thread::sleep(std::time::Duration::from_millis(10));
                }
                other => break other?,
            }
        }
        let runs = own.join("runs");
        fs::create_dir_all(&runs)?;
        enable_controllers(&runs)?;
        Ok(Self { runs })
    }

    /// Kills and removes run cgroups left by a previous runner process. Returns their names.
    pub fn cleanup_stale(&self) -> io::Result<Vec<String>> {
        let mut removed = Vec::new();
        for entry in fs::read_dir(&self.runs)? {
            let entry = entry?;
            if entry.file_type()?.is_dir() {
                RunCgroup { path: entry.path() }.remove()?;
                removed.push(entry.file_name().to_string_lossy().into_owned());
            }
        }
        Ok(removed)
    }
}

/// Settings of one run's cgroup.
#[derive(Debug, Clone, Copy)]
pub struct RunLimits {
    pub memory_bytes: u64,
    pub pids: u32,
    pub cpu: u32,
}

#[derive(Debug)]
pub struct RunCgroup {
    pub path: PathBuf,
}

fn read_key(path: &Path, key: &str) -> io::Result<u64> {
    let text = fs::read_to_string(path)?;
    text.lines()
        .find_map(|l| l.strip_prefix(key).and_then(|v| v.strip_prefix(' ')))
        .and_then(|v| v.trim().parse().ok())
        .ok_or_else(|| io::Error::other(format!("{key} missing in {}", path.display())))
}

impl RunCgroup {
    pub fn create(h: &Hierarchy, id: &str, limits: RunLimits) -> io::Result<Self> {
        let path = h.runs.join(id);
        fs::create_dir(&path)?;
        let cg = Self { path };
        let p = &cg.path;
        write(&p.join("memory.max"), &limits.memory_bytes.to_string())?;
        write(&p.join("memory.swap.max"), "0")?;
        write(&p.join("pids.max"), &limits.pids.to_string())?;
        write(&p.join("cpu.max"), "100000 100000")?;
        write(&p.join("cpuset.cpus"), &limits.cpu.to_string())?;
        Ok(cg)
    }

    pub fn add(&self, pid: libc::pid_t) -> io::Result<()> {
        write(&self.path.join("cgroup.procs"), &pid.to_string())
    }

    /// CPU time of everything in the cgroup, user and system, in microseconds.
    pub fn cpu_usec(&self) -> io::Result<u64> {
        read_key(&self.path.join("cpu.stat"), "usage_usec")
    }

    pub fn memory_peak(&self) -> io::Result<u64> {
        fs::read_to_string(self.path.join("memory.peak"))?
            .trim()
            .parse()
            .map_err(io::Error::other)
    }

    pub fn oom_kills(&self) -> io::Result<u64> {
        read_key(&self.path.join("memory.events"), "oom_kill")
    }

    pub fn pids_limit_events(&self) -> io::Result<u64> {
        read_key(&self.path.join("pids.events"), "max")
    }

    /// `cgroup.kill`: SIGKILL to every process in the cgroup, including ones forked during the kill.
    pub fn kill(&self) -> io::Result<()> {
        write(&self.path.join("cgroup.kill"), "1")
    }

    pub fn populated(&self) -> io::Result<bool> {
        Ok(read_key(&self.path.join("cgroup.events"), "populated")? != 0)
    }

    /// Kills everything, waits until the cgroup is empty, removes it. Idempotent.
    pub fn remove(&self) -> io::Result<()> {
        if !self.path.exists() {
            return Ok(());
        }
        self.kill()?;
        let deadline = Instant::now() + Duration::from_secs(5);
        while self.populated()? {
            if Instant::now() > deadline {
                return Err(io::Error::other(format!(
                    "{} still populated after cgroup.kill",
                    self.path.display()
                )));
            }
            std::thread::sleep(Duration::from_millis(2));
        }
        loop {
            match fs::remove_dir(&self.path) {
                Ok(()) => return Ok(()),
                Err(e) if e.raw_os_error() == Some(libc::EBUSY) && Instant::now() < deadline => {
                    std::thread::sleep(Duration::from_millis(2));
                }
                Err(e) => return Err(e),
            }
        }
    }
}
