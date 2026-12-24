//! `RunSpec` (the runner's only input) and `RunReport` (its only output), with the wire framing.
//! The JSON Schemas are `contracts/v1/run-spec.schema.json` and `run-report.schema.json`; the fixtures in
//! `contracts/v1/fixtures/run-spec` are checked against this parser in `tests/contract.rs`.

use std::collections::HashSet;
use std::io::{self, Read, Write};

use base64::Engine as _;
use base64::engine::general_purpose::STANDARD as B64;
use serde::{Deserialize, Serialize};

pub const SPEC_SCHEMA: &str = "tarazy.run-spec/1";
pub const REPORT_SCHEMA: &str = "tarazy.run-report/1";

/// Hard bounds that hold for every language and stage; manifests narrow them further.
pub const MAX_FILES: usize = 16;
pub const MAX_ARTIFACTS: usize = 4;
pub const MAX_INPUT_BYTES: usize = 64 * 1024 * 1024;
pub const MAX_FRAME_BYTES: u32 = 128 * 1024 * 1024;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Stage {
    Compile,
    Run,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Limits {
    pub cpu_ms: u32,
    pub wall_ms: u32,
    pub memory_kib: u64,
    pub output_kib: u32,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct InputFile {
    pub name: String,
    pub content_b64: String,
    #[serde(default)]
    pub executable: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct RunSpec {
    pub schema: String,
    pub language: String,
    pub stage: Stage,
    pub limits: Limits,
    #[serde(default)]
    pub files: Vec<InputFile>,
    #[serde(default)]
    pub stdin_b64: String,
    #[serde(default)]
    pub artifacts: Vec<String>,
}

/// A `RunSpec` whose every field was checked and whose files are decoded.
#[derive(Debug, Clone)]
pub struct ValidSpec {
    pub language: String,
    pub stage: Stage,
    pub limits: Limits,
    pub files: Vec<(String, Vec<u8>, bool)>,
    pub stdin: Vec<u8>,
    pub artifacts: Vec<String>,
}

#[derive(Debug, thiserror::Error, PartialEq, Eq)]
pub enum SpecError {
    #[error("unsupported schema {0:?}")]
    Schema(String),
    #[error("invalid language id {0:?}")]
    Language(String),
    #[error("limit {0} out of range")]
    Limit(&'static str),
    #[error("too many files or artifacts")]
    TooMany,
    #[error("invalid or duplicate file name {0:?}")]
    FileName(String),
    #[error("file {0:?} is not valid base64")]
    Base64(String),
    #[error("inputs exceed {MAX_INPUT_BYTES} bytes")]
    TooLarge,
    #[error("artifacts are only returned by the compile stage")]
    ArtifactsInRun,
}

/// File and artifact names: one path component, no hidden files, no traversal.
#[must_use]
pub fn valid_name(name: &str) -> bool {
    let mut chars = name.chars();
    matches!(chars.next(), Some(c) if c.is_ascii_alphanumeric())
        && name.len() <= 64
        && chars.all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | '-'))
}

#[must_use]
pub fn valid_language(id: &str) -> bool {
    let mut chars = id.chars();
    matches!(chars.next(), Some(c) if c.is_ascii_lowercase() || c.is_ascii_digit())
        && id.len() <= 32
        && chars.all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || matches!(c, '.' | '+' | '_' | '-'))
}

impl RunSpec {
    /// Checks the bounds that do not depend on a language manifest and decodes the payloads.
    pub fn validate(self) -> Result<ValidSpec, SpecError> {
        if self.schema != SPEC_SCHEMA {
            return Err(SpecError::Schema(self.schema));
        }
        if !valid_language(&self.language) {
            return Err(SpecError::Language(self.language));
        }
        let l = self.limits;
        if !(50..=60_000).contains(&l.cpu_ms) {
            return Err(SpecError::Limit("cpu_ms"));
        }
        if !(100..=120_000).contains(&l.wall_ms) || l.wall_ms < l.cpu_ms {
            return Err(SpecError::Limit("wall_ms"));
        }
        if !(16 * 1024..=4 * 1024 * 1024).contains(&l.memory_kib) {
            return Err(SpecError::Limit("memory_kib"));
        }
        if !(1..=262_144).contains(&l.output_kib) {
            return Err(SpecError::Limit("output_kib"));
        }
        if self.files.len() > MAX_FILES || self.artifacts.len() > MAX_ARTIFACTS {
            return Err(SpecError::TooMany);
        }
        if self.stage == Stage::Run && !self.artifacts.is_empty() {
            return Err(SpecError::ArtifactsInRun);
        }
        let mut seen = HashSet::new();
        let mut total = 0usize;
        let mut files = Vec::with_capacity(self.files.len());
        for f in self.files {
            if !valid_name(&f.name) || !seen.insert(f.name.clone()) {
                return Err(SpecError::FileName(f.name));
            }
            let bytes = B64
                .decode(&f.content_b64)
                .map_err(|_| SpecError::Base64(f.name.clone()))?;
            total += bytes.len();
            if total > MAX_INPUT_BYTES {
                return Err(SpecError::TooLarge);
            }
            files.push((f.name, bytes, f.executable));
        }
        let stdin = B64
            .decode(&self.stdin_b64)
            .map_err(|_| SpecError::Base64("stdin".into()))?;
        if total + stdin.len() > MAX_INPUT_BYTES {
            return Err(SpecError::TooLarge);
        }
        let mut art_seen = HashSet::new();
        for a in &self.artifacts {
            if !valid_name(a) || !art_seen.insert(a) {
                return Err(SpecError::FileName(a.clone()));
            }
        }
        Ok(ValidSpec {
            language: self.language,
            stage: self.stage,
            limits: l,
            files,
            stdin,
            artifacts: self.artifacts,
        })
    }
}

/// How the sandboxed program ended.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case", deny_unknown_fields)]
pub enum Termination {
    Exited {
        code: i32,
    },
    Signaled {
        signal: i32,
    },
    /// Killed by the runner: CPU time reached `limits.cpu_ms`.
    CpuLimit,
    /// Killed by the runner: elapsed time reached `limits.wall_ms`.
    WallLimit,
    /// The platform failed; the submission is not to blame (verdict IE).
    InternalError {
        message: String,
    },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct OutputFile {
    pub name: String,
    pub content_b64: String,
    pub executable: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct RunReport {
    pub schema: String,
    pub termination: Termination,
    /// The kernel OOM killer acted inside the run's cgroup (`memory.events` `oom_kill`).
    pub oom_killed: bool,
    /// A fork or thread creation failed at `pids.max` (`pids.events` `max`).
    pub pids_limit_hit: bool,
    /// The program wrote more than `limits.output_kib` (killed by `SIGXFSZ` or output truncated).
    pub output_limit_hit: bool,
    /// CPU time of the whole cgroup (user + system), from `cpu.stat` `usage_usec`.
    pub cpu_us: u64,
    /// From releasing the sandbox to the end of its init process, on `CLOCK_MONOTONIC`.
    pub wall_us: u64,
    /// `memory.peak` of the run's cgroup.
    pub memory_kib: u64,
    pub stdout_b64: String,
    pub stderr_b64: String,
    pub artifacts: Vec<OutputFile>,
}

impl RunReport {
    #[must_use]
    pub fn internal_error(message: impl Into<String>) -> Self {
        Self {
            schema: REPORT_SCHEMA.into(),
            termination: Termination::InternalError {
                message: message.into(),
            },
            oom_killed: false,
            pids_limit_hit: false,
            output_limit_hit: false,
            cpu_us: 0,
            wall_us: 0,
            memory_kib: 0,
            stdout_b64: String::new(),
            stderr_b64: String::new(),
            artifacts: Vec::new(),
        }
    }
}

/// What the runner answers on the socket: a report, or a refusal of the request itself.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "status", rename_all = "snake_case", deny_unknown_fields)]
pub enum Response {
    Ok {
        report: Box<RunReport>,
    },
    /// The request was invalid or not allowed; nothing was executed.
    Rejected {
        reason: String,
    },
}

#[must_use]
pub fn encode(bytes: &[u8]) -> String {
    B64.encode(bytes)
}

pub fn decode(text: &str) -> io::Result<Vec<u8>> {
    B64.decode(text)
        .map_err(|e| io::Error::new(io::ErrorKind::InvalidData, e))
}

/// Writes one frame: 4-byte big-endian length, then the JSON document.
pub fn write_frame<T: Serialize>(w: &mut impl Write, value: &T) -> io::Result<()> {
    let body = serde_json::to_vec(value).map_err(io::Error::other)?;
    let len = u32::try_from(body.len())
        .ok()
        .filter(|l| *l <= MAX_FRAME_BYTES)
        .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidInput, "frame too large"))?;
    w.write_all(&len.to_be_bytes())?;
    w.write_all(&body)?;
    w.flush()
}

/// Reads one frame and parses it. Oversized frames are rejected before allocation.
pub fn read_frame<T: for<'de> Deserialize<'de>>(r: &mut impl Read) -> io::Result<T> {
    let mut len = [0u8; 4];
    r.read_exact(&mut len)?;
    let len = u32::from_be_bytes(len);
    if len > MAX_FRAME_BYTES {
        return Err(io::Error::new(io::ErrorKind::InvalidData, "frame too large"));
    }
    let mut body = vec![0u8; len as usize];
    r.read_exact(&mut body)?;
    serde_json::from_slice(&body).map_err(|e| io::Error::new(io::ErrorKind::InvalidData, e))
}

#[cfg(test)]
mod tests {
    use super::*;
    use proptest::prelude::*;

    fn good() -> RunSpec {
        RunSpec {
            schema: SPEC_SCHEMA.into(),
            language: "cpp20-gcc".into(),
            stage: Stage::Run,
            limits: Limits {
                cpu_ms: 1000,
                wall_ms: 3000,
                memory_kib: 262_144,
                output_kib: 1024,
            },
            files: vec![InputFile {
                name: "main".into(),
                content_b64: encode(b"\x7fELF"),
                executable: true,
            }],
            stdin_b64: encode(b"1 2\n"),
            artifacts: vec![],
        }
    }

    #[test]
    fn accepts_a_normal_spec() {
        let v = good().validate().unwrap();
        assert_eq!(v.stdin, b"1 2\n");
        assert_eq!(v.files[0].1, b"\x7fELF");
    }

    #[test]
    fn rejects_traversal_and_hidden_names() {
        for name in ["../etc", "a/b", ".hidden", "", "x".repeat(65).as_str(), "naïve"] {
            let mut s = good();
            s.files[0].name = name.into();
            assert!(matches!(s.validate(), Err(SpecError::FileName(_))), "{name:?}");
        }
    }

    #[test]
    fn rejects_duplicates_and_bad_limits() {
        let mut s = good();
        s.files.push(s.files[0].clone());
        assert!(s.validate().is_err());
        let mut s = good();
        s.limits.wall_ms = 500;
        assert_eq!(s.validate().unwrap_err(), SpecError::Limit("wall_ms"));
        let mut s = good();
        s.limits.memory_kib = 1;
        assert_eq!(s.validate().unwrap_err(), SpecError::Limit("memory_kib"));
    }

    #[test]
    fn artifacts_only_from_compile() {
        let mut s = good();
        s.artifacts = vec!["main".into()];
        assert_eq!(s.validate().unwrap_err(), SpecError::ArtifactsInRun);
    }

    #[test]
    fn unknown_fields_are_rejected() {
        let mut v = serde_json::to_value(good()).unwrap();
        v["argv"] = serde_json::json!(["/bin/sh"]);
        assert!(serde_json::from_value::<RunSpec>(v).is_err());
    }

    #[test]
    fn frames_round_trip_and_reject_oversize() {
        let mut buf = Vec::new();
        write_frame(&mut buf, &good()).unwrap();
        let back: RunSpec = read_frame(&mut buf.as_slice()).unwrap();
        assert_eq!(back, good());
        let huge = (MAX_FRAME_BYTES + 1).to_be_bytes();
        assert!(read_frame::<RunSpec>(&mut huge.as_slice()).is_err());
    }

    proptest! {
        // Fuzz-style property: arbitrary bytes never panic the parser, and anything it accepts is valid.
        #[test]
        fn arbitrary_frames_never_panic(bytes in proptest::collection::vec(any::<u8>(), 0..512)) {
            let mut framed = (bytes.len() as u32).to_be_bytes().to_vec();
            framed.extend_from_slice(&bytes);
            if let Ok(spec) = read_frame::<RunSpec>(&mut framed.as_slice()) {
                let _ = spec.validate();
            }
        }

        #[test]
        fn names_accepted_are_single_safe_components(name in "\\PC{0,70}") {
            if valid_name(&name) {
                prop_assert!(!name.contains('/') && !name.starts_with('.') && name.len() <= 64);
            }
        }

        #[test]
        fn accepted_limits_are_within_bounds(cpu in 0u32..200_000, wall in 0u32..200_000, mem in 0u64..8_388_608, out in 0u32..600_000) {
            let mut spec = good();
            spec.limits = Limits { cpu_ms: cpu, wall_ms: wall, memory_kib: mem, output_kib: out };
            if let Ok(v) = spec.validate() {
                let l = v.limits;
                prop_assert!((50..=60_000).contains(&l.cpu_ms) && (100..=120_000).contains(&l.wall_ms));
                prop_assert!(l.wall_ms >= l.cpu_ms);
                prop_assert!((16_384..=4_194_304).contains(&l.memory_kib) && (1..=262_144).contains(&l.output_kib));
            }
        }

        #[test]
        fn mutated_json_never_panics(field in "[a-z_]{1,12}", value in any::<i64>()) {
            let mut v = serde_json::to_value(good()).unwrap();
            v["limits"][field.as_str()] = serde_json::json!(value);
            if let Ok(spec) = serde_json::from_value::<RunSpec>(v) {
                let _ = spec.validate();
            }
        }
    }
}
