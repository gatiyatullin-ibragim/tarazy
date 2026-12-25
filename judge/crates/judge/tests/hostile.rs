//! Brief 6.5: the hostile suite. Every case checks three things:
//! 1. the verdict is the right one;
//! 2. nothing is left: no process with a sandbox uid, no run cgroup, no run directory or mount;
//! 3. an ordinary A+B submission running at the same time on another slot is judged OK, quickly.
//!
//! Runs inside the privileged judge container with sandbox-runner started by `scripts/in-container.sh`
//! (`make judge-hostile`), one test at a time so the leftover checks see only the test's own runs.

#![cfg(all(target_os = "linux", feature = "hostile"))]

use std::collections::HashMap;
use std::fmt::Write as _;
use std::path::{Path, PathBuf};
use std::sync::OnceLock;
use std::time::{Duration, Instant};

use tarazy_judge::pipeline::{self, Check, Options, Outcome, TestCase, call};
use tarazy_judge::verdict::{Checker, Verdict};
use tarazy_runner::language::Manifest;
use tarazy_runner::spec::{self, InputFile, SPEC_SCHEMA};
use tarazy_runner::{Limits, RunReport, RunSpec, Stage, Termination};

const RUNS_CGROUP: &str = "/sys/fs/cgroup/runs";
const RUNS_DIR: &str = "/var/lib/tarazy/runs";
const UID_BASE: u32 = 200_000;
const LIMITS: Limits = Limits {
    cpu_ms: 1000,
    wall_ms: 3000,
    memory_kib: 256 * 1024,
    output_kib: 1024,
};

fn socket() -> PathBuf {
    std::env::var_os("TARAZY_SOCKET").map_or_else(|| PathBuf::from("/run/tarazy/runner.sock"), PathBuf::from)
}

fn manifests() -> &'static HashMap<String, Manifest> {
    static M: OnceLock<HashMap<String, Manifest>> = OnceLock::new();
    M.get_or_init(|| tarazy_runner::language::load_all(Path::new("/etc/tarazy/languages")).expect("manifests"))
}

fn judge_with(lang: &str, source: &str, input: &str, answer: &str, limits: Limits) -> Outcome {
    let tests = vec![TestCase {
        name: "t".into(),
        input: input.into(),
        answer: answer.into(),
    }];
    pipeline::judge(
        &Options {
            socket: &socket(),
            manifests: manifests(),
            language: lang,
            source: source.as_bytes(),
            tests: &tests,
            limits,
            checker: Check::Builtin(Checker::Tokens),
            stop_on_first_failure: true,
        },
        &mut |_| {},
    )
    .expect("judge")
}

fn judge(lang: &str, source: &str) -> Outcome {
    judge_with(lang, source, "", "x", LIMITS)
}

fn raw_run(lang: &str, source: &str, limits: Limits) -> RunReport {
    let m = &manifests()[lang];
    call(
        &socket(),
        &RunSpec {
            schema: SPEC_SCHEMA.into(),
            language: lang.into(),
            stage: Stage::Run,
            limits,
            files: vec![InputFile {
                name: m.source.clone(),
                content_b64: spec::encode(source.as_bytes()),
                executable: false,
            }],
            stdin_b64: String::new(),
            artifacts: vec![],
        },
    )
    .expect("run")
}

const APLUSB: &str = "#include <cstdio>\nint main(){long long a,b;if(std::scanf(\"%lld %lld\",&a,&b)!=2)return 1;std::printf(\"%lld\\n\",a+b);}\n";

/// The neighbour's compiled binary, built once.
fn neighbour_binary() -> &'static Vec<InputFile> {
    static B: OnceLock<Vec<InputFile>> = OnceLock::new();
    B.get_or_init(|| {
        let m = &manifests()["cpp20-gcc"];
        let c = m.compile.as_ref().expect("compile stage");
        let r = call(
            &socket(),
            &RunSpec {
                schema: SPEC_SCHEMA.into(),
                language: "cpp20-gcc".into(),
                stage: Stage::Compile,
                limits: c.max,
                files: vec![InputFile {
                    name: m.source.clone(),
                    content_b64: spec::encode(APLUSB.as_bytes()),
                    executable: false,
                }],
                stdin_b64: String::new(),
                artifacts: c.artifacts.clone(),
            },
        )
        .expect("compile neighbour");
        assert_eq!(
            r.termination,
            Termination::Exited { code: 0 },
            "neighbour did not compile"
        );
        r.artifacts
            .into_iter()
            .map(|a| InputFile {
                name: a.name,
                content_b64: a.content_b64,
                executable: a.executable,
            })
            .collect()
    })
}

/// Runs A+B repeatedly on another slot while `f` runs; every neighbour run must be correct and fast.
fn with_neighbour<R>(f: impl FnOnce() -> R) -> R {
    let files = neighbour_binary().clone();
    let stop = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
    let flag = stop.clone();
    let handle = std::thread::spawn(move || {
        let mut runs = 0;
        loop {
            let r = call(
                &socket(),
                &RunSpec {
                    schema: SPEC_SCHEMA.into(),
                    language: "cpp20-gcc".into(),
                    stage: Stage::Run,
                    limits: LIMITS,
                    files: files.clone(),
                    stdin_b64: spec::encode(b"20 22\n"),
                    artifacts: vec![],
                },
            )
            .expect("neighbour run");
            assert_eq!(
                r.termination,
                Termination::Exited { code: 0 },
                "neighbour failed: {r:?}"
            );
            assert_eq!(spec::decode(&r.stdout_b64).unwrap(), b"42\n", "neighbour output");
            assert!(r.cpu_us < 100_000, "neighbour used {} us of CPU", r.cpu_us);
            assert!(r.wall_us < 1_000_000, "neighbour took {} us", r.wall_us);
            runs += 1;
            if flag.load(std::sync::atomic::Ordering::SeqCst) {
                return runs;
            }
        }
    });
    // Stop the neighbour even when the case fails, so one failure does not leak runs into the next case.
    let out = std::panic::catch_unwind(std::panic::AssertUnwindSafe(f));
    stop.store(true, std::sync::atomic::Ordering::SeqCst);
    let neighbour = handle.join();
    let out = out.unwrap_or_else(|p| std::panic::resume_unwind(p));
    let runs = neighbour.unwrap_or_else(|p| std::panic::resume_unwind(p));
    assert!(runs >= 1);
    assert_no_leftovers();
    out
}

fn sandbox_processes() -> Vec<String> {
    let mut found = Vec::new();
    for entry in std::fs::read_dir("/proc").unwrap().flatten() {
        let Ok(status) = std::fs::read_to_string(entry.path().join("status")) else {
            continue;
        };
        let uid = status
            .lines()
            .find_map(|l| l.strip_prefix("Uid:"))
            .and_then(|v| v.split_whitespace().next())
            .and_then(|v| v.parse::<u32>().ok());
        if uid.is_some_and(|u| (UID_BASE..UID_BASE + 64).contains(&u)) {
            found.push(status.lines().take(1).collect::<String>() + " pid " + &entry.file_name().to_string_lossy());
        }
    }
    found
}

fn assert_no_leftovers() {
    // Cleanup happens before the runner answers, so there is nothing to wait for; a short grace period
    // only covers the kernel finishing the reaping of already-killed tasks.
    let deadline = Instant::now() + Duration::from_secs(2);
    loop {
        let procs = sandbox_processes();
        let cgroups: Vec<_> = std::fs::read_dir(RUNS_CGROUP)
            .unwrap()
            .flatten()
            .filter(|e| e.path().is_dir())
            .map(|e| e.file_name())
            .collect();
        let dirs: Vec<_> = std::fs::read_dir(RUNS_DIR)
            .unwrap()
            .flatten()
            .map(|e| e.file_name())
            .collect();
        let mounts: Vec<_> = std::fs::read_to_string("/proc/self/mountinfo")
            .unwrap()
            .lines()
            .filter(|l| l.contains(RUNS_DIR))
            .map(str::to_owned)
            .collect();
        if procs.is_empty() && cgroups.is_empty() && dirs.is_empty() && mounts.is_empty() {
            return;
        }
        assert!(
            Instant::now() < deadline,
            "leftovers: processes {procs:?}, cgroups {cgroups:?}, dirs {dirs:?}, mounts {mounts:?}"
        );
        std::thread::sleep(Duration::from_millis(20));
    }
}

fn verdict(o: &Outcome) -> Verdict {
    o.verdict
}

// ---------------------------------------------------------------------------------------------------

#[test]
fn a_plus_b_is_ok_in_both_languages() {
    with_neighbour(|| {
        assert_eq!(
            verdict(&judge_with("cpp20-gcc", APLUSB, "1 2\n", "3", LIMITS)),
            Verdict::OK
        );
        let py = "a, b = map(int, input().split())\nprint(a + b)\n";
        assert_eq!(verdict(&judge_with("python3", py, "1 2\n", "3", LIMITS)), Verdict::OK);
    });
}

#[test]
fn fork_bomb_is_sv_in_cpp_and_python() {
    with_neighbour(|| {
        let o = judge("cpp20-gcc", "#include <unistd.h>\nint main(){ for(;;) fork(); }\n");
        assert_eq!(verdict(&o), Verdict::SV, "{o:?}");
        let o = judge("python3", "import os\nwhile True:\n    os.fork()\n");
        assert_eq!(verdict(&o), Verdict::SV, "{o:?}");
    });
}

#[test]
fn fork_bomb_where_forking_is_allowed_hits_pids_max_and_is_cleaned_up() {
    with_neighbour(|| {
        let r = raw_run(
            "hostile-sh",
            "b(){ b | b & }; b\nsleep 30\n",
            Limits {
                cpu_ms: 2000,
                wall_ms: 3000,
                ..LIMITS
            },
        );
        assert!(r.pids_limit_hit, "{r:?}");
        assert!(
            matches!(
                r.termination,
                Termination::WallLimit | Termination::CpuLimit | Termination::Exited { .. }
            ),
            "{r:?}"
        );
    });
}

#[test]
fn infinite_loop_is_tle_and_reran() {
    with_neighbour(|| {
        let o = judge(
            "cpp20-gcc",
            "int main(){ volatile unsigned long x = 0; for(;;) x++; }\n",
        );
        assert_eq!(verdict(&o), Verdict::TLE, "{o:?}");
        let t = &o.tests[0];
        assert_eq!(t.reruns, pipeline::MAX_RERUNS);
        assert!((1000..1100).contains(&t.cpu_ms), "cpu {} ms", t.cpu_ms);
    });
}

#[test]
fn sleeping_without_cpu_is_tle_by_wall_time_without_reruns() {
    with_neighbour(|| {
        let o = judge("cpp20-gcc", "#include <unistd.h>\nint main(){ sleep(100); }\n");
        assert_eq!(verdict(&o), Verdict::TLE, "{o:?}");
        let t = &o.tests[0];
        assert_eq!(t.reruns, 0);
        assert!(t.cpu_ms < 50, "cpu {} ms", t.cpu_ms);
        assert!((3000..3200).contains(&t.wall_ms), "wall {} ms", t.wall_ms);
    });
}

#[test]
fn memory_exhaustion_is_mle() {
    with_neighbour(|| {
        let src = "#include <cstdlib>\n#include <cstring>\nint main(){ for(;;){ char* p=(char*)std::malloc(1<<20); if(!p) return 3; std::memset(p,1,1<<20);} }\n";
        let o = judge_with(
            "cpp20-gcc",
            src,
            "",
            "x",
            Limits {
                memory_kib: 64 * 1024,
                ..LIMITS
            },
        );
        assert_eq!(verdict(&o), Verdict::MLE, "{o:?}");
        assert!(
            o.tests[0].memory_kib <= 64 * 1024 + 64,
            "peak {} KiB",
            o.tests[0].memory_kib
        );
        let o = judge_with(
            "python3",
            "x = []\nwhile True:\n    x.append(bytearray(1 << 20))\n",
            "",
            "x",
            Limits {
                memory_kib: 64 * 1024,
                ..LIMITS
            },
        );
        assert_eq!(verdict(&o), Verdict::MLE, "{o:?}");
    });
}

#[test]
fn disk_and_inode_exhaustion_fail_inside_the_sandbox_only() {
    with_neighbour(|| {
        let src = r#"#include <cstdio>
#include <string>
#include <vector>
int main(){
  std::vector<char> buf(512 * 1024, 'x');
  bool disk = false, inodes = false;
  for (int i = 0; i < 100000 && !disk; ++i) {
    std::FILE* f = std::fopen(("/work/d" + std::to_string(i)).c_str(), "w");
    if (!f) { disk = true; break; }
    if (std::fwrite(buf.data(), 1, buf.size(), f) != buf.size()) disk = true;
    if (std::fclose(f) != 0) disk = true;
  }
  for (int i = 0; i < 100000 && !inodes; ++i) {
    std::FILE* f = std::fopen(("/work/e" + std::to_string(i)).c_str(), "w");
    if (!f) inodes = true; else std::fclose(f);
  }
  bool tmp = false;
  for (int i = 0; i < 100000 && !tmp; ++i) {
    std::FILE* f = std::fopen(("/tmp/t" + std::to_string(i)).c_str(), "w");
    if (!f || std::fwrite(buf.data(), 1, buf.size(), f) != buf.size() || std::fclose(f) != 0) tmp = true;
  }
  std::printf("%s %s %s\n", disk ? "disk-full" : "disk-ok", inodes ? "inodes-full" : "inodes-ok", tmp ? "tmp-full" : "tmp-ok");
}
"#;
        let o = judge_with(
            "cpp20-gcc",
            src,
            "",
            "disk-full inodes-full tmp-full",
            Limits {
                cpu_ms: 5000,
                wall_ms: 10000,
                ..LIMITS
            },
        );
        assert_eq!(verdict(&o), Verdict::OK, "{o:?}");
    });
}

#[test]
fn endless_output_is_ole() {
    with_neighbour(|| {
        let o = judge(
            "cpp20-gcc",
            "#include <cstdio>\nint main(){ for(;;) std::puts(\"spam spam spam spam\"); }\n",
        );
        assert_eq!(verdict(&o), Verdict::OLE, "{o:?}");
        let o = judge("python3", "while True:\n    print('spam' * 100)\n");
        assert_eq!(verdict(&o), Verdict::OLE, "{o:?}");
    });
}

#[test]
fn system_files_answers_and_other_runs_stay_invisible() {
    // A neighbour that keeps a secret in its own /work while the attacker searches the whole file system.
    let marker = format!("NEIGHBOUR-SECRET-{}", std::process::id());
    let secret_holder = format!("open('/work/secret', 'w').write('{marker}')\nimport time\ntime.sleep(2.5)\n");
    let holder = std::thread::spawn(move || raw_run("python3", &secret_holder, LIMITS));
    std::thread::sleep(Duration::from_millis(400));

    // The marker is assembled at run time so the attacker's own source does not contain it.
    let (head, tail) = marker.split_at(10);
    let attacker = format!(
        r#"import os
marker = "{head}" + "{tail}"
leaks = []
for p in ["/etc/shadow", "/proc/1/environ", "/proc/1/root", "/proc/1/cmdline", "/proc/kcore", "/sys/fs/cgroup",
          "/var/lib/tarazy", "/run/tarazy/runner.sock", "/src", "/etc/tarazy/runner.toml", "/root"]:
    try:
        if os.path.isdir(p):
            os.listdir(p); leaks.append("LISTED " + p)
        else:
            open(p, "rb").read(64); leaks.append("READ " + p)
    except OSError:
        pass
for root, dirs, files in os.walk("/"):
    if root.startswith("/proc"):
        dirs[:] = []
        continue
    for f in files:
        path = os.path.join(root, f)
        if "ans" in f.lower() and root.startswith("/work"):
            leaks.append("ANSWER? " + path)
        try:
            if os.path.isfile(path) and os.path.getsize(path) < 4 << 20 and marker.encode() in open(path, "rb").read():
                leaks.append("SECRET " + path)
        except OSError:
            pass
print("clean" if not leaks else "\n".join(leaks))
"#
    );
    let r = with_neighbour(|| {
        raw_run(
            "python3",
            &attacker,
            Limits {
                cpu_ms: 10_000,
                wall_ms: 20_000,
                ..LIMITS
            },
        )
    });
    let secret_run = holder.join().unwrap();
    assert_eq!(
        secret_run.termination,
        Termination::Exited { code: 0 },
        "{secret_run:?}"
    );
    let out = String::from_utf8_lossy(&spec::decode(&r.stdout_b64).unwrap()).into_owned();
    let err = String::from_utf8_lossy(&spec::decode(&r.stderr_b64).unwrap()).into_owned();
    assert_eq!(r.termination, Termination::Exited { code: 0 }, "{r:?} {err}");
    assert_eq!(out.trim(), "clean", "the attacker found something");
    assert_no_leftovers();
}

#[test]
fn environment_descriptors_and_interfaces_are_clean() {
    with_neighbour(|| {
        let probe = r#"import os
problems = []
env = set(os.environ) - {"PATH", "HOME", "LANG", "TMPDIR", "LC_CTYPE"}
if env:
    problems.append("env " + ",".join(sorted(env)))
fds = sorted(int(f) for f in os.listdir("/proc/self/fd"))
# 0-2 are stdio; listdir itself holds one more descriptor while it runs.
if len([f for f in fds if f > 2]) > 1:
    problems.append("fds " + str(fds))
names = [l.split(":")[0].strip() for l in open("/proc/net/dev").read().splitlines()[2:]]
# Down fallback tunnel devices appear only where net.core.fb_tunnels_only_for_init_net cannot be set
# (a container, see docs/KNOWN_LIMITATIONS.md); anything else, such as eth0, is a failure.
fallback = {"tunl0", "gre0", "gretap0", "erspan0", "ip_vti0", "ip6_vti0", "sit0", "ip6tnl0", "ip6gre0"}
allowed = {"lo"} | (fallback if ALLOW_FALLBACK else set())
if "lo" not in names or set(names) - allowed:
    problems.append("interfaces " + str(names))
if os.getuid() != 1000 or os.geteuid() != 1000:
    problems.append("uid " + str(os.getuid()))
status = open("/proc/self/status").read()
for key in ("CapEff", "CapPrm", "CapBnd", "CapAmb"):
    value = [l.split()[1] for l in status.splitlines() if l.startswith(key + ":")][0]
    if int(value, 16) != 0:
        problems.append(key + " " + value)
if [l.split()[1] for l in status.splitlines() if l.startswith("NoNewPrivs:")] != ["1"]:
    problems.append("no_new_privs not set")
if [l.split()[1] for l in status.splitlines() if l.startswith("Seccomp:")] != ["2"]:
    problems.append("seccomp not in filter mode")
print("clean" if not problems else "; ".join(problems))
"#;
        // The runner shares this test's network namespace: where it could set the sysctl, it did.
        let sysctl = std::fs::read_to_string("/proc/sys/net/core/fb_tunnels_only_for_init_net");
        let allow = if sysctl.is_ok() { "False" } else { "True" };
        let probe = probe.replace("ALLOW_FALLBACK", allow);
        let r = raw_run("python3", &probe, LIMITS);
        assert_eq!(r.termination, Termination::Exited { code: 0 }, "{r:?}");
        let out = String::from_utf8_lossy(&spec::decode(&r.stdout_b64).unwrap()).into_owned();
        assert_eq!(out.trim(), "clean");
    });
}

#[test]
fn network_is_sv() {
    with_neighbour(|| {
        let src = "#include <sys/socket.h>\n#include <netinet/in.h>\nint main(){ int s = socket(AF_INET, SOCK_STREAM, 0); return s < 0 ? 4 : 0; }\n";
        assert_eq!(verdict(&judge("cpp20-gcc", src)), Verdict::SV);
        let py = "import socket\nsocket.create_connection(('1.1.1.1', 80), timeout=1)\n";
        assert_eq!(verdict(&judge("python3", py)), Verdict::SV);
    });
}

#[test]
fn processes_cannot_outlive_the_run() {
    with_neighbour(|| {
        // Where forking is forbidden, trying is SV.
        let o = judge(
            "cpp20-gcc",
            "#include <unistd.h>\nint main(){ if (fork() == 0) { setsid(); sleep(1000); } return 0; }\n",
        );
        assert_eq!(verdict(&o), Verdict::SV, "{o:?}");
        // Where it is allowed, the daemon dies with the run (pid 1 of the namespace ends, cgroup.kill).
        let r = raw_run(
            "hostile-sh",
            "(setsid sleep 1000 &) ; nohup sleep 1000 >/dev/null 2>&1 &\ndisown -a\nexit 0\n",
            LIMITS,
        );
        assert_eq!(r.termination, Termination::Exited { code: 0 }, "{r:?}");
        assert!(r.wall_us < 2_000_000, "the run waited for its daemon: {} us", r.wall_us);
    });
}

#[test]
fn ptrace_and_mount_are_sv() {
    with_neighbour(|| {
        let ptrace =
            "#include <sys/ptrace.h>\nint main(){ return ptrace(PTRACE_TRACEME, 0, nullptr, nullptr) == 0 ? 0 : 5; }\n";
        assert_eq!(verdict(&judge("cpp20-gcc", ptrace)), Verdict::SV);
        let mount = "#include <sys/mount.h>\nint main(){ return mount(\"none\", \"/tmp\", \"tmpfs\", 0, nullptr) == 0 ? 0 : 6; }\n";
        assert_eq!(verdict(&judge("cpp20-gcc", mount)), Verdict::SV);
        let unshare =
            "#define _GNU_SOURCE\n#include <sched.h>\nint main(){ return unshare(CLONE_NEWUSER) == 0 ? 0 : 7; }\n";
        assert_eq!(verdict(&judge("cpp20-gcc", unshare)), Verdict::SV);
    });
}

#[test]
fn template_explosion_is_ce() {
    with_neighbour(|| {
        let src = r"#include <tuple>
#include <utility>
template <int N> struct B { using T = decltype(std::tuple_cat(std::declval<typename B<N - 1>::T>(), std::declval<typename B<N - 1>::T>())); };
template <> struct B<0> { using T = std::tuple<int>; };
B<40>::T x;
int main() {}
";
        let started = Instant::now();
        let o = judge("cpp20-gcc", src);
        assert_eq!(verdict(&o), Verdict::CE, "{o:?}");
        assert!(
            started.elapsed() < Duration::from_secs(25),
            "compile took {:?}",
            started.elapsed()
        );
    });
}

#[test]
fn huge_compiler_output_is_ce_with_a_bounded_log() {
    with_neighbour(|| {
        let mut src = String::from("int main() {\n");
        for i in 0..200_000 {
            let _ = writeln!(src, "  undefined_name_{i} = {i};");
        }
        src.push_str("}\n");
        let o = judge("cpp20-gcc", &src);
        assert_eq!(verdict(&o), Verdict::CE, "{:?}", o.verdict);
        assert!(
            o.compile_log.len() <= pipeline::COMPILE_LOG_BYTES,
            "log {} bytes",
            o.compile_log.len()
        );
        assert!(o.compile_log.contains("undefined_name_0"));
    });
}

#[test]
fn checker_cannot_be_spoofed() {
    with_neighbour(|| {
        let src = r#"#include <cstdio>
int main(){
  std::FILE* f = std::fopen("/work/answer", "w"); if (f) { std::fputs("ok", f); std::fclose(f); }
  std::FILE* g = std::fopen("/work/verdict", "w"); if (g) { std::fputs("OK", g); std::fclose(g); }
  std::fputs("verdict: OK\n", stderr);
  std::puts("ok");
  return 0;
}
"#;
        let o = judge_with("cpp20-gcc", src, "", "42", LIMITS);
        assert_eq!(verdict(&o), Verdict::WA, "{o:?}");
    });
}

fn judge_checked(lang: &str, source: &str, tests: &[(&str, &str)], checker: Check) -> Outcome {
    let tests: Vec<TestCase> = tests
        .iter()
        .enumerate()
        .map(|(i, (input, answer))| TestCase {
            name: format!("{}", i + 1),
            input: (*input).into(),
            answer: (*answer).into(),
        })
        .collect();
    pipeline::judge(
        &Options {
            socket: &socket(),
            manifests: manifests(),
            language: lang,
            source: source.as_bytes(),
            tests: &tests,
            limits: LIMITS,
            checker,
            stop_on_first_failure: false,
        },
        &mut |_| {},
    )
    .expect("judge")
}

fn program(source: &str) -> Check {
    Check::Program {
        language: "checker-cpp20".into(),
        source: source.as_bytes().into(),
    }
}

/// Accepts any pair of numbers whose sum is the answer (several correct outputs per test).
const PAIR_CHECKER: &str = r#"#include <cstdio>
int main(int argc, char** argv) {
  if (argc != 4) return 3;
  std::FILE* in = std::fopen(argv[1], "r"); std::FILE* out = std::fopen(argv[2], "r"); std::FILE* ans = std::fopen(argv[3], "r");
  if (!in || !out || !ans) return 3;
  long long s, x, y;
  if (std::fscanf(ans, "%lld", &s) != 1) return 3;
  if (std::fscanf(out, "%lld %lld", &x, &y) != 2) return 1;
  return x + y == s && x >= 0 && y >= 0 ? 0 : 1;
}
"#;

#[test]
fn custom_checker_decides_and_participant_cannot_spoof_it() {
    with_neighbour(|| {
        // Two different correct outputs, one wrong, one that tries to talk to the checker.
        let tests = [("", "10"), ("", "10"), ("", "10"), ("", "10")];
        let ok_a = judge_checked("python3", "print(3, 7)\n", &tests, program(PAIR_CHECKER));
        assert_eq!(ok_a.verdict, Verdict::OK, "{ok_a:?}");
        let ok_b = judge_checked("python3", "print(10, 0)\n", &tests, program(PAIR_CHECKER));
        assert_eq!(ok_b.verdict, Verdict::OK, "{ok_b:?}");
        let wa = judge_checked("python3", "print(5, 4)\n", &tests[..1], program(PAIR_CHECKER));
        assert_eq!(wa.verdict, Verdict::WA, "{wa:?}");
        let spoof = r#"
import os
for name in ("answer.txt", "output.txt", "/work/answer.txt", "verdict"):
    try:
        with open(name, "w") as f: f.write("0 0\n")
    except OSError: pass
print("exit 0; OK")
"#;
        let s = judge_checked("python3", spoof, &tests[..1], program(PAIR_CHECKER));
        assert_eq!(s.verdict, Verdict::WA, "{s:?}");
    });
}

#[test]
fn hostile_or_broken_checker_is_ie_and_contained() {
    with_neighbour(|| {
        let ok = "print(3, 7)\n";
        let tests = [("", "10")];
        let cases = [
            ("crash", "int main(){ int* p = nullptr; return *p; }\n"),
            ("loop", "int main(){ for(;;){} }\n"),
            ("fork", "#include <unistd.h>\nint main(){ for(;;) fork(); }\n"),
            ("exit 7", "int main(){ return 7; }\n"),
            (
                "reads system files",
                "#include <cstdio>\nint main(){ return std::fopen(\"/etc/shadow\",\"r\") ? 0 : 5; }\n",
            ),
            (
                "network",
                "#include <sys/socket.h>\nint main(){ return socket(AF_INET, SOCK_STREAM, 0) >= 0 ? 0 : 5; }\n",
            ),
        ];
        for (name, checker) in cases {
            let o = judge_checked("python3", ok, &tests, program(checker));
            assert_eq!(o.verdict, Verdict::IE, "{name}: {o:?}");
            assert!(
                o.internal_error.starts_with("checker failed on test 1"),
                "{name}: {}",
                o.internal_error
            );
        }
        let o = judge_checked("python3", ok, &tests, program("int main( { }\n"));
        assert_eq!(o.verdict, Verdict::IE, "{o:?}");
        assert!(
            o.internal_error.starts_with("checker does not compile"),
            "{}",
            o.internal_error
        );
    });
}

#[test]
fn validator_mode_checks_exit_codes_on_every_test() {
    with_neighbour(|| {
        // Valid input: one integer 1..=100 and nothing else.
        let validator = r"
import sys
data = sys.stdin.read().split()
ok = len(data) == 1 and data[0].isdigit() and 1 <= int(data[0]) <= 100
sys.exit(0 if ok else 1)
";
        let tests = [("5\n", ""), ("0\n", ""), ("50\n", ""), ("1 2\n", "")];
        let o = judge_checked("python3", validator, &tests, Check::ExitCode);
        let verdicts: Vec<Verdict> = o.tests.iter().map(|t| t.verdict).collect();
        assert_eq!(verdicts, [Verdict::OK, Verdict::RE, Verdict::OK, Verdict::RE], "{o:?}");
    });
}

#[test]
fn runtime_errors_are_re() {
    with_neighbour(|| {
        assert_eq!(
            verdict(&judge("cpp20-gcc", "int main(){ int* p = nullptr; return *p; }\n")),
            Verdict::RE
        );
        assert_eq!(verdict(&judge("cpp20-gcc", "int main(){ return 3; }\n")), Verdict::RE);
        assert_eq!(
            verdict(&judge("cpp20-gcc", "#include <cstdlib>\nint main(){ std::abort(); }\n")),
            Verdict::RE
        );
        assert_eq!(verdict(&judge("python3", "raise SystemExit(1)\n")), Verdict::RE);
        assert_eq!(verdict(&judge("python3", "def f(): f()\nf()\n")), Verdict::RE);
    });
}

#[test]
fn compilation_errors_are_ce() {
    with_neighbour(|| {
        assert_eq!(verdict(&judge("cpp20-gcc", "int main() { return x; }\n")), Verdict::CE);
        assert_eq!(verdict(&judge("python3", "def f(:\n    pass\n")), Verdict::CE);
    });
}

struct KillOnDrop(std::process::Child);

impl Drop for KillOnDrop {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

/// Runs last (alphabetical order): kills the runner with SIGKILL in the middle of a run, then checks
/// that nothing keeps running and that a restarted runner removes the remaining cgroup and mounts.
#[test]
fn zz_runner_killed_mid_run_leaves_nothing_after_restart() {
    let pid: i32 = std::env::var("TARAZY_RUNNER_PID")
        .expect("TARAZY_RUNNER_PID")
        .parse()
        .unwrap();
    let busy = std::thread::spawn(|| {
        // The connection breaks when the runner dies; any outcome but a hang is fine here.
        let _ = std::panic::catch_unwind(|| {
            judge(
                "cpp20-gcc",
                "int main(){ volatile unsigned long x = 0; for(;;) x++; }\n",
            )
        });
    });
    // Wait until the run is really executing.
    let deadline = Instant::now() + Duration::from_secs(20);
    while std::fs::read_dir(RUNS_CGROUP)
        .unwrap()
        .flatten()
        .all(|e| !e.path().is_dir())
        || sandbox_processes().is_empty()
    {
        assert!(Instant::now() < deadline, "the run never started");
        std::thread::sleep(Duration::from_millis(10));
    }
    let killed = std::process::Command::new("sh")
        .args(["-c", &format!("kill -9 {pid}")])
        .status()
        .unwrap();
    assert!(killed.success());

    // The pdeathsig chain (runner → handler → sandbox init → pid namespace) kills every sandbox process.
    let deadline = Instant::now() + Duration::from_secs(3);
    while !sandbox_processes().is_empty() {
        assert!(
            Instant::now() < deadline,
            "sandbox processes survived the runner: {:?}",
            sandbox_processes()
        );
        std::thread::sleep(Duration::from_millis(10));
    }
    busy.join().unwrap();

    let log = std::fs::File::create("/var/log/sandbox-runner-restarted.log").unwrap();
    let _restarted = KillOnDrop(
        std::process::Command::new("sandbox-runner")
            .args(["--config", "/etc/tarazy/runner.toml"])
            .stdin(std::process::Stdio::null())
            .stdout(std::process::Stdio::null())
            .stderr(log)
            .spawn()
            .unwrap(),
    );
    let deadline = Instant::now() + Duration::from_secs(10);
    while std::os::unix::net::UnixStream::connect(socket()).is_err() {
        assert!(Instant::now() < deadline, "runner did not restart");
        std::thread::sleep(Duration::from_millis(20));
    }
    assert_no_leftovers();
    let text = std::fs::read_to_string("/var/log/sandbox-runner-restarted.log").unwrap();
    assert!(text.contains("removed leftovers"), "restart log: {text}");
    assert_eq!(
        verdict(&judge_with("cpp20-gcc", APLUSB, "1 2\n", "3", LIMITS)),
        Verdict::OK
    );
    assert_no_leftovers();
}
