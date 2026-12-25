//! Messages of `contracts/v1`: `judge-job` (in), `judge-result` and `judge-progress` (out).
//! The JSON Schemas are the source of truth; `tests/contracts.rs` checks these types against the fixtures.

use serde::{Deserialize, Serialize};
use tarazy_judge::verdict::{Checker, Verdict};

pub const JOB_SCHEMA: &str = "tarazy.judge-job/1";
pub const RESULT_SCHEMA: &str = "tarazy.judge-result/1";
pub const PROGRESS_SCHEMA: &str = "tarazy.judge-progress/1";

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Priority {
    Contest,
    Practice,
    Rejudge,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Kind {
    #[default]
    Judge,
    CustomRun,
    /// Run a test validator on every input; a test is valid when it exits 0.
    Validate,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct JobLimits {
    pub cpu_ms: u32,
    pub wall_ms: u32,
    pub memory_kib: u64,
    #[serde(default = "default_output_kib")]
    pub output_kib: u32,
}

fn default_output_kib() -> u32 {
    65_536
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct JobTest {
    pub ordinal: u32,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub subtask_no: Option<u32>,
    pub input_sha256: String,
    pub answer_sha256: String,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum CheckerKind {
    Exact,
    Tokens,
    Float,
    Custom,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct JobChecker {
    pub kind: CheckerKind,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub float_epsilon: Option<f64>,
    /// Custom only: checker manifest id (`checker-cpp20`).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub language: Option<String>,
    /// Custom only: checker source in object storage.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub source_sha256: Option<String>,
}

/// What decides a finished run, as the job asks for it.
#[derive(Debug, Clone, PartialEq)]
pub enum CheckSpec {
    Builtin(Checker),
    Program { language: String, source_sha256: String },
    ExitCode,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Job {
    pub schema: String,
    pub submission_id: String,
    pub attempt_no: u32,
    pub priority: Priority,
    #[serde(default)]
    pub kind: Kind,
    pub language: String,
    pub source: String,
    pub limits: JobLimits,
    pub tests: Vec<JobTest>,
    #[serde(default = "yes")]
    pub stop_on_first_failure: bool,
    pub checker: JobChecker,
    pub enqueued_at: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub trace_parent: Option<String>,
}

fn yes() -> bool {
    true
}

#[derive(Debug, thiserror::Error, PartialEq, Eq)]
pub enum JobError {
    #[error("not a {JOB_SCHEMA} message")]
    Schema,
    #[error("invalid submission_id")]
    SubmissionId,
    #[error("attempt_no must be at least 1")]
    Attempt,
    #[error("limits out of range")]
    Limits,
    #[error("tests must be 1..=1000 with ordinals 1..=n in order")]
    Tests,
    #[error("invalid sha256")]
    Sha,
    #[error("source longer than 65536 bytes")]
    Source,
    #[error("{0}")]
    Unsupported(&'static str),
}

/// Crockford base32 public id, 26 characters, no I L O U.
#[must_use]
pub fn valid_public_id(id: &str) -> bool {
    id.len() == 26
        && id
            .bytes()
            .all(|b| matches!(b, b'0'..=b'9' | b'A'..=b'H' | b'J' | b'K' | b'M' | b'N' | b'P'..=b'T' | b'V'..=b'Z'))
}

#[must_use]
pub fn valid_sha256(s: &str) -> bool {
    s.len() == 64 && s.bytes().all(|b| matches!(b, b'0'..=b'9' | b'a'..=b'f'))
}

impl Job {
    /// The schema's bounds plus what this worker can do. A job that fails here is answered with IE, never retried.
    pub fn validate(&self) -> Result<(), JobError> {
        if self.schema != JOB_SCHEMA {
            return Err(JobError::Schema);
        }
        if !valid_public_id(&self.submission_id) {
            return Err(JobError::SubmissionId);
        }
        if self.attempt_no < 1 {
            return Err(JobError::Attempt);
        }
        let l = self.limits;
        if !(100..=20_000).contains(&l.cpu_ms)
            || !(100..=60_000).contains(&l.wall_ms)
            || !(16_384..=2_097_152).contains(&l.memory_kib)
            || !(1..=262_144).contains(&l.output_kib)
        {
            return Err(JobError::Limits);
        }
        if self.source.len() > 65_536 {
            return Err(JobError::Source);
        }
        if self.tests.is_empty() || self.tests.len() > 1000 {
            return Err(JobError::Tests);
        }
        for (i, t) in self.tests.iter().enumerate() {
            if t.ordinal as usize != i + 1 {
                return Err(JobError::Tests);
            }
            if !valid_sha256(&t.input_sha256) || !valid_sha256(&t.answer_sha256) {
                return Err(JobError::Sha);
            }
        }
        if self.kind == Kind::CustomRun {
            return Err(JobError::Unsupported("custom runs are not implemented yet"));
        }
        self.check()?;
        Ok(())
    }

    /// Validation jobs ignore the checker (a test passes when the validator exits 0), but its shape is still
    /// checked, as the schema does.
    pub fn check(&self) -> Result<CheckSpec, JobError> {
        let declared = self.declared_checker()?;
        Ok(if self.kind == Kind::Validate {
            CheckSpec::ExitCode
        } else {
            declared
        })
    }

    fn declared_checker(&self) -> Result<CheckSpec, JobError> {
        match self.checker.kind {
            CheckerKind::Exact => Ok(CheckSpec::Builtin(Checker::Exact)),
            CheckerKind::Tokens => Ok(CheckSpec::Builtin(Checker::Tokens)),
            CheckerKind::Float => match self.checker.float_epsilon {
                Some(e) if e > 0.0 && e.is_finite() => Ok(CheckSpec::Builtin(Checker::Float(e))),
                _ => Err(JobError::Unsupported("float checker needs a positive float_epsilon")),
            },
            CheckerKind::Custom => match (&self.checker.language, &self.checker.source_sha256) {
                (Some(language), Some(sha)) if language.starts_with("checker-") && valid_sha256(sha) => {
                    Ok(CheckSpec::Program {
                        language: language.clone(),
                        source_sha256: sha.clone(),
                    })
                }
                _ => Err(JobError::Unsupported(
                    "custom checker needs a checker-* language and a source_sha256",
                )),
            },
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Status {
    Judged,
    Failed,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ResultTest {
    pub ordinal: u32,
    pub verdict: Verdict,
    pub cpu_ms: u64,
    pub wall_ms: u64,
    pub memory_kib: u64,
    pub exit_code: Option<i32>,
    pub signal: Option<i32>,
    pub reruns: u32,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct JudgeResult {
    pub schema: String,
    pub submission_id: String,
    pub attempt_no: u32,
    pub status: Status,
    pub verdict: Verdict,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub score: Option<f64>,
    #[serde(default, skip_serializing_if = "String::is_empty")]
    pub compile_log: String,
    pub tests: Vec<ResultTest>,
    #[serde(default, skip_serializing_if = "String::is_empty")]
    pub internal_error: String,
    pub worker_id: String,
    pub finished_at: String,
}

/// `internal_error` is capped by the contract; the full text goes to the worker's log.
pub const INTERNAL_ERROR_CHARS: usize = 2048;

impl JudgeResult {
    /// A failed attempt: verdict IE, no tests. Used for poison jobs, dead letters and unreachable runners.
    #[must_use]
    pub fn failed(submission_id: &str, attempt_no: u32, worker_id: &str, error: &str, finished_at: String) -> Self {
        Self {
            schema: RESULT_SCHEMA.into(),
            submission_id: submission_id.into(),
            attempt_no,
            status: Status::Failed,
            verdict: Verdict::IE,
            score: None,
            compile_log: String::new(),
            tests: vec![],
            internal_error: error.chars().take(INTERNAL_ERROR_CHARS).collect(),
            worker_id: worker_id.into(),
            finished_at,
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Stage {
    Accepted,
    Compiling,
    Running,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ProgressTest {
    pub ordinal: u32,
    pub verdict: Verdict,
    pub cpu_ms: u64,
    pub wall_ms: u64,
    pub memory_kib: u64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Progress {
    pub schema: String,
    pub submission_id: String,
    pub attempt_no: u32,
    pub seq: u64,
    pub stage: Stage,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub test: Option<ProgressTest>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub tests_total: Option<u32>,
    pub at: String,
}
