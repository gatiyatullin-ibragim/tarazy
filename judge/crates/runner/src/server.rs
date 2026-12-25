//! The runner's socket server. Each connection is handled by a forked, single-threaded process that
//! takes a CPU slot (a file lock), executes one `RunSpec` and answers with one `Response`.

use std::collections::HashMap;
use std::fs::{self, File};
use std::os::unix::fs::PermissionsExt;
use std::os::unix::net::{UnixListener, UnixStream};
use std::path::{Path, PathBuf};
use std::time::Duration;

use tarazy_sys as sys;

use crate::cgroup::Hierarchy;
use crate::config::Config;
use crate::language::{self, Manifest};
use crate::sandbox;
use crate::spec::{Response, RunSpec, read_frame, write_frame};

fn log(msg: &str) {
    eprintln!("sandbox-runner: {msg}");
}

/// Prepares cgroups, removes leftovers of a previous crash, then serves forever.
pub fn serve(config: &Config) -> anyhow::Result<()> {
    anyhow::ensure!(
        sys::effective_uid() == 0,
        "sandbox-runner must run as root (it is the only privileged part)"
    );
    let hierarchy = Hierarchy::setup()?;
    let stale_cg = hierarchy.cleanup_stale()?;
    let stale_dirs = sandbox::cleanup_stale_dirs(config)?;
    if !stale_cg.is_empty() || !stale_dirs.is_empty() {
        log(&format!(
            "removed leftovers of a previous run: {} cgroups, {} directories",
            stale_cg.len(),
            stale_dirs.len()
        ));
    }
    restrict_fallback_tunnels();
    let manifests = language::load_all(&config.languages_dir)?;
    let slot_dir = config
        .socket
        .parent()
        .map_or_else(|| PathBuf::from("/run/tarazy"), Path::to_path_buf);
    fs::create_dir_all(&slot_dir)?;
    match fs::remove_file(&config.socket) {
        Ok(()) => {}
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {}
        Err(e) => return Err(e.into()),
    }
    let listener = UnixListener::bind(&config.socket)?;
    if let Some(gid) = config.socket_gid {
        std::os::unix::fs::chown(&config.socket, None, Some(gid))?;
    }
    fs::set_permissions(&config.socket, fs::Permissions::from_mode(config.socket_mode))?;
    log(&format!(
        "listening on {} with {} slots, languages: {}",
        config.socket.display(),
        config.cpus.len(),
        {
            let mut l: Vec<_> = manifests.keys().cloned().collect();
            l.sort();
            l.join(", ")
        }
    ));

    let mut live = 0usize;
    for stream in listener.incoming() {
        while let Some(_done) = sys::wait_pid(-1, true).unwrap_or(None) {
            live = live.saturating_sub(1);
        }
        let mut stream = match stream {
            Ok(s) => s,
            Err(e) => {
                log(&format!("accept: {e}"));
                continue;
            }
        };
        let peer = match sys::peer_credentials(&stream) {
            Ok(p) if config.allowed_uids.contains(&p.uid) => p,
            Ok(p) => {
                log(&format!("refused connection from uid {} (pid {})", p.uid, p.pid));
                continue;
            }
            Err(e) => {
                log(&format!("SO_PEERCRED: {e}"));
                continue;
            }
        };
        if live >= config.max_pending {
            let _ = write_frame(&mut stream, &Response::Rejected { reason: "busy".into() });
            continue;
        }
        match sys::fork()? {
            sys::Forked::Child => {
                drop(listener);
                let code = match handle(config, &hierarchy, &manifests, &slot_dir, &mut stream) {
                    Ok(()) => 0,
                    Err(e) => {
                        log(&format!("connection from pid {}: {e:#}", peer.pid));
                        1
                    }
                };
                sys::exit_now(code)
            }
            sys::Forked::Parent(_) => live += 1,
        }
    }
    Ok(())
}

const FB_TUNNELS: &str = "/proc/sys/net/core/fb_tunnels_only_for_init_net";

/// With tunnel modules loaded, the kernel adds down fallback devices (`tunl0`, `gre0`, ...) to every new
/// network namespace. They cannot be brought up without `CAP_NET_ADMIN`, but brief 6.1 asks for loopback
/// only: value 2 stops creating them outside the initial namespace. The sysctl exists only in the initial
/// network namespace, so inside a container this is a warning (`docs/KNOWN_LIMITATIONS.md`).
fn restrict_fallback_tunnels() {
    match fs::read_to_string(FB_TUNNELS) {
        Ok(v) if v.trim() == "2" => {}
        Ok(_) => match fs::write(FB_TUNNELS, "2") {
            Ok(()) => log("set net.core.fb_tunnels_only_for_init_net=2"),
            Err(e) => log(&format!("warning: cannot set {FB_TUNNELS}: {e}")),
        },
        Err(_) => log(
            "warning: net.core.fb_tunnels_only_for_init_net is not available here (not the initial network namespace); sandboxes may see down fallback tunnel devices",
        ),
    }
}

/// Takes the first free CPU slot, waiting if all are busy. The lock is held while the File lives.
fn acquire_slot(slot_dir: &Path, slots: usize) -> anyhow::Result<(usize, File)> {
    loop {
        for slot in 0..slots {
            let f = File::options()
                .create(true)
                .truncate(false)
                .write(true)
                .open(slot_dir.join(format!("slot-{slot}.lock")))?;
            match f.try_lock() {
                Ok(()) => return Ok((slot, f)),
                Err(fs::TryLockError::WouldBlock) => {}
                Err(fs::TryLockError::Error(e)) => return Err(e.into()),
            }
        }
        std::thread::sleep(Duration::from_millis(10));
    }
}

fn handle(
    config: &Config,
    hierarchy: &Hierarchy,
    manifests: &HashMap<String, Manifest>,
    slot_dir: &Path,
    stream: &mut UnixStream,
) -> anyhow::Result<()> {
    // If the main runner dies, its handlers die with it, and their sandboxes with them (pdeathsig chain).
    sys::set_parent_death_signal(libc::SIGKILL)?;
    stream.set_read_timeout(Some(Duration::from_secs(30)))?;
    let spec: RunSpec = read_frame(stream)?;
    let response = match spec.validate() {
        Err(e) => Response::Rejected { reason: e.to_string() },
        Ok(valid) => {
            let (slot, _lock) = acquire_slot(slot_dir, config.cpus.len())?;
            match sandbox::execute(config, hierarchy, manifests, &valid, slot) {
                Ok(report) => Response::Ok {
                    report: Box::new(report),
                },
                Err(refusal) => Response::Rejected {
                    reason: refusal.to_string(),
                },
            }
        }
    };
    write_frame(stream, &response)?;
    Ok(())
}
