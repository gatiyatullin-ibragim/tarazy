//! `judge calibrate`: runs a fixed CPU-bound reference many times and reports the spread (brief 6.4).

use std::collections::HashMap;
use std::path::Path;

use serde::Serialize;
use tarazy_runner::language::Manifest;
use tarazy_runner::spec::{self, InputFile, SPEC_SCHEMA};
use tarazy_runner::{Limits, RunSpec, Stage, Termination};

use crate::pipeline::call;

/// Integer-only work (xorshift), no memory traffic beyond L1, no allocation: measures CPU time noise.
pub const REFERENCE: &str = r#"#include <cstdio>
#include <cstdint>
int main() {
    unsigned long long n = 0;
    if (std::scanf("%llu", &n) != 1) return 2;
    std::uint64_t x = 88172645463325252ULL, acc = 0;
    for (unsigned long long i = 0; i < n; ++i) {
        x ^= x << 13; x ^= x >> 7; x ^= x << 17;
        acc += x >> 60;
    }
    std::printf("%llu\n", static_cast<unsigned long long>(acc));
    return 0;
}
"#;

#[derive(Debug, Clone, Serialize)]
pub struct Stats {
    pub n: usize,
    pub min: f64,
    pub median: f64,
    pub p95: f64,
    pub max: f64,
    pub mean: f64,
    pub stddev: f64,
    /// Coefficient of variation, stddev / mean.
    pub cv: f64,
}

#[must_use]
pub fn stats(values: &[f64]) -> Stats {
    let mut v = values.to_vec();
    v.sort_by(f64::total_cmp);
    let n = v.len();
    let q = |p: f64| v[((p * (n - 1) as f64).round() as usize).min(n - 1)];
    let mean = v.iter().sum::<f64>() / n as f64;
    let var = if n > 1 {
        v.iter().map(|x| (x - mean).powi(2)).sum::<f64>() / (n - 1) as f64
    } else {
        0.0
    };
    let stddev = var.sqrt();
    Stats {
        n,
        min: v[0],
        median: q(0.5),
        p95: q(0.95),
        max: v[n - 1],
        mean,
        stddev,
        cv: if mean > 0.0 { stddev / mean } else { 0.0 },
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct Machine {
    pub arch: String,
    pub cpu_model: String,
    pub logical_cpus: usize,
    pub kernel: String,
    pub smt: String,
    pub governor: String,
    pub virtualization: String,
}

fn read_trim(p: &str) -> String {
    std::fs::read_to_string(p).map_or_else(|_| "not available".into(), |s| s.trim().to_owned())
}

#[must_use]
pub fn machine() -> Machine {
    let cpuinfo = std::fs::read_to_string("/proc/cpuinfo").unwrap_or_default();
    let field = |k: &str| {
        cpuinfo
            .lines()
            .find(|l| l.starts_with(k))
            .and_then(|l| l.split(':').nth(1))
            .map(|v| v.trim().to_owned())
    };
    let cpu_model = field("model name")
        .or_else(|| {
            field("CPU part").map(|p| {
                format!(
                    "ARM implementer {} part {p}",
                    field("CPU implementer").unwrap_or_default()
                )
            })
        })
        .unwrap_or_else(|| "not available".into());
    let flags = field("flags").unwrap_or_default();
    let dt_hypervisor = std::fs::read("/proc/device-tree/hypervisor/compatible").ok().map(|b| {
        String::from_utf8_lossy(&b)
            .split('\0')
            .filter(|s| !s.is_empty())
            .collect::<Vec<_>>()
            .join(", ")
    });
    let dmi = read_trim("/sys/class/dmi/id/product_name");
    let virtualization = if let Some(dt) = dt_hypervisor {
        format!("device tree hypervisor node: {dt}")
    } else if flags.split_whitespace().any(|f| f == "hypervisor") {
        format!("hypervisor CPU flag set; DMI product: {dmi}")
    } else if Path::new("/sys/hypervisor/type").exists() {
        read_trim("/sys/hypervisor/type")
    } else {
        "not detected (not proof of bare metal)".into()
    };
    Machine {
        arch: std::env::consts::ARCH.into(),
        cpu_model,
        logical_cpus: std::thread::available_parallelism().map_or(0, std::num::NonZero::get),
        kernel: read_trim("/proc/sys/kernel/osrelease"),
        smt: read_trim("/sys/devices/system/cpu/smt/active"),
        governor: read_trim("/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor"),
        virtualization,
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct Calibration {
    pub machine: Machine,
    pub iterations: u64,
    pub cpu_ms: Stats,
    pub wall_ms: Stats,
    pub samples: Vec<(f64, f64)>,
}

/// Compiles the reference, sizes it to about `target_ms` of CPU, then runs it `runs` times one after another.
pub fn calibrate(
    socket: &Path,
    manifests: &HashMap<String, Manifest>,
    runs: usize,
    target_ms: u64,
) -> anyhow::Result<Calibration> {
    let lang = "cpp20-gcc";
    let manifest = manifests
        .get(lang)
        .ok_or_else(|| anyhow::anyhow!("calibration needs the {lang} manifest"))?;
    let compile = manifest
        .compile
        .as_ref()
        .ok_or_else(|| anyhow::anyhow!("{lang} has no compile stage"))?;
    let built = call(
        socket,
        &RunSpec {
            schema: SPEC_SCHEMA.into(),
            language: lang.into(),
            stage: Stage::Compile,
            limits: compile.max,
            files: vec![InputFile {
                name: manifest.source.clone(),
                content_b64: spec::encode(REFERENCE.as_bytes()),
                executable: false,
            }],
            stdin_b64: String::new(),
            artifacts: compile.artifacts.clone(),
        },
    )?;
    anyhow::ensure!(
        built.termination == Termination::Exited { code: 0 } && !built.artifacts.is_empty(),
        "reference did not compile: {:?}",
        built.termination
    );
    let files: Vec<InputFile> = built
        .artifacts
        .into_iter()
        .map(|a| InputFile {
            name: a.name,
            content_b64: a.content_b64,
            executable: a.executable,
        })
        .collect();
    let limits = Limits {
        cpu_ms: 10_000,
        wall_ms: 20_000,
        ..manifest.run.max
    };
    let run = |n: u64| -> anyhow::Result<(f64, f64)> {
        let r = call(
            socket,
            &RunSpec {
                schema: SPEC_SCHEMA.into(),
                language: lang.into(),
                stage: Stage::Run,
                limits,
                files: files.clone(),
                stdin_b64: spec::encode(n.to_string().as_bytes()),
                artifacts: vec![],
            },
        )?;
        anyhow::ensure!(
            r.termination == Termination::Exited { code: 0 },
            "reference run ended with {:?}",
            r.termination
        );
        Ok((r.cpu_us as f64 / 1000.0, r.wall_us as f64 / 1000.0))
    };
    let probe_n = 20_000_000u64;
    let (probe_ms, _) = run(probe_n)?;
    let iterations = ((probe_n as f64) * (target_ms as f64) / probe_ms.max(1.0)) as u64;
    let mut samples = Vec::with_capacity(runs);
    for _ in 0..runs {
        samples.push(run(iterations)?);
    }
    let cpu: Vec<f64> = samples.iter().map(|s| s.0).collect();
    let wall: Vec<f64> = samples.iter().map(|s| s.1).collect();
    Ok(Calibration {
        machine: machine(),
        iterations,
        cpu_ms: stats(&cpu),
        wall_ms: stats(&wall),
        samples,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn stats_of_a_known_sample() {
        let s = stats(&[1.0, 2.0, 3.0, 4.0, 5.0]);
        assert_eq!((s.min, s.median, s.max, s.mean), (1.0, 3.0, 5.0, 3.0));
        assert!((s.stddev - 1.581_138_8).abs() < 1e-6);
        assert_eq!(s.p95, 5.0);
    }
}
