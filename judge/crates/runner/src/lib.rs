//! sandbox-runner: executes untrusted code under namespaces, a read-only root, seccomp and cgroups v2.
//! See `docs/adr/0003-own-sandbox.md` and `docs/security/sandbox.md`.

#![cfg(target_os = "linux")]

pub mod cgroup;
pub mod config;
pub mod language;
pub mod sandbox;
pub mod seccomp;
pub mod server;
pub mod spec;

pub use spec::{Limits, Response, RunReport, RunSpec, Stage, Termination};

/// Sends one `RunSpec` to a runner socket and waits for the answer (used by `judge` and the tests).
pub fn request(socket: &std::path::Path, spec: &RunSpec) -> std::io::Result<Response> {
    let mut stream = std::os::unix::net::UnixStream::connect(socket)?;
    spec::write_frame(&mut stream, spec)?;
    spec::read_frame(&mut stream)
}
