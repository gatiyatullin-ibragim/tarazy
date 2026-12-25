//! Read-only access to test files in S3-compatible storage (Garage, ADR-0010) and a local cache.
//!
//! Objects are content-addressed: `tests/<sha256>`. Every download is hashed before it is used or cached,
//! so a wrong or tampered object is an error, never a wrong verdict. Only GET is implemented: the worker's
//! key (`judge-ro`) cannot write anyway.

use std::fs;
use std::io::Read as _;
use std::path::{Path, PathBuf};
use std::time::SystemTime;

use hmac::{Hmac, KeyInit, Mac};
use sha2::{Digest, Sha256};

use crate::clock;

/// Tests larger than this are refused; the runner also caps one request at 64 MiB.
pub const MAX_OBJECT_BYTES: u64 = 64 * 1024 * 1024;

#[derive(Debug, Clone)]
pub struct S3 {
    /// `http://garage:3900`, without a trailing slash.
    pub endpoint: String,
    pub region: String,
    pub bucket: String,
    pub key_id: String,
    pub secret: String,
}

fn sha256_hex(data: &[u8]) -> String {
    hex::encode(Sha256::digest(data))
}

fn hmac(key: &[u8], data: &[u8]) -> Vec<u8> {
    let mut mac = <Hmac<Sha256> as KeyInit>::new_from_slice(key).expect("HMAC accepts any key length");
    mac.update(data);
    mac.finalize().into_bytes().to_vec()
}

/// AWS Signature Version 4 for an unsigned-payload GET (path-style URL).
/// Returns the headers to send: `x-amz-date`, `x-amz-content-sha256`, `authorization`.
#[must_use]
pub fn sign_get(s3: &S3, host: &str, path: &str, now: SystemTime) -> Vec<(&'static str, String)> {
    let amz_date = clock::amz(now);
    let date = &amz_date[..8];
    let payload = "UNSIGNED-PAYLOAD";
    let canonical = format!(
        "GET\n{path}\n\nhost:{host}\nx-amz-content-sha256:{payload}\nx-amz-date:{amz_date}\n\nhost;x-amz-content-sha256;x-amz-date\n{payload}"
    );
    let scope = format!("{date}/{}/s3/aws4_request", s3.region);
    let to_sign = format!(
        "AWS4-HMAC-SHA256\n{amz_date}\n{scope}\n{}",
        sha256_hex(canonical.as_bytes())
    );
    let k_date = hmac(format!("AWS4{}", s3.secret).as_bytes(), date.as_bytes());
    let k_region = hmac(&k_date, s3.region.as_bytes());
    let k_service = hmac(&k_region, b"s3");
    let k_signing = hmac(&k_service, b"aws4_request");
    let signature = hex::encode(hmac(&k_signing, to_sign.as_bytes()));
    vec![
        ("x-amz-date", amz_date.clone()),
        ("x-amz-content-sha256", payload.into()),
        (
            "authorization",
            format!(
                "AWS4-HMAC-SHA256 Credential={}/{scope}, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature={signature}",
                s3.key_id
            ),
        ),
    ]
}

impl S3 {
    fn host(&self) -> &str {
        self.endpoint
            .split_once("://")
            .map_or(self.endpoint.as_str(), |(_, h)| h)
            .trim_end_matches('/')
    }

    /// Downloads `tests/<sha256>` and checks its hash.
    pub fn get_test(&self, sha256: &str) -> anyhow::Result<Vec<u8>> {
        anyhow::ensure!(crate::messages::valid_sha256(sha256), "not a sha256: {sha256:?}");
        let path = format!("/{}/tests/{sha256}", self.bucket);
        let url = format!("{}{path}", self.endpoint.trim_end_matches('/'));
        let mut req = ureq::get(&url);
        for (k, v) in sign_get(self, self.host(), &path, SystemTime::now()) {
            req = req.header(k, v);
        }
        let mut response = req.call().map_err(|e| anyhow::anyhow!("GET {path}: {e}"))?;
        let mut body = Vec::new();
        response
            .body_mut()
            .as_reader()
            .take(MAX_OBJECT_BYTES + 1)
            .read_to_end(&mut body)?;
        anyhow::ensure!(
            body.len() as u64 <= MAX_OBJECT_BYTES,
            "{path} is larger than {MAX_OBJECT_BYTES} bytes"
        );
        let got = sha256_hex(&body);
        anyhow::ensure!(got == sha256, "{path}: content hash is {got}");
        Ok(body)
    }
}

/// Content-addressed cache of test files on the worker's disk.
#[derive(Debug, Clone)]
pub struct Cache {
    pub dir: PathBuf,
    pub s3: S3,
}

impl Cache {
    /// From the cache if present (hash re-checked), otherwise from storage.
    pub fn get(&self, sha256: &str) -> anyhow::Result<Vec<u8>> {
        anyhow::ensure!(crate::messages::valid_sha256(sha256), "not a sha256: {sha256:?}");
        let path = self.dir.join(sha256);
        if let Ok(bytes) = fs::read(&path) {
            if sha256_hex(&bytes) == sha256 {
                return Ok(bytes);
            }
            // A corrupt cache entry (disk error, partial write by an old version): drop it and fetch again.
            let _ = fs::remove_file(&path);
        }
        let bytes = self.s3.get_test(sha256)?;
        store(&self.dir, sha256, &bytes)?;
        Ok(bytes)
    }
}

/// Write to a temporary name, then rename: a crash never leaves a partial file under the final name.
fn store(dir: &Path, sha256: &str, bytes: &[u8]) -> std::io::Result<()> {
    fs::create_dir_all(dir)?;
    let tmp = dir.join(format!(".{sha256}.{}", std::process::id()));
    fs::write(&tmp, bytes)?;
    fs::rename(&tmp, dir.join(sha256))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::{Duration, UNIX_EPOCH};

    /// The expected signature was computed independently with Python's `hmac`/`hashlib` following the
    /// `SigV4` steps (canonical request, string to sign, derived key) and is recorded in the test file.
    #[test]
    fn signature_matches_an_independent_implementation() {
        let s3 = S3 {
            endpoint: "http://garage:3900".into(),
            region: "garage".into(),
            bucket: "tarazy-tests".into(),
            key_id: "GK0123456789abcdef01234567".into(),
            secret: "0".repeat(64),
        };
        let t = UNIX_EPOCH + Duration::from_secs(1_798_103_703);
        let headers = sign_get(&s3, "garage:3900", "/tarazy-tests/tests/abc", t);
        assert_eq!(headers[0], ("x-amz-date", "20261224T091503Z".to_string()));
        let auth = &headers[2].1;
        assert!(
            auth.starts_with(
                "AWS4-HMAC-SHA256 Credential=GK0123456789abcdef01234567/20261224/garage/s3/aws4_request, "
            )
        );
        let expected = include_str!("../../../../contracts/v1/vectors/sigv4-get.txt").trim();
        assert!(auth.ends_with(&format!("Signature={expected}")), "{auth}");
    }

    #[test]
    fn cache_rejects_corrupt_entries_and_keeps_good_ones() {
        let dir = std::env::temp_dir().join(format!("tarazy-cache-test-{}", std::process::id()));
        let data = b"1 2\n";
        let sha = sha256_hex(data);
        store(&dir, &sha, data).unwrap();
        let cache = Cache {
            dir: dir.clone(),
            s3: S3 {
                endpoint: "http://127.0.0.1:9".into(),
                region: "r".into(),
                bucket: "b".into(),
                key_id: "k".into(),
                secret: "s".into(),
            },
        };
        assert_eq!(cache.get(&sha).unwrap(), data);
        fs::write(dir.join(&sha), b"tampered").unwrap();
        // Corrupt entry is dropped and storage is unreachable here, so this must fail, not return "tampered".
        assert!(cache.get(&sha).is_err());
        assert!(!dir.join(&sha).exists());
        let _ = fs::remove_dir_all(dir);
    }
}
