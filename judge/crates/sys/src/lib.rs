//! Thin, safe-to-call wrappers over the Linux system calls the sandbox needs.
//!
//! Every `unsafe` block of the judge lives in this crate (CLAUDE.md, ADR-0003), and each one carries a
//! `// SAFETY:` comment. The other crates are compiled with `unsafe_code = "deny"`.
//!
//! Process-creating calls (`fork`, `clone_namespaces`) are only sound in a single-threaded process:
//! the child gets a copy of one thread only, and any lock held by another thread (for example in the
//! allocator) would stay locked forever. They check `/proc/self/status` and refuse otherwise.

#![cfg(target_os = "linux")]

use std::ffi::{CStr, CString};
use std::io;
use std::os::fd::{AsRawFd, FromRawFd, OwnedFd, RawFd};
use std::os::unix::ffi::OsStrExt;
use std::path::Path;

pub use libc::sock_filter as SockFilter;

fn check(ret: libc::c_int) -> io::Result<libc::c_int> {
    if ret == -1 {
        Err(io::Error::last_os_error())
    } else {
        Ok(ret)
    }
}

fn check_long(ret: libc::c_long) -> io::Result<libc::c_long> {
    if ret == -1 {
        Err(io::Error::last_os_error())
    } else {
        Ok(ret)
    }
}

fn cpath(path: &Path) -> io::Result<CString> {
    CString::new(path.as_os_str().as_bytes()).map_err(|_| io::Error::from(io::ErrorKind::InvalidInput))
}

/// Number of threads of the current process, from `/proc/self/status`.
pub fn thread_count() -> io::Result<usize> {
    let status = std::fs::read_to_string("/proc/self/status")?;
    status
        .lines()
        .find_map(|l| l.strip_prefix("Threads:"))
        .and_then(|v| v.trim().parse().ok())
        .ok_or_else(|| io::Error::other("no Threads: line in /proc/self/status"))
}

fn require_single_thread() -> io::Result<()> {
    match thread_count()? {
        1 => Ok(()),
        n => Err(io::Error::other(format!("refusing to fork a process with {n} threads"))),
    }
}

/// Result of a fork-like call.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Forked {
    Child,
    Parent(libc::pid_t),
}

/// `fork(2)`. Refuses in a multi-threaded process.
pub fn fork() -> io::Result<Forked> {
    require_single_thread()?;
    // SAFETY: the process is single-threaded (checked above), so the child's copy of the address space
    // has no locks held by vanished threads. The child continues with ordinary Rust code.
    let pid = check(unsafe { libc::fork() })?;
    Ok(if pid == 0 { Forked::Child } else { Forked::Parent(pid) })
}

/// `clone(2)` without `CLONE_VM` and without a new stack: fork semantics, plus new namespaces.
/// `flags` are `CLONE_NEW*` bits; `SIGCHLD` is added so the parent can wait for the child normally.
pub fn clone_namespaces(flags: libc::c_int) -> io::Result<Forked> {
    require_single_thread()?;
    if flags & (libc::CLONE_VM | libc::CLONE_THREAD | libc::CLONE_SETTLS) != 0 {
        return Err(io::Error::from(io::ErrorKind::InvalidInput));
    }
    let all = libc::c_ulong::from((flags | libc::SIGCHLD).cast_unsigned());
    // SAFETY: without CLONE_VM the kernel duplicates the address space exactly like fork(); a null stack
    // pointer means "keep using a copy of the current stack", and the tid/tls pointers are unused (null)
    // because CLONE_PARENT_SETTID, CLONE_CHILD_SETTID and CLONE_SETTLS are not set. The argument order of
    // the last three differs between x86_64 and aarch64, which does not matter when all are zero.
    let ret = unsafe { libc::syscall(libc::SYS_clone, all, 0usize, 0usize, 0usize, 0usize) };
    let pid = check_long(ret)? as libc::pid_t;
    Ok(if pid == 0 { Forked::Child } else { Forked::Parent(pid) })
}

/// `unshare(2)`.
pub fn unshare(flags: libc::c_int) -> io::Result<()> {
    // SAFETY: unshare takes a plain integer and only changes the calling process's namespaces.
    check(unsafe { libc::unshare(flags) }).map(drop)
}

/// `mount(2)`. `source` and `fstype` may be absent (remounts, propagation changes).
pub fn mount(
    source: Option<&Path>,
    target: &Path,
    fstype: Option<&str>,
    flags: libc::c_ulong,
    data: Option<&str>,
) -> io::Result<()> {
    let source = source.map(cpath).transpose()?;
    let target = cpath(target)?;
    let fstype = fstype
        .map(CString::new)
        .transpose()
        .map_err(|_| io::Error::from(io::ErrorKind::InvalidInput))?;
    let data = data
        .map(CString::new)
        .transpose()
        .map_err(|_| io::Error::from(io::ErrorKind::InvalidInput))?;
    let ptr = |c: &Option<CString>| c.as_ref().map_or(std::ptr::null(), |s| s.as_ptr());
    // SAFETY: every pointer is either null or points to a NUL-terminated CString that outlives the call;
    // `data` is a string option list for the file systems we use (tmpfs, proc), never a binary blob.
    check(unsafe { libc::mount(ptr(&source), target.as_ptr(), ptr(&fstype), flags, ptr(&data).cast()) }).map(drop)
}

/// `umount2(2)`.
pub fn umount2(target: &Path, flags: libc::c_int) -> io::Result<()> {
    let target = cpath(target)?;
    // SAFETY: `target` is a valid NUL-terminated path that lives until the call returns.
    check(unsafe { libc::umount2(target.as_ptr(), flags) }).map(drop)
}

/// `pivot_root(2)`.
pub fn pivot_root(new_root: &Path, put_old: &Path) -> io::Result<()> {
    let new_root = cpath(new_root)?;
    let put_old = cpath(put_old)?;
    // SAFETY: both arguments are valid NUL-terminated paths; the syscall has no other memory arguments.
    check_long(unsafe { libc::syscall(libc::SYS_pivot_root, new_root.as_ptr(), put_old.as_ptr()) }).map(drop)
}

/// `sethostname(2)`.
pub fn sethostname(name: &str) -> io::Result<()> {
    // SAFETY: the pointer and length describe the bytes of `name`, which outlives the call.
    check(unsafe { libc::sethostname(name.as_ptr().cast(), name.len()) }).map(drop)
}

/// `setgroups(0, NULL)`: no supplementary groups.
pub fn clear_groups() -> io::Result<()> {
    // SAFETY: a zero-length list with a null pointer is the documented way to drop all groups.
    check(unsafe { libc::setgroups(0, std::ptr::null()) }).map(drop)
}

/// `setresgid(2)` with the same id for real, effective and saved.
pub fn set_gid(gid: libc::gid_t) -> io::Result<()> {
    // SAFETY: integer arguments only.
    check(unsafe { libc::setresgid(gid, gid, gid) }).map(drop)
}

/// `setresuid(2)` with the same id for real, effective and saved.
pub fn set_uid(uid: libc::uid_t) -> io::Result<()> {
    // SAFETY: integer arguments only.
    check(unsafe { libc::setresuid(uid, uid, uid) }).map(drop)
}

fn prctl(option: libc::c_int, arg2: libc::c_ulong) -> io::Result<libc::c_int> {
    // SAFETY: the prctl options used in this crate take integer arguments only; unused ones are zero.
    check(unsafe { libc::prctl(option, arg2, 0 as libc::c_ulong, 0 as libc::c_ulong, 0 as libc::c_ulong) })
}

/// Drops every capability from the bounding set, then clears the ambient set.
pub fn drop_capabilities() -> io::Result<()> {
    for cap in 0..64 {
        match prctl(libc::PR_CAPBSET_DROP, cap) {
            Ok(_) => {}
            Err(e) if e.raw_os_error() == Some(libc::EINVAL) => break,
            Err(e) => return Err(e),
        }
    }
    prctl(libc::PR_CAP_AMBIENT, libc::PR_CAP_AMBIENT_CLEAR_ALL as libc::c_ulong).map(drop)
}

/// `PR_SET_NO_NEW_PRIVS`: execve can never grant privileges again (setuid bits, file capabilities).
pub fn set_no_new_privs() -> io::Result<()> {
    prctl(libc::PR_SET_NO_NEW_PRIVS, 1).map(drop)
}

/// `PR_SET_PDEATHSIG`: the kernel sends `signal` to this process when its parent dies.
pub fn set_parent_death_signal(signal: libc::c_int) -> io::Result<()> {
    prctl(libc::PR_SET_PDEATHSIG, signal as libc::c_ulong).map(drop)
}

/// `PR_SET_DUMPABLE`: a non-dumpable process's `/proc/<pid>` files belong to root and cannot be ptraced.
pub fn set_dumpable(dumpable: bool) -> io::Result<()> {
    prctl(libc::PR_SET_DUMPABLE, libc::c_ulong::from(dumpable)).map(drop)
}

/// `setrlimit(2)`.
pub fn set_rlimit(resource: libc::__rlimit_resource_t, soft: u64, hard: u64) -> io::Result<()> {
    let limit = libc::rlimit {
        rlim_cur: soft,
        rlim_max: hard,
    };
    // SAFETY: `limit` is a valid rlimit structure on the stack for the duration of the call.
    check(unsafe { libc::setrlimit(resource, &raw const limit) }).map(drop)
}

/// Closes every file descriptor numbered `from` or higher (`close_range(2)`).
pub fn close_fds_from(from: libc::c_uint) -> io::Result<()> {
    // SAFETY: close_range only closes descriptors of this process; no Rust object owns those numbers at
    // this point (the caller is about to exec), so no OwnedFd will be closed twice.
    check_long(unsafe { libc::syscall(libc::SYS_close_range, from, libc::c_uint::MAX, 0 as libc::c_uint) }).map(drop)
}

/// `dup2(2)`. The new descriptor does not have `FD_CLOEXEC`.
pub fn dup2(old: RawFd, new: RawFd) -> io::Result<()> {
    // SAFETY: integer arguments only; replacing `new` is the intent (stdio redirection before exec).
    check(unsafe { libc::dup2(old, new) }).map(drop)
}

/// `execve(2)`. Returns only on failure.
pub fn execve(path: &CStr, argv: &[CString], envp: &[CString]) -> io::Error {
    let mut argv_ptrs: Vec<*const libc::c_char> = argv.iter().map(|a| a.as_ptr()).collect();
    argv_ptrs.push(std::ptr::null());
    let mut envp_ptrs: Vec<*const libc::c_char> = envp.iter().map(|e| e.as_ptr()).collect();
    envp_ptrs.push(std::ptr::null());
    // SAFETY: `path` is NUL-terminated; both arrays are null-terminated and point into CStrings that stay
    // alive until execve either replaces the process image or returns an error.
    unsafe { libc::execve(path.as_ptr(), argv_ptrs.as_ptr(), envp_ptrs.as_ptr()) };
    io::Error::last_os_error()
}

/// `_exit(2)`: ends the process immediately, without running destructors or atexit handlers.
/// Used in forked children so they never return into the parent's code path.
pub fn exit_now(code: libc::c_int) -> ! {
    // SAFETY: _exit is always safe to call; skipping destructors is intended in a forked child.
    unsafe { libc::_exit(code) }
}

/// A finished child process.
#[derive(Debug, Clone, Copy)]
pub struct Exit {
    pub pid: libc::pid_t,
    /// Raw wait status; decode with [`libc::WIFEXITED`] and friends.
    pub status: libc::c_int,
}

impl Exit {
    #[must_use]
    pub fn code(&self) -> Option<i32> {
        libc::WIFEXITED(self.status).then(|| libc::WEXITSTATUS(self.status))
    }
    #[must_use]
    pub fn signal(&self) -> Option<i32> {
        libc::WIFSIGNALED(self.status).then(|| libc::WTERMSIG(self.status))
    }
}

/// `waitpid(2)`. With `nohang`, returns `Ok(None)` when the child is still running.
pub fn wait_pid(pid: libc::pid_t, nohang: bool) -> io::Result<Option<Exit>> {
    let mut status: libc::c_int = 0;
    let options = if nohang { libc::WNOHANG } else { 0 };
    loop {
        // SAFETY: `status` is a valid, writable int for the duration of the call.
        let ret = unsafe { libc::waitpid(pid, &raw mut status, options) };
        match ret {
            -1 if io::Error::last_os_error().raw_os_error() == Some(libc::EINTR) => {}
            -1 => return Err(io::Error::last_os_error()),
            0 => return Ok(None),
            pid => return Ok(Some(Exit { pid, status })),
        }
    }
}

/// `kill(2)`.
pub fn kill(pid: libc::pid_t, signal: libc::c_int) -> io::Result<()> {
    // SAFETY: integer arguments only.
    check(unsafe { libc::kill(pid, signal) }).map(drop)
}

/// A pipe whose both ends have `O_CLOEXEC`: (read end, write end).
pub fn pipe() -> io::Result<(OwnedFd, OwnedFd)> {
    let mut fds = [0 as libc::c_int; 2];
    // SAFETY: `fds` is a writable array of two ints, as pipe2 requires.
    check(unsafe { libc::pipe2(fds.as_mut_ptr(), libc::O_CLOEXEC) })?;
    // SAFETY: pipe2 succeeded, so both numbers are fresh descriptors owned by nobody else.
    Ok(unsafe { (OwnedFd::from_raw_fd(fds[0]), OwnedFd::from_raw_fd(fds[1])) })
}

/// Clears `FD_CLOEXEC` so the descriptor survives `execve` (for the stdio files of the sandboxed program).
pub fn clear_cloexec(fd: &impl AsRawFd) -> io::Result<()> {
    // SAFETY: fcntl with F_SETFD and an integer flag argument; the descriptor is owned by `fd`.
    check(unsafe { libc::fcntl(fd.as_raw_fd(), libc::F_SETFD, 0) }).map(drop)
}

/// `write(2)` of the whole buffer to a raw descriptor number, retrying on short writes.
/// For the last-resort error reports of a forked child, where no `File` owns the descriptor.
pub fn write_fd(fd: RawFd, mut bytes: &[u8]) -> io::Result<()> {
    while !bytes.is_empty() {
        // SAFETY: the pointer and length describe the live slice `bytes`; an invalid fd only yields EBADF.
        let n = unsafe { libc::write(fd, bytes.as_ptr().cast(), bytes.len()) };
        if n < 0 {
            let e = io::Error::last_os_error();
            if e.raw_os_error() == Some(libc::EINTR) {
                continue;
            }
            return Err(e);
        }
        bytes = &bytes[n as usize..];
    }
    Ok(())
}

/// Sets `FD_CLOEXEC` on a raw descriptor number (used after `dup2` onto a fixed number).
pub fn set_cloexec(fd: RawFd) -> io::Result<()> {
    // SAFETY: fcntl with F_SETFD and an integer flag argument; an invalid number only yields EBADF.
    check(unsafe { libc::fcntl(fd, libc::F_SETFD, libc::FD_CLOEXEC) }).map(drop)
}

/// The `MS_*` flags a bind remount of `path`'s mount must keep. In a user namespace the kernel refuses a
/// remount that would drop "locked" flags (nosuid, nodev, noexec, atime mode) of the original mount.
pub fn mount_flags(path: &Path) -> io::Result<libc::c_ulong> {
    let p = cpath(path)?;
    // SAFETY: an all-zero statvfs is a valid value of this plain-data struct; the kernel overwrites it.
    let mut st: libc::statvfs = unsafe { std::mem::zeroed() };
    // SAFETY: `p` is NUL-terminated and `st` is a valid, writable statvfs for the duration of the call.
    check(unsafe { libc::statvfs(p.as_ptr(), &raw mut st) })?;
    let f = st.f_flag;
    let mut out = 0;
    for (st_flag, ms_flag) in [
        (libc::ST_RDONLY, libc::MS_RDONLY),
        (libc::ST_NOSUID, libc::MS_NOSUID),
        (libc::ST_NODEV, libc::MS_NODEV),
        (libc::ST_NOEXEC, libc::MS_NOEXEC),
        (libc::ST_NOATIME, libc::MS_NOATIME),
        (libc::ST_NODIRATIME, libc::MS_NODIRATIME),
        (libc::ST_RELATIME, libc::MS_RELATIME),
    ] {
        if f & st_flag != 0 {
            out |= ms_flag;
        }
    }
    Ok(out)
}

/// Installs a seccomp BPF filter for the calling thread and all its future children.
/// Sets `no_new_privs` first, which the kernel requires for an unprivileged filter.
pub fn install_seccomp(filter: &[SockFilter]) -> io::Result<()> {
    let len = u16::try_from(filter.len()).map_err(|_| io::Error::from(io::ErrorKind::InvalidInput))?;
    set_no_new_privs()?;
    let prog = libc::sock_fprog {
        len,
        filter: filter.as_ptr().cast_mut(),
    };
    // SAFETY: `prog` points to `len` valid instructions in `filter`, which outlives the call; the kernel
    // copies and verifies the program before returning, so the memory is not used afterwards.
    check(unsafe {
        libc::prctl(
            libc::PR_SET_SECCOMP,
            libc::SECCOMP_MODE_FILTER as libc::c_ulong,
            &raw const prog,
            0,
            0,
        )
    })
    .map(drop)
}

/// Sets the disposition of `signal` to "ignore" (true) or the default action (false).
pub fn set_signal_ignored(signal: libc::c_int, ignored: bool) -> io::Result<()> {
    let handler = if ignored { libc::SIG_IGN } else { libc::SIG_DFL };
    // SAFETY: SIG_IGN and SIG_DFL are the two dispositions that involve no handler function.
    let previous = unsafe { libc::signal(signal, handler) };
    if previous == libc::SIG_ERR {
        Err(io::Error::last_os_error())
    } else {
        Ok(())
    }
}

/// Credentials of the process on the other end of a Unix socket (`SO_PEERCRED`).
#[derive(Debug, Clone, Copy)]
pub struct PeerCred {
    pub pid: libc::pid_t,
    pub uid: libc::uid_t,
    pub gid: libc::gid_t,
}

pub fn peer_credentials(socket: &impl AsRawFd) -> io::Result<PeerCred> {
    let mut cred = libc::ucred { pid: 0, uid: 0, gid: 0 };
    let mut len = size_of::<libc::ucred>() as libc::socklen_t;
    // SAFETY: `cred` and `len` are valid and writable; `len` holds the size of `cred`, as getsockopt needs.
    check(unsafe {
        libc::getsockopt(
            socket.as_raw_fd(),
            libc::SOL_SOCKET,
            libc::SO_PEERCRED,
            (&raw mut cred).cast(),
            &raw mut len,
        )
    })?;
    Ok(PeerCred {
        pid: cred.pid,
        uid: cred.uid,
        gid: cred.gid,
    })
}

/// Effective user id of the calling process.
#[must_use]
pub fn effective_uid() -> libc::uid_t {
    // SAFETY: geteuid has no arguments and cannot fail.
    unsafe { libc::geteuid() }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn thread_count_sees_the_test_threads() {
        assert!(thread_count().unwrap() >= 1);
    }

    #[test]
    fn fork_refuses_in_a_multithreaded_process() {
        // The test harness runs tests on worker threads, so this process has at least two threads.
        if thread_count().unwrap() > 1 {
            assert!(fork().is_err());
            assert!(clone_namespaces(libc::CLONE_NEWNS).is_err());
        }
    }

    #[test]
    fn pipe_is_cloexec() {
        let (r, w) = pipe().unwrap();
        for fd in [r.as_raw_fd(), w.as_raw_fd()] {
            // SAFETY: querying flags of a descriptor owned by this test.
            let flags = unsafe { libc::fcntl(fd, libc::F_GETFD) };
            assert_eq!(flags & libc::FD_CLOEXEC, libc::FD_CLOEXEC);
        }
    }

    #[test]
    fn clone_rejects_vm_sharing() {
        assert!(clone_namespaces(libc::CLONE_VM).is_err());
    }
}
