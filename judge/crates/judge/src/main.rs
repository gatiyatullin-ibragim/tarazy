//! `judge`: compile and test a solution through sandbox-runner; measure timing noise.

use std::path::PathBuf;
use std::process::ExitCode;

use clap::{Parser, Subcommand};

#[derive(Parser)]
#[command(
    name = "judge",
    version,
    about = "Judge a solution in the Tarazy sandbox from the command line"
)]
struct Cli {
    /// sandbox-runner socket
    #[arg(long, global = true, default_value = "/run/tarazy/runner.sock")]
    socket: PathBuf,
    /// Directory with language manifests
    #[arg(long, global = true, default_value = "/etc/tarazy/languages")]
    languages: PathBuf,
    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// Compile the source once and run it on every test of a directory (NAME.in + NAME.ans)
    Run {
        #[arg(long)]
        lang: String,
        #[arg(long)]
        source: PathBuf,
        #[arg(long)]
        tests: PathBuf,
        #[arg(long, default_value_t = 1000)]
        cpu_ms: u32,
        /// Default: three times the CPU limit
        #[arg(long)]
        wall_ms: Option<u32>,
        #[arg(long, default_value_t = 256)]
        memory_mib: u64,
        #[arg(long, default_value_t = 65_536)]
        output_kib: u32,
        /// exact | tokens | float:<eps>
        #[arg(long, default_value = "tokens")]
        checker: tarazy_judge::verdict::Checker,
        /// A checker program (C++ source, manifest `checker-cpp20`) instead of a built-in checker
        #[arg(long, conflicts_with = "validate")]
        checker_program: Option<PathBuf>,
        /// Validate the tests instead: a test passes when the program exits 0 (answers are ignored)
        #[arg(long)]
        validate: bool,
        /// Run every test instead of stopping at the first failure
        #[arg(long)]
        all: bool,
        /// Print JSON instead of a table
        #[arg(long)]
        json: bool,
    },
    /// Run a CPU-bound reference many times and report the spread of CPU and wall time
    Calibrate {
        #[arg(long, default_value_t = 30)]
        runs: usize,
        /// CPU time of one reference run, approximately
        #[arg(long, default_value_t = 500)]
        target_ms: u64,
        /// Write the raw samples (`run,cpu_ms,wall_ms`) to this CSV file
        #[arg(long)]
        csv: Option<PathBuf>,
        #[arg(long)]
        json: bool,
    },
    /// List installed languages
    Languages,
}

fn main() -> ExitCode {
    match run(Cli::parse()) {
        Ok(code) => code,
        Err(e) => {
            eprintln!("judge: {e:#}");
            ExitCode::from(2)
        }
    }
}

#[allow(clippy::too_many_lines, reason = "one match over the subcommands")]
fn run(cli: Cli) -> anyhow::Result<ExitCode> {
    use std::fmt::Write as _;
    use tarazy_judge::{calibrate, pipeline, verdict::Verdict};
    let manifests = tarazy_runner::language::load_all(&cli.languages)?;
    match cli.command {
        Command::Languages => {
            let mut ids: Vec<_> = manifests.values().collect();
            ids.sort_by(|a, b| a.id.cmp(&b.id));
            for m in ids {
                println!("{:<12} {}", m.id, m.name);
            }
            Ok(ExitCode::SUCCESS)
        }
        Command::Run {
            lang,
            source,
            tests,
            cpu_ms,
            wall_ms,
            memory_mib,
            output_kib,
            checker,
            checker_program,
            validate,
            all,
            json,
        } => {
            let checker = match (checker_program, validate) {
                (Some(path), _) => pipeline::Check::Program {
                    language: "checker-cpp20".into(),
                    source: std::fs::read(path)?,
                },
                (None, true) => pipeline::Check::ExitCode,
                (None, false) => pipeline::Check::Builtin(checker),
            };
            let source = std::fs::read(&source)?;
            let tests = pipeline::load_tests(&tests)?;
            let limits = tarazy_runner::Limits {
                cpu_ms,
                wall_ms: wall_ms.unwrap_or(cpu_ms.saturating_mul(3)),
                memory_kib: memory_mib * 1024,
                output_kib,
            };
            let outcome = pipeline::judge(
                &pipeline::Options {
                    socket: &cli.socket,
                    manifests: &manifests,
                    language: &lang,
                    source: &source,
                    tests: &tests,
                    limits,
                    checker,
                    stop_on_first_failure: !all && !validate,
                },
                &mut |_| {},
            )?;
            if json {
                println!("{}", serde_json::to_string_pretty(&outcome)?);
            } else {
                if !outcome.compile_log.is_empty() {
                    eprintln!("{}", outcome.compile_log);
                }
                println!(
                    "{:>4}  {:<16} {:<4} {:>8} {:>8} {:>10} {:>6}",
                    "#", "test", "", "cpu ms", "wall ms", "mem KiB", "reruns"
                );
                for t in &outcome.tests {
                    println!(
                        "{:>4}  {:<16} {:<4} {:>8} {:>8} {:>10} {:>6}",
                        t.ordinal,
                        t.name,
                        format!("{:?}", t.verdict),
                        t.cpu_ms,
                        t.wall_ms,
                        t.memory_kib,
                        t.reruns
                    );
                }
                println!("verdict: {:?}", outcome.verdict);
                if !outcome.internal_error.is_empty() {
                    println!("internal error: {}", outcome.internal_error);
                }
            }
            Ok(if outcome.verdict == Verdict::OK {
                ExitCode::SUCCESS
            } else {
                ExitCode::from(1)
            })
        }
        Command::Calibrate {
            runs,
            target_ms,
            csv,
            json,
        } => {
            anyhow::ensure!(runs >= 2, "need at least 2 runs");
            let c = calibrate::calibrate(&cli.socket, &manifests, runs, target_ms)?;
            if let Some(path) = csv {
                let mut out = String::from("run,cpu_ms,wall_ms\n");
                for (i, (cpu, wall)) in c.samples.iter().enumerate() {
                    let _ = writeln!(out, "{},{cpu:.3},{wall:.3}", i + 1);
                }
                std::fs::write(path, out)?;
            }
            if json {
                println!("{}", serde_json::to_string_pretty(&c)?);
            } else {
                let m = &c.machine;
                println!(
                    "machine: {} {}, {} logical CPUs, kernel {}",
                    m.arch, m.cpu_model, m.logical_cpus, m.kernel
                );
                println!(
                    "SMT: {}, governor: {}, virtualization: {}",
                    m.smt, m.governor, m.virtualization
                );
                println!(
                    "reference: {} iterations, {} runs, one after another",
                    c.iterations, c.cpu_ms.n
                );
                for (name, s) in [("cpu ms", &c.cpu_ms), ("wall ms", &c.wall_ms)] {
                    println!(
                        "{name:>8}: min {:.1}  median {:.1}  p95 {:.1}  max {:.1}  stddev {:.2}  cv {:.2}%",
                        s.min,
                        s.median,
                        s.p95,
                        s.max,
                        s.stddev,
                        s.cv * 100.0
                    );
                }
            }
            Ok(ExitCode::SUCCESS)
        }
    }
}
