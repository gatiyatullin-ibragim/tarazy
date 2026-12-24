//! The shared fixtures in `contracts/v1/fixtures/run-{spec,report}` against the Rust types:
//! the JSON Schema (checked by the contracts CI job) and the code must agree on every fixture.

#![cfg(target_os = "linux")]

use std::path::{Path, PathBuf};

use tarazy_runner::{Response, RunSpec};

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
            let text = std::fs::read_to_string(&p).unwrap();
            (p, text)
        })
        .collect();
    out.sort();
    assert!(!out.is_empty(), "no fixtures in {}", dir.display());
    out
}

#[test]
fn valid_run_specs_parse_and_validate() {
    for (path, text) in fixtures("run-spec", "valid") {
        let spec: RunSpec = serde_json::from_str(&text).unwrap_or_else(|e| panic!("{}: {e}", path.display()));
        spec.validate().unwrap_or_else(|e| panic!("{}: {e}", path.display()));
    }
}

#[test]
fn invalid_run_specs_are_refused() {
    for (path, text) in fixtures("run-spec", "invalid") {
        let refused = serde_json::from_str::<RunSpec>(&text).map_or(true, |spec| spec.validate().is_err());
        assert!(refused, "{} was accepted", path.display());
    }
}

#[test]
fn valid_run_reports_parse_and_round_trip() {
    for (path, text) in fixtures("run-report", "valid") {
        let response: Response = serde_json::from_str(&text).unwrap_or_else(|e| panic!("{}: {e}", path.display()));
        let original: serde_json::Value = serde_json::from_str(&text).unwrap();
        assert_eq!(serde_json::to_value(&response).unwrap(), original, "{}", path.display());
    }
}

#[test]
fn invalid_run_reports_do_not_parse() {
    for (path, text) in fixtures("run-report", "invalid") {
        assert!(
            serde_json::from_str::<Response>(&text).is_err(),
            "{} parsed",
            path.display()
        );
    }
}
