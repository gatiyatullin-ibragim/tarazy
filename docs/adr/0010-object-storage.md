# ADR-0010: Object storage for test files

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
Test inputs, answers, checker binaries and rootfs images are immutable and addressed by SHA-256. The judge VM must
read them with a read-only credential; the web VM writes them. Deployment is two VMs.
MinIO, the usual default, stopped publishing community images in October 2025 and its community repository has since
been archived (moved to the commercial AIStor product), so it is not a supported choice.

## Options
| Option | Licence | Fit | Price |
|---|---|---|---|
| **Garage** (v2.6.0) | AGPL-3.0 | single static binary, small memory footprint, designed for few nodes, per-key read/write permissions | no object versioning or lock (we do not need them: keys are hashes); cluster layout step at install |
| **SeaweedFS** (4.59) | Apache-2.0 | mature, fast, admin UI, many features | more moving parts (master, volume, filer, S3 gateway) than two VMs need |
| **RustFS** | Apache-2.0 | closest MinIO drop-in | young; reviewers recommend it for pilots only |
| **Cloud S3** (any provider) | n/a | zero operations | monthly cost, external dependency, data leaves the university |

## Decision
Garage in development and production, accessed only through the S3 API so that any S3-compatible service can
replace it. We run it unmodified, so AGPL obligations do not reach our code. Two keys: `web-rw` on the web VM,
`judge-ro` on the judge VM. Content-addressed keys `tests/<sha256>`; the judge verifies the hash after download.

## Client (phase 4, 2026-12-25)
Neither side uses an AWS SDK. Both need four requests (PUT, HEAD, GET on `tests/<sha256>`), path-style, one region.
SigV4 for that is about forty lines in PHP (`app/Support/ObjectStore.php`) and in Rust (`judge/crates/worker/src/s3.rs`);
both are checked against one vector, `contracts/v1/vectors/sigv4-get.txt`, computed independently with Python.
Reasons: `aws/aws-sdk-php` is a 30 MB dependency for four calls (and its download stalled the phase 4 build), the
Rust SDK pulls an async runtime into a deliberately synchronous worker, and a smaller dependency tree is a smaller
supply-chain surface on the judge VM. Price: we own the signing code; anything beyond these four calls (multipart,
presigned URLs, virtual-host style) is not supported and would be a reason to revisit.

## Price
- One more stateful service to back up. Problem packages live only in storage, not in PostgreSQL, so the storage
  backup is part of the restore drill, not an optional extra.
- AGPL licence: acceptable for unmodified use; must be reconsidered if we ever patch Garage.

## Revisit when
We need object lock/versioning, multi-site replication beyond Garage's model, or the university provides a managed S3.
