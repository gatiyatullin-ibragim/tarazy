//! Verdicts (brief 6.3), their priority, and the built-in checkers.
//!
//! Priority when several conditions hold at once, highest first:
//! **IE > SV > MLE > OLE > TLE > RE > checker (OK / WA)**.
//! Rationale: a platform failure says nothing about the program (IE); a forbidden system call is a hard
//! stop that may cause any later symptom (SV); running out of memory makes the kernel kill the program,
//! which would otherwise look like RE or TLE (MLE); output beyond the limit ends with SIGXFSZ, which would
//! look like RE (OLE); a time limit kill would look like RE through SIGKILL (TLE).

use serde::{Deserialize, Serialize};
use tarazy_runner::{RunReport, Termination};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
pub enum Verdict {
    OK,
    WA,
    TLE,
    MLE,
    RE,
    CE,
    OLE,
    SV,
    IE,
}

/// Verdict decided by how the program ended; `None` means it ended normally and the checker decides.
#[must_use]
pub fn from_run(r: &RunReport, cpu_limit_ms: u32) -> Option<Verdict> {
    if matches!(r.termination, Termination::InternalError { .. }) {
        return Some(Verdict::IE);
    }
    if matches!(r.termination, Termination::Signaled { signal } if signal == libc::SIGSYS) {
        return Some(Verdict::SV);
    }
    if r.oom_killed {
        return Some(Verdict::MLE);
    }
    if r.output_limit_hit {
        return Some(Verdict::OLE);
    }
    // A program can finish a few milliseconds past the limit between two polls: still TLE.
    if matches!(r.termination, Termination::CpuLimit | Termination::WallLimit)
        || r.cpu_us > u64::from(cpu_limit_ms) * 1000
    {
        return Some(Verdict::TLE);
    }
    match r.termination {
        Termination::Exited { code: 0 } => None,
        _ => Some(Verdict::RE),
    }
}

#[derive(Debug, Clone, Copy, PartialEq)]
pub enum Checker {
    /// Byte-for-byte equal.
    Exact,
    /// Equal sequences of whitespace-separated tokens.
    Tokens,
    /// Tokens; numbers equal within an absolute or relative error of `eps`.
    Float(f64),
}

impl std::str::FromStr for Checker {
    type Err = String;
    fn from_str(s: &str) -> Result<Self, Self::Err> {
        match s {
            "exact" => Ok(Self::Exact),
            "tokens" => Ok(Self::Tokens),
            _ => s
                .strip_prefix("float:")
                .and_then(|e| e.parse().ok())
                .filter(|e: &f64| *e > 0.0)
                .map(Self::Float)
                .ok_or_else(|| format!("unknown checker {s:?}; use exact, tokens or float:<eps>")),
        }
    }
}

fn tokens(b: &[u8]) -> impl Iterator<Item = &[u8]> {
    b.split(u8::is_ascii_whitespace).filter(|t| !t.is_empty())
}

fn float_eq(a: &[u8], b: &[u8], eps: f64) -> bool {
    let parse = |t: &[u8]| {
        std::str::from_utf8(t)
            .ok()
            .and_then(|s| s.parse::<f64>().ok())
            .filter(|v| v.is_finite())
    };
    match (parse(a), parse(b)) {
        (Some(x), Some(y)) => (x - y).abs() <= eps || (x - y).abs() <= eps * y.abs(),
        _ => a == b,
    }
}

impl Checker {
    /// Compares the program's output with the reference answer. The answer never enters the sandbox.
    #[must_use]
    pub fn accepts(self, output: &[u8], answer: &[u8]) -> bool {
        match self {
            Self::Exact => output == answer,
            Self::Tokens => tokens(output).eq(tokens(answer)),
            Self::Float(eps) => {
                let (mut o, mut a) = (tokens(output), tokens(answer));
                loop {
                    match (o.next(), a.next()) {
                        (None, None) => return true,
                        (Some(x), Some(y)) if float_eq(x, y, eps) => {}
                        _ => return false,
                    }
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use tarazy_runner::spec::REPORT_SCHEMA;

    fn report(t: Termination) -> RunReport {
        RunReport {
            termination: t,
            schema: REPORT_SCHEMA.into(),
            ..RunReport::internal_error("")
        }
    }

    #[test]
    fn priority_order_holds() {
        let mut r = report(Termination::Signaled { signal: libc::SIGSYS });
        r.oom_killed = true;
        r.output_limit_hit = true;
        assert_eq!(from_run(&r, 1000), Some(Verdict::SV));

        let mut r = report(Termination::CpuLimit);
        r.oom_killed = true;
        assert_eq!(from_run(&r, 1000), Some(Verdict::MLE));

        let mut r = report(Termination::Signaled { signal: libc::SIGXFSZ });
        r.output_limit_hit = true;
        assert_eq!(from_run(&r, 1000), Some(Verdict::OLE));

        let mut r = report(Termination::WallLimit);
        r.output_limit_hit = true;
        assert_eq!(from_run(&r, 1000), Some(Verdict::OLE));

        assert_eq!(from_run(&report(Termination::WallLimit), 1000), Some(Verdict::TLE));
        assert_eq!(
            from_run(&report(Termination::Signaled { signal: libc::SIGSEGV }), 1000),
            Some(Verdict::RE)
        );
        assert_eq!(
            from_run(&report(Termination::Exited { code: 3 }), 1000),
            Some(Verdict::RE)
        );
        assert_eq!(from_run(&report(Termination::Exited { code: 0 }), 1000), None);
        assert_eq!(from_run(&RunReport::internal_error("x"), 1000), Some(Verdict::IE));
    }

    #[test]
    fn finishing_just_past_the_limit_is_tle() {
        let mut r = report(Termination::Exited { code: 0 });
        r.cpu_us = 1_000_001;
        assert_eq!(from_run(&r, 1000), Some(Verdict::TLE));
    }

    #[test]
    fn checkers() {
        assert!(Checker::Tokens.accepts(b"1  2\n3\n", b"1 2 3"));
        assert!(!Checker::Tokens.accepts(b"1 2", b"1 2 3"));
        assert!(!Checker::Tokens.accepts(b"OK\n", b"3\n"));
        assert!(Checker::Exact.accepts(b"a\n", b"a\n"));
        assert!(!Checker::Exact.accepts(b"a", b"a\n"));
        assert!(Checker::Float(1e-6).accepts(b"0.3333333", b"0.33333333"));
        assert!(!Checker::Float(1e-9).accepts(b"0.3333", b"0.33333333"));
        assert!(!Checker::Float(1e-6).accepts(b"nan", b"0"));
        assert!(Checker::Float(1e-6).accepts(b"yes 1.0", b"yes 1"));
        assert_eq!("float:1e-6".parse::<Checker>(), Ok(Checker::Float(1e-6)));
        assert!("float:-1".parse::<Checker>().is_err());
    }
}
