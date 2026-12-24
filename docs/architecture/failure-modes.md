# Failure modes

Status: **phase 0 draft**. Each row becomes a chaos scenario in phase 8 (brief 12.3). After every scenario the
reconciliation check runs: every accepted submission has exactly one final current attempt, and no attempt was
applied twice.

| Failure | What the user sees | Automatic recovery | Runbook |
|---|---|---|---|
| `kill -9` of a judge-worker mid-test | progress stops for ≤ 30 s, then restarts from test 1 | another worker `XAUTOCLAIM`s the job after the idle timeout; duplicate results are ignored | worker-silent |
| Runner crash or judge VM reboot | as above | on start the runner kills and removes every leftover cgroup under its subtree (`cgroup.kill`, `rmdir`) and wipes slot tmpfs before accepting work | worker-silent |
| Poison job (crashes every worker) | after 3 deliveries: verdict `IE`, "platform error, not counted" | moved to `jobs.dead`; alert | mass-IE |
| Redis down | submit returns `503` with `Retry-After`; live updates fall back to HTTP polling | relay keeps rows unpublished and retries; consumers reconnect | queue-growing |
| Redis data loss | submissions stay `queued` | `artisan judge:requeue-unfinished` resets `published_at` for non-final attempts; duplicates are harmless | queue-growing |
| PostgreSQL connection lost | web `503`; judging continues | results stay pending in the stream until the consumer reconnects | db-restore |
| Object storage unavailable | judging waits; submissions stay `queued`/`compiling` | worker retries download with backoff; tests already in the local cache keep working; job is not acknowledged | queue-growing |
| Duplicate delivery of a job | nothing | first final result wins | none |
| Two results for one attempt | nothing | `(submission_id, attempt_no)` + "not final" guard | none |
| Old attempt result after rejudge | nothing | fencing on `current_attempt_no` | none |
| Reverb down | live updates stop; the page polls every 5 s | Reverb restarts; clients reconnect with backoff | none |
| Queue longer than capacity | practice: honest message with position; contest still accepted | backpressure; alert on contest lag | queue-growing |
| Clock skew on judge VM | none | judge timestamps are informational; all decisions use database time | none |

Runbooks live in `docs/operations/runbooks/` (written in phase 8, linked from each alert).
