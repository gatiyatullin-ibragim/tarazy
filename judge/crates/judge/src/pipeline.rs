//! Compile once, run every test in the sandbox, check outside the sandbox.

use std::collections::HashMap;
use std::path::{Path, PathBuf};

use serde::Serialize;
use tarazy_runner::language::Manifest;
use tarazy_runner::spec::{self, InputFile, SPEC_SCHEMA};
use tarazy_runner::{Limits, Response, RunReport, RunSpec, Stage, Termination};

use crate::verdict::{Checker, Verdict, from_run};

/// Compiler output kept for the author, note included (the judge-result contract caps `compile_log` at 16 KiB).
pub const COMPILE_LOG_BYTES: usize = 16 * 1024;
/// CPU TLE reruns (brief 6.4); see `docs/security/sandbox.md`, "Near-limit reruns".
pub const MAX_RERUNS: u32 = 2;

#[derive(Debug, Clone)]
pub struct TestCase {
    pub name: String,
    pub input: Vec<u8>,
    pub answer: Vec<u8>,
}

#[derive(Clone)]
pub struct Options<'a> {
    pub socket: &'a Path,
    pub manifests: &'a HashMap<String, Manifest>,
    pub language: &'a str,
    pub source: &'a [u8],
    pub tests: &'a dyn Tests,
    pub limits: Limits,
    pub checker: Checker,
    pub stop_on_first_failure: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct TestResult {
    pub ordinal: u32,
    pub name: String,
    pub verdict: Verdict,
    pub cpu_ms: u64,
    pub wall_ms: u64,
    pub memory_kib: u64,
    pub exit_code: Option<i32>,
    pub signal: Option<i32>,
    pub reruns: u32,
}

#[derive(Debug, Clone, Serialize)]
pub struct Outcome {
    pub verdict: Verdict,
    pub language: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub compile_log: String,
    #[serde(skip_serializing_if = "String::is_empty")]
    pub internal_error: String,
    pub tests: Vec<TestResult>,
}

/// The runner answered, but refused the request: retrying the same request cannot help.
#[derive(Debug, thiserror::Error)]
#[error("runner refused the request: {0}")]
pub struct Refused(pub String);

/// One request to sandbox-runner. An `io::Error` means the runner was unreachable or the connection broke
/// (worth retrying); [`Refused`] means it answered no.
pub fn call(socket: &Path, spec: &RunSpec) -> anyhow::Result<RunReport> {
    match tarazy_runner::request(socket, spec)? {
        Response::Ok { report } => Ok(*report),
        Response::Rejected { reason } => Err(Refused(reason).into()),
    }
}

/// Where test cases come from: memory (the CLI) or a content-addressed cache (the worker), one at a time.
pub trait Tests {
    fn len(&self) -> usize;
    fn is_empty(&self) -> bool {
        self.len() == 0
    }
    fn get(&self, index: usize) -> anyhow::Result<TestCase>;
}

impl Tests for Vec<TestCase> {
    fn len(&self) -> usize {
        <[TestCase]>::len(self)
    }
    fn get(&self, index: usize) -> anyhow::Result<TestCase> {
        Ok(self[index].clone())
    }
}

/// Progress of one judging, for live updates. Never used to decide a verdict.
#[derive(Debug)]
pub enum Event<'a> {
    Compiling,
    Running { result: &'a TestResult, total: usize },
}

fn log_text(r: &RunReport) -> String {
    let mut bytes = spec::decode(&r.stderr_b64).unwrap_or_default();
    bytes.extend(spec::decode(&r.stdout_b64).unwrap_or_default());
    let mut s = String::from_utf8_lossy(&bytes).into_owned();
    if s.len() > COMPILE_LOG_BYTES {
        const NOTE: &str = "\n[compiler output truncated]";
        let mut cut = COMPILE_LOG_BYTES - NOTE.len();
        while !s.is_char_boundary(cut) {
            cut -= 1;
        }
        s.truncate(cut);
        s.push_str(NOTE);
    }
    s
}

fn internal(r: &RunReport) -> String {
    match &r.termination {
        Termination::InternalError { message } => message.clone(),
        _ => String::new(),
    }
}

fn outcome(
    language: &str,
    verdict: Verdict,
    compile_log: String,
    internal_error: String,
    tests: Vec<TestResult>,
) -> Outcome {
    Outcome {
        verdict,
        language: language.into(),
        compile_log,
        internal_error,
        tests,
    }
}

pub fn judge(o: &Options<'_>, on_event: &mut dyn FnMut(Event<'_>)) -> anyhow::Result<Outcome> {
    let manifest = o
        .manifests
        .get(o.language)
        .ok_or_else(|| anyhow::anyhow!("unknown language {:?}", o.language))?;
    let source_file = InputFile {
        name: manifest.source.clone(),
        content_b64: spec::encode(o.source),
        executable: false,
    };

    let mut run_files = Vec::new();
    let mut compile_log = String::new();
    if let Some(stage) = &manifest.compile {
        on_event(Event::Compiling);
        let report = call(
            o.socket,
            &RunSpec {
                schema: SPEC_SCHEMA.into(),
                language: o.language.into(),
                stage: Stage::Compile,
                limits: stage.max,
                files: vec![source_file.clone()],
                stdin_b64: String::new(),
                artifacts: stage.artifacts.clone(),
            },
        )?;
        compile_log = log_text(&report);
        match report.termination {
            Termination::InternalError { .. } => {
                return Ok(outcome(o.language, Verdict::IE, compile_log, internal(&report), vec![]));
            }
            Termination::Exited { code: 0 } if report.artifacts.len() == stage.artifacts.len() => {}
            _ => return Ok(outcome(o.language, Verdict::CE, compile_log, String::new(), vec![])),
        }
        run_files = report
            .artifacts
            .into_iter()
            .map(|a| InputFile {
                name: a.name,
                content_b64: a.content_b64,
                executable: a.executable,
            })
            .collect();
    }
    if manifest.compile.is_none() || manifest.run_needs_source {
        run_files.push(source_file);
    }

    let mut results = Vec::new();
    let mut overall = Verdict::OK;
    let mut internal_error = String::new();
    let total = o.tests.len();
    for i in 0..total {
        let test = o.tests.get(i)?;
        let spec = RunSpec {
            schema: SPEC_SCHEMA.into(),
            language: o.language.into(),
            stage: Stage::Run,
            limits: o.limits,
            files: run_files.clone(),
            stdin_b64: spec::encode(&test.input),
            artifacts: vec![],
        };
        let (report, verdict, reruns) = run_with_reruns(o, &spec, &test)?;
        if verdict == Verdict::IE {
            internal_error = internal(&report);
        }
        results.push(TestResult {
            ordinal: i as u32 + 1,
            name: test.name.clone(),
            verdict,
            cpu_ms: report.cpu_us / 1000,
            wall_ms: report.wall_us / 1000,
            memory_kib: report.memory_kib,
            exit_code: match report.termination {
                Termination::Exited { code } => Some(code),
                _ => None,
            },
            signal: match report.termination {
                Termination::Signaled { signal } => Some(signal),
                _ => None,
            },
            reruns,
        });
        if let Some(last) = results.last() {
            on_event(Event::Running { result: last, total });
        }
        if verdict != Verdict::OK && overall == Verdict::OK {
            overall = verdict;
            if o.stop_on_first_failure {
                break;
            }
        }
    }
    Ok(outcome(o.language, overall, compile_log, internal_error, results))
}

/// Near-limit rule: a CPU time-limit kill is rerun up to `MAX_RERUNS` times; the first run that does
/// not hit the CPU limit decides. Noise can only help a solution, and a solution that is really too
/// slow stays TLE. Wall-time kills (sleeping, waiting) are not rerun: they are not CPU noise.
fn run_with_reruns(o: &Options<'_>, spec: &RunSpec, test: &TestCase) -> anyhow::Result<(RunReport, Verdict, u32)> {
    let mut reruns = 0;
    loop {
        let report = call(o.socket, spec)?;
        let verdict = from_run(&report, o.limits.cpu_ms).unwrap_or_else(|| {
            let out = spec::decode(&report.stdout_b64).unwrap_or_default();
            if o.checker.accepts(&out, &test.answer) {
                Verdict::OK
            } else {
                Verdict::WA
            }
        });
        let cpu_tle = verdict == Verdict::TLE && !matches!(report.termination, Termination::WallLimit);
        if !cpu_tle || reruns == MAX_RERUNS {
            return Ok((report, verdict, reruns));
        }
        reruns += 1;
    }
}

/// Loads `<name>.in` + `<name>.ans` (or `.out`) pairs, ordered by name with numbers compared as numbers.
pub fn load_tests(dir: &Path) -> anyhow::Result<Vec<TestCase>> {
    let mut inputs: Vec<PathBuf> = std::fs::read_dir(dir)?
        .filter_map(Result::ok)
        .map(|e| e.path())
        .filter(|p| p.extension().is_some_and(|e| e == "in"))
        .collect();
    let key = |p: &PathBuf| {
        let stem = p
            .file_stem()
            .map_or_else(String::new, |s| s.to_string_lossy().into_owned());
        let digits: String = stem.chars().take_while(char::is_ascii_digit).collect();
        (digits.parse::<u64>().unwrap_or(u64::MAX), stem)
    };
    inputs.sort_by_key(key);
    let mut tests = Vec::new();
    for input in inputs {
        let answer = ["ans", "out"]
            .iter()
            .map(|e| input.with_extension(e))
            .find(|p| p.exists());
        let Some(answer) = answer else {
            anyhow::bail!("{} has no .ans or .out", input.display())
        };
        tests.push(TestCase {
            name: input
                .file_stem()
                .map_or_else(String::new, |s| s.to_string_lossy().into_owned()),
            input: std::fs::read(&input)?,
            answer: std::fs::read(&answer)?,
        });
    }
    anyhow::ensure!(!tests.is_empty(), "no *.in files in {}", dir.display());
    Ok(tests)
}
