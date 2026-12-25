//! `judge-worker`: configuration from the environment (see `tarazy_worker::Config::from_env`).

use std::process::ExitCode;

fn main() -> ExitCode {
    let result = tarazy_worker::Config::from_env().and_then(|c| tarazy_worker::run(&c));
    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("judge-worker: {e:#}");
            ExitCode::FAILURE
        }
    }
}
