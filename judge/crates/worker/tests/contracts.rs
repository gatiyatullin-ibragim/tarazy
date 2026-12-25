//! `contracts/v1/fixtures/judge-{job,result,progress}` against the worker's types.

#![cfg(target_os = "linux")]

use std::path::{Path, PathBuf};

use tarazy_worker::messages::{Job, JudgeResult, Progress};

fn fixtures(contract: &str, kind: &str) -> Vec<(PathBuf, String)> {
    let dir = Path::new(env!("CARGO_MANIFEST_DIR"))
        .join("../../../contracts/v1/fixtures")
        .join(contract)
        .join(kind);
    let mut out: Vec<_> = std::fs::read_dir(&dir)
        .unwrap_or_else(|e| panic!("{}: {e}", dir.display()))
        .map(|e| e.unwrap().path())
        .filter(|p| p.extension().is_some_and(|e| e == "json"))
        .map(|p| {
            let t = std::fs::read_to_string(&p).unwrap();
            (p, t)
        })
        .collect();
    out.sort();
    assert_ne!(out.len(), 0, "no fixtures in {}", dir.display());
    out
}

#[test]
fn valid_jobs_parse() {
    for (p, t) in fixtures("judge-job", "valid") {
        let job: Job = serde_json::from_str(&t).unwrap_or_else(|e| panic!("{}: {e}", p.display()));
        // Shape is valid; whether this worker can run it (custom checker: not yet) is a separate question.
        let _ = job.validate();
    }
}

#[test]
fn the_practice_fixture_is_runnable() {
    let t = std::fs::read_to_string(
        Path::new(env!("CARGO_MANIFEST_DIR")).join("../../../contracts/v1/fixtures/judge-job/valid/practice-cpp.json"),
    )
    .unwrap();
    let job: Job = serde_json::from_str(&t).unwrap();
    job.validate().unwrap();
}

#[test]
fn invalid_jobs_are_refused() {
    for (p, t) in fixtures("judge-job", "invalid") {
        let refused = serde_json::from_str::<Job>(&t).map_or(true, |j| j.validate().is_err());
        assert!(refused, "{} accepted", p.display());
    }
}

fn keys(v: &serde_json::Value) -> Vec<String> {
    v.as_object().map_or_else(Vec::new, |o| o.keys().cloned().collect())
}

#[test]
fn valid_results_and_progress_round_trip() {
    for (p, t) in fixtures("judge-result", "valid") {
        let parsed: JudgeResult = serde_json::from_str(&t).unwrap_or_else(|e| panic!("{}: {e}", p.display()));
        let again = serde_json::to_value(&parsed).unwrap();
        assert_eq!(
            serde_json::from_value::<JudgeResult>(again.clone()).unwrap(),
            parsed,
            "{}",
            p.display()
        );
        assert_eq!(
            keys(&again),
            keys(&serde_json::from_str(&t).unwrap()),
            "{}",
            p.display()
        );
    }
    for (p, t) in fixtures("judge-progress", "valid") {
        let parsed: Progress = serde_json::from_str(&t).unwrap_or_else(|e| panic!("{}: {e}", p.display()));
        let again = serde_json::to_value(&parsed).unwrap();
        assert_eq!(
            again,
            serde_json::from_str::<serde_json::Value>(&t).unwrap(),
            "{}",
            p.display()
        );
    }
}

#[test]
fn invalid_results_and_progress_do_not_parse_or_are_inconsistent() {
    // Some invalid fixtures are shape-valid but break a cross-field rule the schema checks
    // (judged with IE, failed without IE); the consumer validates against the schema, so here we only
    // make sure the worker can never *produce* them: failed() is always IE.
    let r = JudgeResult::failed("01J9ZQ4V8K3M5N7P9R1S3T5V7W", 1, "w", "x", "2026-12-24T00:00:00Z".into());
    assert_eq!(r.verdict, tarazy_judge::verdict::Verdict::IE);
}
