# Message contracts

JSON Schema (draft 2020-12) for every message between PHP and Rust. Phase 0 holds drafts of the two main messages;
phase 2 adds `progress`, similarity messages and the `fixtures/` directory: valid and invalid examples that both
the PHP and the Rust contract tests load. A change that breaks an existing fixture needs a new major (`v2/`), and
both sides read `v1` and `v2` during the transition.

| Schema | Producer → consumer | Stream |
|---|---|---|
| [v1/judge-job.schema.json](v1/judge-job.schema.json) | outbox-relay → judge-worker | `jobs.contest`, `jobs.practice`, `jobs.rejudge` |
| [v1/judge-result.schema.json](v1/judge-result.schema.json) | judge-worker → result-consumer | `results` |
