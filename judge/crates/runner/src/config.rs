//! Runner configuration (root-owned TOML file; never comes from a client).

use std::path::{Path, PathBuf};

use serde::Deserialize;

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Config {
    /// Unix socket the worker connects to.
    pub socket: PathBuf,
    /// Permission bits of the socket file.
    #[serde(default = "default_socket_mode")]
    pub socket_mode: u32,
    /// Group of the socket file, so that the worker (a member) can connect while `socket_mode` stays 0660.
    #[serde(default)]
    pub socket_gid: Option<u32>,
    /// Client uids accepted by `SO_PEERCRED`. The judge worker's uid, never "everyone".
    pub allowed_uids: Vec<u32>,
    /// Read-only root file system of the sandbox (compilers and interpreters).
    pub rootfs: PathBuf,
    /// Per-run tmpfs mounts live here.
    pub runs_dir: PathBuf,
    /// Root-owned language manifests (`*.toml`).
    pub languages_dir: PathBuf,
    /// One run per listed CPU at a time (brief 6.4: one run owns one dedicated core).
    pub cpus: Vec<u32>,
    /// Outside uids/gids `uid_base + 2*slot` (sandbox init) and `+1` (the program) are used per slot.
    pub uid_base: u32,
    /// Size of the writable `/work` tmpfs.
    #[serde(default = "default_disk_kib")]
    pub disk_kib: u64,
    /// Inode limit of `/work`.
    #[serde(default = "default_inodes")]
    pub inodes: u64,
    /// Size of the `/tmp` tmpfs inside the sandbox.
    #[serde(default = "default_tmp_kib")]
    pub tmp_kib: u64,
    /// Connections waiting for a slot beyond this number are refused.
    #[serde(default = "default_max_pending")]
    pub max_pending: usize,
}

fn default_socket_mode() -> u32 {
    0o660
}
fn default_disk_kib() -> u64 {
    64 * 1024
}
fn default_inodes() -> u64 {
    4096
}
fn default_tmp_kib() -> u64 {
    16 * 1024
}
fn default_max_pending() -> usize {
    64
}

impl Config {
    pub fn load(path: &Path) -> anyhow::Result<Self> {
        let text = std::fs::read_to_string(path)?;
        let config: Self = toml::from_str(&text)?;
        anyhow::ensure!(!config.cpus.is_empty(), "cpus must list at least one CPU");
        anyhow::ensure!(
            config.uid_base >= 100_000,
            "uid_base must be far from real accounts (>= 100000)"
        );
        anyhow::ensure!(!config.allowed_uids.is_empty(), "allowed_uids must not be empty");
        Ok(config)
    }

    #[must_use]
    pub fn slot_ids(&self, slot: usize) -> (u32, u32) {
        let init = self.uid_base + 2 * slot as u32;
        (init, init + 1)
    }
}
