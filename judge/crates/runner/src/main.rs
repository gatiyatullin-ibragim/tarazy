//! `sandbox-runner --config /etc/tarazy/runner.toml`

use std::path::PathBuf;
use std::process::ExitCode;

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    let config = match args.as_slice() {
        [flag, path] if flag == "--config" => PathBuf::from(path),
        _ => {
            eprintln!("usage: sandbox-runner --config <runner.toml>");
            return ExitCode::from(2);
        }
    };
    let result = tarazy_runner::config::Config::load(&config).and_then(|c| tarazy_runner::server::serve(&c));
    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("sandbox-runner: {e:#}");
            ExitCode::FAILURE
        }
    }
}
