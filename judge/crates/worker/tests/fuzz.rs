//! Fuzz-style properties of the job parser: nothing a producer sends can panic the worker, and whatever it
//! accepts is well-formed (brief §5: fuzz for spec parsers).

use proptest::prelude::*;
use serde_json::Value;
use tarazy_worker::messages::{CheckSpec, Job};

fn fixture(name: &str) -> Value {
    let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR"))
        .join("../../../contracts/v1/fixtures/judge-job/valid")
        .join(name);
    serde_json::from_str(&std::fs::read_to_string(path).expect("fixture")).expect("json")
}

/// Every path to a value inside `v`.
fn paths(v: &Value, prefix: &mut Vec<String>, out: &mut Vec<Vec<String>>) {
    match v {
        Value::Object(m) => {
            for (k, child) in m {
                prefix.push(k.clone());
                out.push(prefix.clone());
                paths(child, prefix, out);
                prefix.pop();
            }
        }
        Value::Array(a) => {
            for (i, child) in a.iter().enumerate() {
                prefix.push(i.to_string());
                out.push(prefix.clone());
                paths(child, prefix, out);
                prefix.pop();
            }
        }
        _ => {}
    }
}

fn set(v: &mut Value, path: &[String], new: Value) {
    let mut cur = v;
    for key in &path[..path.len() - 1] {
        cur = match cur {
            Value::Object(m) => m.get_mut(key).expect("key"),
            Value::Array(a) => &mut a[key.parse::<usize>().expect("index")],
            _ => return,
        };
    }
    match cur {
        Value::Object(m) => {
            m.insert(path[path.len() - 1].clone(), new);
        }
        Value::Array(a) => a[path[path.len() - 1].parse::<usize>().expect("index")] = new,
        _ => {}
    }
}

fn replacement() -> impl Strategy<Value = Value> {
    prop_oneof![
        Just(Value::Null),
        any::<bool>().prop_map(Value::Bool),
        any::<i64>().prop_map(Value::from),
        any::<f64>().prop_map(Value::from),
        "\\PC{0,80}".prop_map(Value::from),
        Just(Value::from("checker-cpp20")),
        Just(Value::from("custom")),
        Just(Value::from("validate")),
        Just(Value::from("../../etc/passwd")),
        Just(serde_json::json!({})),
        Just(serde_json::json!([])),
    ]
}

proptest! {
    #[test]
    fn arbitrary_bytes_never_panic(bytes in proptest::collection::vec(any::<u8>(), 0..1024)) {
        if let Ok(job) = serde_json::from_slice::<Job>(&bytes) {
            let _ = job.validate();
        }
    }

    #[test]
    fn mutated_jobs_never_panic_and_accepted_checkers_are_well_formed(
        which in 0usize..3,
        at in any::<prop::sample::Index>(),
        new in replacement(),
    ) {
        let mut job = fixture(["contest-custom-checker.json", "validate-tests.json", "practice-cpp.json"][which]);
        let mut all = Vec::new();
        paths(&job, &mut Vec::new(), &mut all);
        set(&mut job, &all[at.index(all.len())], new);
        let Ok(parsed) = serde_json::from_value::<Job>(job) else { return Ok(()) };
        if parsed.validate().is_ok() {
            match parsed.check().expect("validated") {
                CheckSpec::Program { language, source_sha256 } => {
                    prop_assert!(language.starts_with("checker-"));
                    prop_assert!(source_sha256.len() == 64 && source_sha256.bytes().all(|b| b.is_ascii_hexdigit()));
                }
                CheckSpec::Builtin(_) | CheckSpec::ExitCode => {}
            }
        }
    }
}
