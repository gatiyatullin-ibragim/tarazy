//! Seccomp allow-lists, one per language stage (brief 6.1), compiled to a classic BPF program.
//!
//! The lists started from `strace -f` of g++ 14.2 compiling and of C++/Python 3.13 programs running in
//! the sandbox rootfs (aarch64, Debian trixie), then `x86_64` legacy variants of the same calls were added
//! (`open`, `stat`, `fork`, ...). Anything else kills the whole process with `SIGSYS`, which the judge
//! reports as SV. Two calls get a softer answer:
//! - `clone3` returns `ENOSYS`, because its flags live in memory that BPF cannot inspect; glibc then falls
//!   back to `clone`, whose flags are a register and can be checked.
//! - in run profiles `clone` is allowed only with `CLONE_THREAD` (threads yes, new processes no).
//! - in the compile profile `socket` returns `EACCES`: glibc's user and host lookups (NSS, nscd) probe a
//!   Unix socket, and a compiler or build tool may do such a lookup. The network namespace is empty anyway.
//!   In run profiles `socket` kills, so a solution that tries the network gets SV.

use serde::Deserialize;
use tarazy_sys::SockFilter;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Profile {
    /// Compiled programs (C++): no new processes, no files outside the sandbox view.
    Native,
    /// The `CPython` interpreter running a solution.
    Python,
    /// Compilers and build tools: may start child processes (cc1plus, as, ld), bounded by `pids.max`.
    Compile,
}

const RET_KILL_PROCESS: u32 = 0x8000_0000;
const RET_ERRNO: u32 = 0x0005_0000;
const RET_ALLOW: u32 = 0x7fff_0000;

const LD_W_ABS: u16 = 0x20;
const JEQ_K: u16 = 0x15;
const JGE_K: u16 = 0x35;
const JSET_K: u16 = 0x45;
const RET_K: u16 = 0x06;

// struct seccomp_data { int nr; __u32 arch; __u64 instruction_pointer; __u64 args[6]; }
const OFF_NR: u32 = 0;
const OFF_ARCH: u32 = 4;
const OFF_ARG0_LOW: u32 = 16; // little-endian: the low 32 bits of args[0] come first

#[cfg(target_arch = "x86_64")]
const AUDIT_ARCH: u32 = 0xC000_003E;
#[cfg(target_arch = "aarch64")]
const AUDIT_ARCH: u32 = 0xC000_00B7;
#[cfg(target_arch = "x86_64")]
const X32_SYSCALL_BIT: u32 = 0x4000_0000;

fn stmt(code: u16, k: u32) -> SockFilter {
    SockFilter { code, jt: 0, jf: 0, k }
}
fn jump(code: u16, k: u32, jt: u8, jf: u8) -> SockFilter {
    SockFilter { code, jt, jf, k }
}

fn nr(n: libc::c_long) -> u32 {
    u32::try_from(n).unwrap_or(u32::MAX)
}

/// Calls every profile needs: memory, signals, time, reading and writing open files, `execve` of the
/// program itself (the filter is installed just before it).
fn base() -> Vec<libc::c_long> {
    #[allow(clippy::wildcard_imports, reason = "the lists are nothing but SYS_* names")]
    use libc::*;
    #[cfg_attr(not(target_arch = "x86_64"), allow(unused_mut))]
    let mut v = vec![
        SYS_read,
        SYS_write,
        SYS_readv,
        SYS_writev,
        SYS_pread64,
        SYS_pwrite64,
        SYS_lseek,
        SYS_close,
        SYS_fstat,
        SYS_newfstatat,
        SYS_statx,
        SYS_openat,
        SYS_faccessat,
        SYS_faccessat2,
        SYS_readlinkat,
        SYS_getdents64,
        SYS_getcwd,
        SYS_fcntl,
        SYS_ioctl,
        SYS_dup,
        SYS_dup3,
        SYS_fadvise64,
        SYS_mmap,
        SYS_munmap,
        SYS_mprotect,
        SYS_mremap,
        SYS_madvise,
        SYS_brk,
        SYS_membarrier,
        SYS_rt_sigaction,
        SYS_rt_sigprocmask,
        SYS_rt_sigreturn,
        SYS_sigaltstack,
        SYS_tgkill,
        SYS_kill,
        SYS_futex,
        SYS_set_tid_address,
        SYS_set_robust_list,
        SYS_rseq,
        SYS_sched_getaffinity,
        SYS_sched_yield,
        SYS_clock_gettime,
        SYS_clock_getres,
        SYS_clock_nanosleep,
        SYS_nanosleep,
        SYS_gettimeofday,
        SYS_getpid,
        SYS_gettid,
        SYS_getppid,
        SYS_getuid,
        SYS_geteuid,
        SYS_getgid,
        SYS_getegid,
        SYS_prlimit64,
        SYS_getrandom,
        SYS_uname,
        SYS_getrusage,
        SYS_times,
        SYS_ppoll,
        SYS_pselect6,
        SYS_exit,
        SYS_exit_group,
        SYS_execve,
    ];
    #[cfg(target_arch = "x86_64")]
    v.extend([
        SYS_open,
        SYS_stat,
        SYS_lstat,
        SYS_access,
        SYS_readlink,
        SYS_arch_prctl,
        SYS_dup2,
        SYS_poll,
        SYS_select,
        SYS_time,
        SYS_getdents,
    ]);
    v
}

fn compile_extra() -> Vec<libc::c_long> {
    #[allow(clippy::wildcard_imports, reason = "the lists are nothing but SYS_* names")]
    use libc::*;
    #[cfg_attr(not(target_arch = "x86_64"), allow(unused_mut))]
    let mut v = vec![
        SYS_clone,
        SYS_wait4,
        SYS_waitid,
        SYS_pipe2,
        SYS_unlinkat,
        SYS_renameat,
        SYS_renameat2,
        SYS_mkdirat,
        SYS_fchmodat,
        SYS_fchmod,
        SYS_umask,
        SYS_utimensat,
        SYS_ftruncate,
        SYS_fsync,
        SYS_flock,
        SYS_symlinkat,
        SYS_linkat,
        SYS_sysinfo,
        SYS_chdir,
        SYS_fchdir,
        SYS_setpgid,
        SYS_getpgid,
        SYS_setsid,
        SYS_getsid,
        SYS_kill,
    ];
    #[cfg(target_arch = "x86_64")]
    v.extend([
        SYS_fork,
        SYS_vfork,
        SYS_pipe,
        SYS_unlink,
        SYS_rename,
        SYS_mkdir,
        SYS_chmod,
        SYS_rmdir,
        SYS_getpgrp,
    ]);
    v
}

impl Profile {
    #[must_use]
    pub fn allowed(self) -> Vec<libc::c_long> {
        let mut v = base();
        match self {
            Profile::Native => {}
            Profile::Python => v.push(libc::SYS_sysinfo),
            Profile::Compile => v.extend(compile_extra()),
        }
        v.sort_unstable();
        v.dedup();
        v
    }

    fn threads_only(self) -> bool {
        !matches!(self, Profile::Compile)
    }

    /// The BPF program for this profile on the architecture the runner was built for.
    #[must_use]
    pub fn program(self) -> Vec<SockFilter> {
        let mut p = vec![
            stmt(LD_W_ABS, OFF_ARCH),
            jump(JEQ_K, AUDIT_ARCH, 1, 0),
            stmt(RET_K, RET_KILL_PROCESS),
            stmt(LD_W_ABS, OFF_NR),
        ];
        #[cfg(target_arch = "x86_64")]
        p.extend([jump(JGE_K, X32_SYSCALL_BIT, 0, 1), stmt(RET_K, RET_KILL_PROCESS)]);
        #[cfg(not(target_arch = "x86_64"))]
        let _ = JGE_K;

        p.extend([
            jump(JEQ_K, nr(libc::SYS_clone3), 0, 1),
            stmt(RET_K, RET_ERRNO | libc::ENOSYS as u32),
        ]);
        if self == Profile::Compile {
            p.extend([
                jump(JEQ_K, nr(libc::SYS_socket), 0, 1),
                stmt(RET_K, RET_ERRNO | libc::EACCES as u32),
            ]);
        }
        if self.threads_only() {
            p.extend([
                jump(JEQ_K, nr(libc::SYS_clone), 0, 4),
                stmt(LD_W_ABS, OFF_ARG0_LOW),
                jump(JSET_K, libc::CLONE_THREAD as u32, 0, 1),
                stmt(RET_K, RET_ALLOW),
                stmt(RET_K, RET_KILL_PROCESS),
            ]);
        }
        for n in self.allowed() {
            p.extend([jump(JEQ_K, nr(n), 0, 1), stmt(RET_K, RET_ALLOW)]);
        }
        p.push(stmt(RET_K, RET_KILL_PROCESS));
        p
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A tiny interpreter for the subset of classic BPF we emit, to test the programs without a kernel.
    fn run(prog: &[SockFilter], arch: u32, nr: u32, arg0: u64) -> u32 {
        let mut data = [0u8; 64];
        data[0..4].copy_from_slice(&nr.to_le_bytes());
        data[4..8].copy_from_slice(&arch.to_le_bytes());
        data[16..24].copy_from_slice(&arg0.to_le_bytes());
        let (mut pc, mut a) = (0usize, 0u32);
        loop {
            let i = prog[pc];
            pc += 1;
            match i.code {
                LD_W_ABS => {
                    let o = i.k as usize;
                    a = u32::from_le_bytes(data[o..o + 4].try_into().unwrap());
                }
                RET_K => return i.k,
                JEQ_K | JGE_K | JSET_K => {
                    let taken = match i.code {
                        JEQ_K => a == i.k,
                        JGE_K => a >= i.k,
                        _ => a & i.k != 0,
                    };
                    pc += usize::from(if taken { i.jt } else { i.jf });
                }
                other => panic!("unexpected opcode {other:#x}"),
            }
        }
    }

    fn n(x: libc::c_long) -> u32 {
        nr(x)
    }

    #[test]
    fn programs_fit_the_kernel_limit() {
        for p in [Profile::Native, Profile::Python, Profile::Compile] {
            assert!(p.program().len() < 4096);
        }
    }

    #[test]
    fn wrong_architecture_is_killed() {
        let prog = Profile::Compile.program();
        assert_eq!(run(&prog, 0x4000_0003, n(libc::SYS_read), 0), RET_KILL_PROCESS);
    }

    #[test]
    fn run_profiles_allow_io_and_deny_dangerous_calls() {
        for p in [Profile::Native, Profile::Python] {
            let prog = p.program();
            assert_eq!(run(&prog, AUDIT_ARCH, n(libc::SYS_write), 0), RET_ALLOW);
            for bad in [
                libc::SYS_ptrace,
                libc::SYS_mount,
                libc::SYS_socket,
                libc::SYS_connect,
                libc::SYS_unshare,
                libc::SYS_setns,
                libc::SYS_bpf,
                libc::SYS_perf_event_open,
                libc::SYS_keyctl,
                libc::SYS_pivot_root,
                libc::SYS_setuid,
                libc::SYS_chroot,
                libc::SYS_reboot,
                libc::SYS_process_vm_readv,
            ] {
                assert_eq!(
                    run(&prog, AUDIT_ARCH, n(bad), 0),
                    RET_KILL_PROCESS,
                    "{p:?} syscall {bad}"
                );
            }
        }
    }

    #[test]
    fn run_profiles_allow_threads_but_not_processes() {
        let prog = Profile::Native.program();
        let thread = (libc::CLONE_VM | libc::CLONE_THREAD | libc::CLONE_SIGHAND) as u64;
        assert_eq!(run(&prog, AUDIT_ARCH, n(libc::SYS_clone), thread), RET_ALLOW);
        assert_eq!(
            run(&prog, AUDIT_ARCH, n(libc::SYS_clone), libc::SIGCHLD as u64),
            RET_KILL_PROCESS
        );
        assert_eq!(
            run(&prog, AUDIT_ARCH, n(libc::SYS_clone3), 0),
            RET_ERRNO | libc::ENOSYS as u32
        );
    }

    #[test]
    fn compile_profile_allows_child_processes_only() {
        let prog = Profile::Compile.program();
        assert_eq!(
            run(&prog, AUDIT_ARCH, n(libc::SYS_clone), libc::SIGCHLD as u64),
            RET_ALLOW
        );
        assert_eq!(run(&prog, AUDIT_ARCH, n(libc::SYS_wait4), 0), RET_ALLOW);
        assert_eq!(
            run(&prog, AUDIT_ARCH, n(libc::SYS_socket), 0),
            RET_ERRNO | libc::EACCES as u32
        );
        assert_eq!(run(&prog, AUDIT_ARCH, n(libc::SYS_connect), 0), RET_KILL_PROCESS);
        assert_eq!(run(&prog, AUDIT_ARCH, n(libc::SYS_ptrace), 0), RET_KILL_PROCESS);
    }

    #[cfg(target_arch = "x86_64")]
    #[test]
    fn x32_abi_is_killed() {
        let prog = Profile::Native.program();
        assert_eq!(
            run(&prog, AUDIT_ARCH, n(libc::SYS_write) | X32_SYSCALL_BIT, 0),
            RET_KILL_PROCESS
        );
    }
}
