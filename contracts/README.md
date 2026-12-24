# Message contracts

JSON Schema (draft 2020-12) for every message between PHP and Rust. `v1/fixtures/<message>/{valid,invalid}/` holds
examples that every consumer's contract test loads: the PHP test (`web/tests/Contract`), an independent Python check
in CI (`scripts/ci/check-contracts.sh`), and from phase 3 the Rust test. Similarity messages arrive in phase 7. A change that breaks an existing fixture needs a new major (`v2/`), and
both sides read `v1` and `v2` during the transition.

| Schema | Producer → consumer | Stream |
|---|---|---|
| [v1/judge-job.schema.json](v1/judge-job.schema.json) | outbox-relay → judge-worker | `jobs.contest`, `jobs.practice`, `jobs.rejudge` |
| [v1/judge-result.schema.json](v1/judge-result.schema.json) | judge-worker → result-consumer | `results` |
| [v1/judge-progress.schema.json](v1/judge-progress.schema.json) | judge-worker → live verdict page (best effort) | `progress` |
