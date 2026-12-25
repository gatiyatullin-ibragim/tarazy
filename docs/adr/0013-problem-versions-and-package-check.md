# ADR-0013: Problem versions, teacher checkers and the package check

- Status: accepted
- Date: 2026-12-25

## Context
Brief §7: a published version is immutable, a submission remembers its version, a teacher writes checkers, and
before publication every author solution must get its expected verdict and a validator must confirm the tests. The
judge has no database access (ADR-0009), and its only privileged part, `sandbox-runner`, accepts one validated
`RunSpec` (ADR-0003). Teacher code is as untrusted as student code.

## Options
1. **Versions as rows, frozen by triggers; checks as ordinary submissions; checkers as a language.** A teacher checker
   is a manifest `checker-cpp20` whose run stage gets `input.txt output.txt answer.txt` as files in `/work`. Package
   checks are submissions of kind `author_solution` / `validation` on the practice queue.
2. **Versions as copies of the whole problem (new slug per version).** Simple reads, but every link and every
   contest pin breaks on a new version.
3. **A separate package-check service and a privileged checker runner.** Clear separation, but a second pipeline to
   make crash-safe and a second privileged surface.

## Decision
Option 1.
- `problem_versions` carries everything judged. At most one draft per problem (partial unique index). Triggers refuse
  `UPDATE`/`DELETE` of a published version and any write to its tests, subtasks and solutions.
  `problems.published_version_id` must point to a published version of the same problem (composite FK + trigger).
  `submissions.problem_version_id` is `NOT NULL` with a composite FK to `(id, problem_id)`.
- The checker is compiled and run by the unchanged runner. Exit 0 = OK, 1/2 = WA, anything else = IE. Its source
  travels like a test: content-addressed in object storage, referenced by SHA-256 in the job (`checker.source_sha256`).
- Validation is a job kind (`validate`): every test input goes to the validator; OK iff exit 0; answers are not
  downloaded.
- A package check creates one submission per item in one transaction with their outbox rows. The result consumer
  settles the check when the last item is final. Publication requires the latest check to have passed with the
  draft's current **fingerprint** (SHA-256 over limits, checker, validator, test hashes, subtasks, solutions; not over
  title and statement).

## Price
- Package-check items share the practice queue and its capacity limit with students; heavy checks delay practice.
- Every check recompiles the checker for every test run (no compiled-checker cache yet).
- Only C++20 checkers. Interactive problems are out of scope (brief §4).
- The fingerprint lives in PHP (`Authoring::fingerprint`, `packageFingerprint`); two functions must stay in step, a
  test compares them on the demo packages (`tarazy:demo-problems` idempotency).

## Revisit when
- Package checks take a noticeable share of judge time (phase 8 measures), so they need their own queue.
- Checker compile time is a significant part of judging time.
