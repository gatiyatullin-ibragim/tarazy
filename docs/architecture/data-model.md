# Data model

Status: **phase 0 draft**. The tables are split by owning module; a module never writes another module's tables.

Conventions: internal primary keys are `bigint` identity columns and never leave the server. Every externally visible
row also has `public_id`: 16 random bytes, rendered as 26 Crockford base32 characters, so URLs reveal neither
count nor creation order. All timestamps are `timestamptz` in UTC.

## Core of judging

```mermaid
erDiagram
  users ||--o{ submissions : sends
  problem_versions ||--o{ submissions : "judged against"
  contests ||--o{ submissions : "optional"
  submissions ||--|{ judge_attempts : has
  judge_attempts ||--o{ test_results : records
  problem_versions ||--|{ tests : contains
  problems ||--|{ problem_versions : versions
  submissions ||--o{ outbox : emits
```

## Contests and scoreboard

```mermaid
erDiagram
  contests ||--|{ contest_problems : lists
  contest_problems }o--|| problem_versions : pins
  contests ||--o{ contest_participants : admits
  contest_participants ||--o{ scoreboard_cells : "one per problem"
  contest_problems ||--o{ scoreboard_cells : "one per participant"
  contests ||--o{ rejudge_batches : "may have"
  contests ||--o{ clarifications : has
```

## Invariants held by PostgreSQL

| Invariant | Mechanism |
|---|---|
| One submission per idempotency key | `UNIQUE (user_id, idempotency_key)`, plus stored `request_sha256` to answer 409 on a different body |
| One result per attempt, exactly once | `PRIMARY KEY (submission_id, attempt_no)` on `judge_attempts`; apply is `UPDATE … WHERE status NOT IN ('judged','failed')` |
| Fencing | `submissions.current_attempt_no` is the only attempt allowed to change the submission; `FOREIGN KEY (id, current_attempt_no) → judge_attempts` |
| Legal state transitions | trigger `judge_attempts_transition_guard` rejects pairs not in the transition table |
| Verdict and state agree | `CHECK ((status = 'judged') = (verdict IS NOT NULL AND verdict <> 'IE'))`, `CHECK (status <> 'failed' OR verdict = 'IE')` |
| Published problem versions are immutable | trigger rejects `UPDATE` of a row whose `published_at IS NOT NULL`, and inserts of its tests |
| Submission remembers its version | `submissions.problem_version_id NOT NULL`, FK, no cascade |
| Contest schedule is coherent | `CHECK (starts_at < ends_at)`, `CHECK (freeze_at IS NULL OR freeze_at BETWEEN starts_at AND ends_at)` |
| A contest problem is a published version | FK plus trigger checking `published_at IS NOT NULL` |
| Test files are content-addressed | `input_sha256`, `answer_sha256` are `bytea` with `CHECK (octet_length(...) = 32)` |
| Audit log is append-only | the application role has `INSERT` only; `UPDATE`/`DELETE` revoked |
| Server time only | `submitted_at DEFAULT now()`, the column is not accepted from input |

## Main tables (draft columns)

| Table | Key columns |
|---|---|
| `users` | `public_id`, `name`, `email` (citext unique), `email_verified_at`, `password`, `two_factor_secret` (encrypted), `timezone` default `Asia/Almaty`, `locale` |
| `user_roles` | `(user_id, role)` role ∈ `student, teacher, admin` |
| `groups`, `group_members` | membership role ∈ `member, teacher` |
| `problems` | `public_id`, `slug`, `owner_id` |
| `problem_versions` | `(problem_id, version_no)` unique, `statement_md`, `time_limit_ms`, `memory_limit_kib`, `checker_kind` ∈ `exact, tokens, float, custom`, `checker_sha256`, `validated_at`, `published_at` |
| `tests` | `(problem_version_id, ordinal)` PK, `subtask_no`, `is_sample`, `input_sha256`, `answer_sha256`, sizes |
| `subtasks` | `(problem_version_id, subtask_no)`, `points`, `depends_on int[]` |
| `author_solutions` | `language`, `source`, `expected_verdict` |
| `submissions` | `public_id`, `user_id`, `problem_version_id`, `contest_id NULL`, `kind` ∈ `practice, contest, custom_run`, `language`, `source` (≤ 64 KiB), `submitted_at`, `current_attempt_no`, `status`, `verdict`, `score`, `idempotency_key`, `request_sha256` |
| `judge_attempts` | `(submission_id, attempt_no)` PK, `reason` ∈ `initial, rejudge, retry`, `priority`, `status`, `verdict`, `score`, `max_cpu_ms`, `max_memory_kib`, `worker_id`, `delivery_count`, timestamps |
| `test_results` | `(submission_id, attempt_no, test_ordinal)` PK, `verdict`, `cpu_ms`, `wall_ms`, `memory_kib` |
| `outbox` | `id bigint identity`, `topic`, `payload jsonb`, `created_at`, `published_at NULL`; partial index `WHERE published_at IS NULL` |
| `contests` | `public_id`, `rules` ∈ `icpc, ioi`, `starts_at`, `ends_at`, `freeze_at`, `unfrozen_at`, `penalty_minutes` default 20, `penalize_ce` default false |
| `contest_participants` | `(contest_id, user_id)`, `extra_minutes` |
| `scoreboard_cells` | `(contest_id, participant_id, contest_problem_id)` PK; `wrong_before_first_ok`, `first_ok_at`, `best_score`, `pending`; plus `*_frozen` twins used for the public projection |
| `rejudge_batches` | `scope`, `status` ∈ `previewed, applied, cancelled`, `preview jsonb`, `requested_by`, `applied_by` |
| `similarity_reports`, `similarity_pairs` | `score`, `matched_ranges jsonb`, `reviewed_by`, `decision` (human only) |
| `audit_log` | `actor_id`, `action`, `subject_type`, `subject_id`, `diff jsonb`, `ip`, `at` |

### As built in phase 6
- `groups(public_id, name, owner_id)`, `group_members(group_id, user_id)`: no membership roles; a group is copied
  into a contest's participants when it is added (a snapshot).
- `problems.listed`: an unlisted problem is reachable only through contests.
- `contests`: CHECKs for a schedule of at most 30 days, freeze inside `[start, end]`, unfreeze only after a freeze,
  penalty 0–120. `contest_problems(label ^[A-Z][0-9]?$)` pins a version with a composite FK to
  `problem_versions(id, problem_id)`; a trigger requires it to be published. `contest_participants.extra_minutes`
  0–1440. `contest_announcements`, `contest_clarifications` (CHECKs keep the answer, its author and time together).
- `submissions.contest_id`, `submissions.scoring` ∈ `verdict, points`, `submissions.score` 0–100; a contest
  submission must be of kind `solution`. `submission_attempts.score`, `problem_version_id`, `rejudge_batch_id`.
- `rejudge_batches`: `status` ∈ `running, applied, cancelled`, `scope jsonb` (problems, and after applying the replaced
  results); a partial unique index allows one running batch per contest.
- `scoreboard_cells(contest_id, participant_id, contest_problem_id)`: `facts jsonb` (submission public id → seconds
  from start, pending or final, verdict, score), derived `jury jsonb` and `public jsonb`; FKs cascade from
  participants and contest problems. `scoreboard_versions(contest_id, version)`. See ADR-0014.

The heavy queries for the EXPLAIN report (section 8) are expected to be: scoreboard read, submission history
per user with cursor, contest submission feed for the jury, rejudge preview, and the problem catalogue with the
solved-status join. Phase 8 confirms or replaces this list with measurements.
