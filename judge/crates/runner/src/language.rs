//! Language manifests: which command runs in which stage, under which seccomp profile and ceilings.
//! Clients name a language and a stage; they never send a command line.

use std::collections::HashMap;
use std::path::Path;

use serde::Deserialize;

use crate::seccomp::Profile;
use crate::spec::{Limits, Stage, valid_language, valid_name};

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct StageConfig {
    pub argv: Vec<String>,
    pub profile: Profile,
    /// Ceilings: a `RunSpec` asking for more is refused.
    pub max: Limits,
    /// `pids.max` of the run's cgroup (threads count too).
    pub pids: u32,
    /// Files the compile stage may return.
    #[serde(default)]
    pub artifacts: Vec<String>,
    /// Extra environment variables (`KEY=value`), on top of PATH, HOME, LANG, TMPDIR.
    #[serde(default)]
    pub env: Vec<String>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Manifest {
    pub id: String,
    pub name: String,
    /// File name of the submitted source inside `/work`.
    pub source: String,
    pub compile: Option<StageConfig>,
    pub run: StageConfig,
    /// The run stage needs the source file too (interpreted languages).
    #[serde(default)]
    pub run_needs_source: bool,
}

impl Manifest {
    #[must_use]
    pub fn stage(&self, stage: Stage) -> Option<&StageConfig> {
        match stage {
            Stage::Compile => self.compile.as_ref(),
            Stage::Run => Some(&self.run),
        }
    }

    fn check(&self) -> anyhow::Result<()> {
        anyhow::ensure!(valid_language(&self.id), "invalid id {:?}", self.id);
        anyhow::ensure!(valid_name(&self.source), "invalid source name {:?}", self.source);
        for stage in [self.compile.as_ref(), Some(&self.run)].into_iter().flatten() {
            anyhow::ensure!(
                stage
                    .argv
                    .first()
                    .is_some_and(|a| a.starts_with('/') || a.starts_with("./")),
                "argv[0] must be an absolute path or ./name in {}",
                self.id
            );
            anyhow::ensure!(
                stage.artifacts.iter().all(|a| valid_name(a)),
                "invalid artifact name in {}",
                self.id
            );
            anyhow::ensure!(
                stage.env.iter().all(|e| e.contains('=')),
                "env entries must be KEY=value in {}",
                self.id
            );
            anyhow::ensure!(stage.pids >= 1, "pids must be at least 1 in {}", self.id);
        }
        Ok(())
    }
}

/// Loads every `*.toml` in `dir`; file name must equal `<id>.toml`.
pub fn load_all(dir: &Path) -> anyhow::Result<HashMap<String, Manifest>> {
    let mut out = HashMap::new();
    for entry in std::fs::read_dir(dir)? {
        let path = entry?.path();
        if path.extension().and_then(|e| e.to_str()) != Some("toml") {
            continue;
        }
        let manifest: Manifest =
            toml::from_str(&std::fs::read_to_string(&path)?).map_err(|e| anyhow::anyhow!("{}: {e}", path.display()))?;
        manifest.check()?;
        let stem = path.file_stem().and_then(|s| s.to_str()).unwrap_or_default();
        anyhow::ensure!(stem == manifest.id, "{} declares id {:?}", path.display(), manifest.id);
        out.insert(manifest.id.clone(), manifest);
    }
    anyhow::ensure!(!out.is_empty(), "no language manifests in {}", dir.display());
    Ok(out)
}

/// Checks a request's limits against the stage ceilings.
pub fn within(limits: &Limits, max: &Limits) -> bool {
    limits.cpu_ms <= max.cpu_ms
        && limits.wall_ms <= max.wall_ms
        && limits.memory_kib <= max.memory_kib
        && limits.output_kib <= max.output_kib
}

#[cfg(test)]
mod fuzz {
    use super::*;
    use proptest::prelude::*;

    fn real_manifests() -> Vec<String> {
        let dir = Path::new(env!("CARGO_MANIFEST_DIR")).join("../../languages");
        let mut out: Vec<String> = std::fs::read_dir(dir)
            .expect("languages dir")
            .map(|e| std::fs::read_to_string(e.expect("entry").path()).expect("manifest"))
            .collect();
        out.sort();
        out
    }

    #[test]
    fn the_shipped_manifests_load_including_the_checker() {
        let all = load_all(&Path::new(env!("CARGO_MANIFEST_DIR")).join("../../languages")).expect("load");
        let checker = &all["checker-cpp20"];
        assert_eq!(checker.run.argv, ["./main", "input.txt", "output.txt", "answer.txt"]);
        assert!(checker.compile.is_some());
    }

    proptest! {
        // Arbitrary text never panics the manifest parser or its checks.
        #[test]
        fn arbitrary_text_never_panics(text in "\\PC{0,400}") {
            if let Ok(m) = toml::from_str::<Manifest>(&text) {
                let _ = m.check();
            }
        }

        // One-character mutations of the real manifests: anything still accepted satisfies the checks' invariants.
        #[test]
        fn mutated_manifests_never_panic(which in 0usize..16, at in any::<prop::sample::Index>(), byte in 0x20u8..0x7f) {
            let all = real_manifests();
            let mut text = all[which % all.len()].clone().into_bytes();
            let i = at.index(text.len());
            text[i] = byte;
            let Ok(text) = String::from_utf8(text) else { return Ok(()) };
            if let Ok(m) = toml::from_str::<Manifest>(&text)
                && m.check().is_ok()
            {
                prop_assert!(m.run.pids >= 1);
                prop_assert!(m.run.argv.first().is_some_and(|a| a.starts_with('/') || a.starts_with("./")));
            }
        }
    }
}
