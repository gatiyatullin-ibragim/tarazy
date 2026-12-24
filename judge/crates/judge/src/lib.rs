//! The judging pipeline on top of sandbox-runner, used by the `judge` CLI (and the worker from phase 4).

#![cfg(target_os = "linux")]

pub mod calibrate;
pub mod pipeline;
pub mod verdict;
