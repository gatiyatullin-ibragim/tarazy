//! judge-worker: Redis Streams → sandbox-runner → Redis Streams. Unprivileged; no database credentials.
//!
//! Delivery (docs/architecture/submission-flow.md):
//! - each slot is a consumer with a stable name, so after a restart it first finishes its own pending jobs;
//! - a running job is kept alive by a heartbeat; a job idle for 30 s (its worker died) is reclaimed by others;
//! - the result is published and the job acknowledged in one MULTI/EXEC;
//! - a job delivered more than `MAX_DELIVERIES` times goes to `jobs.dead` with an IE result.

#![cfg(target_os = "linux")]

pub mod clock;
pub mod messages;
pub mod s3;
pub mod streams;

use std::path::PathBuf;
use std::sync::Arc;
use std::sync::mpsc;
use std::thread;
use std::time::{Duration, Instant, SystemTime};

use messages::{CheckSpec, Kind};
use redis::Connection;
use serde_json::json;
use tarazy_judge::pipeline::{self, Event, Refused, TestCase, Tests};
use tarazy_judge::verdict::Verdict;
use tarazy_runner::Limits;
use tarazy_runner::language::Manifest;

use messages::{Job, JudgeResult, PROGRESS_SCHEMA, Progress, ProgressTest, RESULT_SCHEMA, ResultTest, Stage, Status};
use streams::{Entry, JOB_STREAMS};

pub const MAX_DELIVERIES: u64 = 3;
pub const RECLAIM_IDLE_MS: u64 = 30_000;
pub const HEARTBEAT: Duration = Duration::from_secs(5);
const RECLAIM_EVERY: Duration = Duration::from_secs(5);
/// Weighted round-robin over contest : practice : rejudge = 6 : 3 : 1 (indexes into `JOB_STREAMS`).
const SCHEDULE: [usize; 10] = [0, 1, 0, 2, 0, 1, 0, 1, 0, 0];

#[derive(Debug, Clone)]
pub struct Config {
    pub redis_url: String,
    pub runner_socket: PathBuf,
    pub languages_dir: PathBuf,
    pub cache: s3::Cache,
    pub worker_id: String,
    pub slots: usize,
}

fn env(name: &str) -> anyhow::Result<String> {
    std::env::var(name).map_err(|_| anyhow::anyhow!("environment variable {name} is not set"))
}

fn env_or(name: &str, default: &str) -> String {
    std::env::var(name).unwrap_or_else(|_| default.into())
}

impl Config {
    /// Everything comes from the environment; secrets (Redis password, S3 judge-ro key) never from files in git.
    pub fn from_env() -> anyhow::Result<Self> {
        let host = std::fs::read_to_string("/proc/sys/kernel/hostname")
            .map_or_else(|_| "worker".into(), |h| h.trim().to_owned());
        Ok(Self {
            redis_url: env("TARAZY_REDIS_URL")?,
            runner_socket: env_or("TARAZY_RUNNER_SOCKET", "/run/tarazy/runner.sock").into(),
            languages_dir: env_or("TARAZY_LANGUAGES_DIR", "/etc/tarazy/languages").into(),
            cache: s3::Cache {
                dir: env_or("TARAZY_CACHE_DIR", "/var/cache/tarazy/tests").into(),
                s3: s3::S3 {
                    endpoint: env("TARAZY_S3_ENDPOINT")?,
                    region: env_or("TARAZY_S3_REGION", "garage"),
                    bucket: env("TARAZY_S3_BUCKET")?,
                    key_id: env("TARAZY_S3_KEY_ID")?,
                    secret: env("TARAZY_S3_SECRET")?,
                },
            },
            worker_id: env_or("TARAZY_WORKER_ID", &host),
            slots: env_or("TARAZY_SLOTS", "1")
                .parse()
                .map_err(|_| anyhow::anyhow!("TARAZY_SLOTS must be a number"))?,
        })
    }
}

/// One JSON log line on stderr.
pub fn log(level: &str, msg: &str, fields: &serde_json::Value) {
    let mut line = json!({ "at": clock::rfc3339(SystemTime::now()), "level": level, "msg": msg });
    if let (Some(obj), Some(extra)) = (line.as_object_mut(), fields.as_object()) {
        obj.extend(extra.clone());
    }
    eprintln!("{line}");
}

fn connect(url: &str) -> Connection {
    let mut delay = Duration::from_millis(200);
    loop {
        match redis::Client::open(url).and_then(|c| c.get_connection_with_timeout(Duration::from_secs(5))) {
            Ok(con) => return con,
            Err(e) => {
                log("warn", "redis unavailable", &json!({ "error": e.to_string() }));
                thread::sleep(delay);
                delay = (delay * 2).min(Duration::from_secs(5));
            }
        }
    }
}

/// Runs `slots` consumer threads until one of them fails hard.
pub fn run(config: &Config) -> anyhow::Result<()> {
    let manifests = Arc::new(tarazy_runner::language::load_all(&config.languages_dir)?);
    let mut con = connect(&config.redis_url);
    streams::ensure_groups(&mut con)?;
    drop(con);
    log(
        "info",
        "judge-worker started",
        &json!({ "worker_id": config.worker_id, "slots": config.slots }),
    );
    let handles: Vec<_> = (0..config.slots.max(1))
        .map(|slot| {
            let config = config.clone();
            let manifests = Arc::clone(&manifests);
            thread::Builder::new()
                .name(format!("slot-{slot}"))
                .spawn(move || Slot::new(&config, slot, manifests).run())
        })
        .collect::<Result<_, _>>()?;
    for h in handles {
        h.join().map_err(|_| anyhow::anyhow!("a worker slot panicked"))?;
    }
    Ok(())
}

struct Slot {
    config: Config,
    consumer: String,
    con: Connection,
    manifests: Arc<std::collections::HashMap<String, Manifest>>,
    turn: usize,
    last_reclaim: Instant,
}

impl Slot {
    fn new(config: &Config, slot: usize, manifests: Arc<std::collections::HashMap<String, Manifest>>) -> Self {
        Self {
            consumer: format!("{}/slot-{slot}", config.worker_id),
            con: connect(&config.redis_url),
            config: config.clone(),
            manifests,
            turn: slot % SCHEDULE.len(),
            last_reclaim: Instant::now().checked_sub(RECLAIM_EVERY).unwrap_or_else(Instant::now),
        }
    }

    fn run(mut self) {
        // After a restart: our own pending entries first (they were taken before the crash).
        loop {
            match streams::read(&mut self.con, &self.consumer, &JOB_STREAMS, "0", None) {
                Ok(Some(e)) => self.take(&e, None),
                Ok(None) => break,
                Err(e) => self.redis_error(&e),
            }
        }
        loop {
            match self.next() {
                Ok(Some((entry, known))) => self.take(&entry, known),
                Ok(None) => {}
                Err(e) => self.redis_error(&e),
            }
        }
    }

    fn redis_error(&mut self, e: &redis::RedisError) {
        log(
            "warn",
            "redis error, reconnecting",
            &json!({ "consumer": self.consumer, "error": e.to_string() }),
        );
        thread::sleep(Duration::from_millis(500));
        self.con = connect(&self.config.redis_url);
    }

    /// The next entry: a reclaimed one (dead workers' jobs) or a new one by weighted round-robin.
    /// The second value is the delivery count when it is known to be 1 (a fresh `>` read).
    fn next(&mut self) -> redis::RedisResult<Option<(Entry, Option<u64>)>> {
        if self.last_reclaim.elapsed() >= RECLAIM_EVERY {
            self.last_reclaim = Instant::now();
            for stream in JOB_STREAMS {
                if let Some(e) = streams::autoclaim(&mut self.con, stream, &self.consumer, RECLAIM_IDLE_MS)? {
                    log(
                        "info",
                        "reclaimed a job from an idle consumer",
                        &json!({ "stream": e.stream, "id": e.id }),
                    );
                    return Ok(Some((e, None)));
                }
            }
        }
        let first = SCHEDULE[self.turn];
        self.turn = (self.turn + 1) % SCHEDULE.len();
        let order = std::iter::once(first).chain((0..JOB_STREAMS.len()).filter(|&i| i != first));
        for i in order {
            if let Some(e) = streams::read(&mut self.con, &self.consumer, &[JOB_STREAMS[i]], ">", None)? {
                return Ok(Some((e, Some(1))));
            }
        }
        // Nothing waiting: block on all three (contest first) instead of spinning.
        Ok(streams::read(&mut self.con, &self.consumer, &JOB_STREAMS, ">", Some(2000))?.map(|e| (e, Some(1))))
    }

    fn take(&mut self, entry: &Entry, known_deliveries: Option<u64>) {
        let deliveries = match known_deliveries {
            Some(n) => n,
            None => streams::deliveries(&mut self.con, &entry.stream, &entry.id).unwrap_or(1),
        };
        let Some(payload) = entry.payload.clone() else {
            // Trimmed or deleted from the stream: nothing to judge, nobody to answer.
            log(
                "warn",
                "pending entry without payload, acknowledging",
                &json!({ "stream": entry.stream, "id": entry.id }),
            );
            let _ = streams::ack(&mut self.con, entry);
            return;
        };
        let parsed: Result<Job, String> = serde_json::from_slice(&payload).map_err(|e| e.to_string());
        let (submission_id, attempt_no) = match &parsed {
            Ok(j) => (j.submission_id.clone(), j.attempt_no),
            Err(_) => (String::new(), 0),
        };
        if deliveries > MAX_DELIVERIES {
            let msg = format!(
                "job delivered {deliveries} times without a result; moved to {}",
                streams::DEAD
            );
            log(
                "error",
                "dead letter",
                &json!({ "stream": entry.stream, "id": entry.id, "submission_id": submission_id, "deliveries": deliveries }),
            );
            if attempt_no > 0 {
                let r = JudgeResult::failed(&submission_id, attempt_no, &self.consumer, &msg, now());
                self.publish(entry, &r, Some(deliveries));
            } else {
                self.publish_unanswerable(entry, deliveries);
            }
            return;
        }
        let job = match parsed {
            Ok(job) => job,
            Err(e) => {
                // Not even a job: no submission to report to. Keep it for inspection.
                log(
                    "error",
                    "unparseable job",
                    &json!({ "stream": entry.stream, "id": entry.id, "error": e }),
                );
                self.publish_unanswerable(entry, deliveries);
                return;
            }
        };
        let heartbeat = Heartbeat::start(&self.config.redis_url, entry, &self.consumer);
        let started = Instant::now();
        let result = self.judge(&job, deliveries);
        heartbeat.stop();
        log(
            "info",
            "judged",
            &json!({ "submission_id": job.submission_id, "attempt_no": job.attempt_no, "verdict": result.verdict,
                     "status": result.status, "tests": result.tests.len(), "deliveries": deliveries,
                     "ms": started.elapsed().as_millis() as u64 }),
        );
        self.publish(entry, &result, None);
    }

    fn publish_unanswerable(&mut self, entry: &Entry, deliveries: u64) {
        loop {
            let r = redis::pipe()
                .atomic()
                .cmd("XADD")
                .arg(streams::DEAD)
                .arg("*")
                .arg("stream")
                .arg(&entry.stream)
                .arg("id")
                .arg(&entry.id)
                .arg("deliveries")
                .arg(deliveries)
                .arg("payload")
                .arg(entry.payload.as_deref().unwrap_or_default())
                .ignore()
                .cmd("XACK")
                .arg(&entry.stream)
                .arg(streams::GROUP)
                .arg(&entry.id)
                .ignore()
                .query::<()>(&mut self.con);
            match r {
                Ok(()) => return,
                Err(e) => self.redis_error(&e),
            }
        }
    }

    /// Retries until Redis accepts it: the job stays pending (and heartbeat-free) meanwhile, so if this
    /// worker dies here, another one re-runs the job and the consumer applies the result once.
    fn publish(&mut self, entry: &Entry, result: &JudgeResult, dead_deliveries: Option<u64>) {
        let payload = serde_json::to_vec(result).expect("results serialize");
        loop {
            let r = match dead_deliveries {
                Some(n) => streams::dead_letter(&mut self.con, entry, n, &payload),
                None => streams::publish_and_ack(&mut self.con, &payload, entry),
            };
            match r {
                Ok(()) => return,
                Err(e) => self.redis_error(&e),
            }
        }
    }

    /// The pipeline's checker for a validated job. A checker program's source comes from storage like the tests
    /// (cache, then S3, hash checked); if it cannot be fetched the attempt fails with IE.
    fn checker(&self, job: &Job) -> Result<pipeline::Check, Box<JudgeResult>> {
        let Ok(check) = job.check() else {
            unreachable!("validated before")
        };
        Ok(match check {
            CheckSpec::Builtin(c) => pipeline::Check::Builtin(c),
            CheckSpec::ExitCode => pipeline::Check::ExitCode,
            CheckSpec::Program {
                language,
                source_sha256,
            } => match self.config.cache.get(&source_sha256) {
                Ok(source) => pipeline::Check::Program { language, source },
                Err(e) => {
                    return Err(Box::new(JudgeResult::failed(
                        &job.submission_id,
                        job.attempt_no,
                        &self.consumer,
                        &format!("checker source {source_sha256}: {e:#}"),
                        now(),
                    )));
                }
            },
        })
    }

    fn judge(&mut self, job: &Job, deliveries: u64) -> JudgeResult {
        if let Err(e) = job.validate() {
            return JudgeResult::failed(
                &job.submission_id,
                job.attempt_no,
                &self.consumer,
                &format!("invalid job: {e}"),
                now(),
            );
        }
        let checker = match self.checker(job) {
            Ok(c) => c,
            Err(failed) => return *failed,
        };
        let mut seq = deliveries * 1_000_000;
        let mut emit = |con: &mut Connection, stage: Stage, test: Option<ProgressTest>, total: Option<u32>| {
            let p = Progress {
                schema: PROGRESS_SCHEMA.into(),
                submission_id: job.submission_id.clone(),
                attempt_no: job.attempt_no,
                seq,
                stage,
                test,
                tests_total: total,
                at: now(),
            };
            seq += 1;
            // Lossy by design: a lost progress event only delays the live view.
            if let Err(e) = streams::progress(con, &serde_json::to_vec(&p).expect("progress serializes")) {
                log("warn", "progress not published", &json!({ "error": e.to_string() }));
            }
        };
        emit(&mut self.con, Stage::Accepted, None, None);

        let limits = Limits {
            cpu_ms: job.limits.cpu_ms,
            wall_ms: job.limits.wall_ms,
            memory_kib: job.limits.memory_kib,
            output_kib: job.limits.output_kib,
        };
        let tests = JobTests {
            job,
            cache: &self.config.cache,
            answers: job.kind != Kind::Validate,
        };
        let total = job.tests.len() as u32;
        let mut attempt = 0;
        loop {
            attempt += 1;
            let con = &mut self.con;
            let outcome = pipeline::judge(
                &pipeline::Options {
                    socket: &self.config.runner_socket,
                    manifests: &self.manifests,
                    language: &job.language,
                    source: job.source.as_bytes(),
                    tests: &tests,
                    limits,
                    checker: checker.clone(),
                    stop_on_first_failure: job.stop_on_first_failure && job.kind != Kind::Validate,
                },
                &mut |event| match event {
                    Event::Compiling => emit(con, Stage::Compiling, None, None),
                    Event::Running { result, .. } => emit(
                        con,
                        Stage::Running,
                        Some(ProgressTest {
                            ordinal: result.ordinal,
                            verdict: result.verdict,
                            cpu_ms: result.cpu_ms,
                            wall_ms: result.wall_ms,
                            memory_kib: result.memory_kib,
                        }),
                        Some(total),
                    ),
                },
            );
            match outcome {
                Ok(o) => return self.to_result(job, o),
                Err(e) if e.is::<Refused>() || attempt >= 5 => {
                    return JudgeResult::failed(
                        &job.submission_id,
                        job.attempt_no,
                        &self.consumer,
                        &format!("{e:#}"),
                        now(),
                    );
                }
                Err(e) => {
                    // Runner unreachable or storage hiccup: the job stays ours (heartbeat runs), retry shortly.
                    log(
                        "warn",
                        "judging failed, retrying",
                        &json!({ "submission_id": job.submission_id, "attempt": attempt, "error": format!("{e:#}") }),
                    );
                    thread::sleep(Duration::from_secs(1 << attempt.min(4)));
                }
            }
        }
    }

    fn to_result(&self, job: &Job, o: pipeline::Outcome) -> JudgeResult {
        let status = if o.verdict == Verdict::IE {
            Status::Failed
        } else {
            Status::Judged
        };
        JudgeResult {
            schema: RESULT_SCHEMA.into(),
            submission_id: job.submission_id.clone(),
            attempt_no: job.attempt_no,
            status,
            verdict: o.verdict,
            score: None,
            compile_log: o.compile_log,
            tests: o
                .tests
                .iter()
                .map(|t| ResultTest {
                    ordinal: t.ordinal,
                    verdict: t.verdict,
                    cpu_ms: t.cpu_ms,
                    wall_ms: t.wall_ms,
                    memory_kib: t.memory_kib,
                    exit_code: t.exit_code,
                    signal: t.signal,
                    reruns: t.reruns,
                })
                .collect(),
            internal_error: o.internal_error.chars().take(messages::INTERNAL_ERROR_CHARS).collect(),
            worker_id: self.consumer.clone(),
            finished_at: now(),
        }
    }
}

fn now() -> String {
    clock::rfc3339(SystemTime::now())
}

/// Test cases of a job, fetched from the cache one at a time.
struct JobTests<'a> {
    job: &'a Job,
    cache: &'a s3::Cache,
    /// Validation never reads answers, so they are not downloaded.
    answers: bool,
}

impl Tests for JobTests<'_> {
    fn len(&self) -> usize {
        self.job.tests.len()
    }
    fn get(&self, index: usize) -> anyhow::Result<TestCase> {
        let t = &self.job.tests[index];
        Ok(TestCase {
            name: t.ordinal.to_string(),
            input: self.cache.get(&t.input_sha256)?,
            answer: if self.answers {
                self.cache.get(&t.answer_sha256)?
            } else {
                Vec::new()
            },
        })
    }
}

/// Keeps a running job's pending entry fresh so that other workers do not reclaim it.
struct Heartbeat {
    stop: mpsc::Sender<()>,
    handle: thread::JoinHandle<()>,
}

impl Heartbeat {
    fn start(url: &str, entry: &Entry, consumer: &str) -> Self {
        let (stop, rx) = mpsc::channel::<()>();
        let (url, stream, id, consumer) = (
            url.to_owned(),
            entry.stream.clone(),
            entry.id.clone(),
            consumer.to_owned(),
        );
        let handle = thread::spawn(move || {
            let mut con = connect(&url);
            loop {
                match rx.recv_timeout(HEARTBEAT) {
                    Err(mpsc::RecvTimeoutError::Timeout) => {
                        if let Err(e) = streams::touch(&mut con, &stream, &consumer, &id) {
                            log("warn", "heartbeat failed", &json!({ "id": id, "error": e.to_string() }));
                            con = connect(&url);
                        }
                    }
                    _ => return,
                }
            }
        });
        Self { stop, handle }
    }

    fn stop(self) {
        let _ = self.stop.send(());
        let _ = self.handle.join();
    }
}
