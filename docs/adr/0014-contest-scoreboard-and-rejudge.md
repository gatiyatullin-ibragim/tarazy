# ADR-0014: Contest scoreboard from submission facts, rejudge with preview

- Status: accepted (phase 6)
- Date: 2026-12-25
- Amends: [ADR-0007](0007-scoreboard-storage.md)

## Context
Phase 6 needs ICPC and IOI contests, a freeze that never leaks, a rejudge whose effect the jury sees before anyone
else does (brief §7: «Пересуживание с предпросмотром: чьи вердикты и места изменятся. Применение – отдельным
подтверждением»), and incremental scoreboard updates equal to a full recompute, proven by a property test.

Three things in ADR-0007 did not survive contact with the code:
1. A cell holding only aggregates (tries, first OK time) cannot be updated incrementally when a result changes
   *after* the fact (a rejudge, a late result of an earlier submission, a duplicate delivery): you would need to know
   which submissions are already counted.
2. The modules may not read each other's tables. The result transaction lives in Submissions, the cells in
   Scoreboard, and Scoreboard may depend on Submissions but not the other way round.
3. A rejudge that writes results straight onto submissions shows them to participants before the jury has looked.

## Options
**Cell contents**
1. Aggregates only (ADR-0007 as written). Small; incremental update is wrong for out-of-order and repeated events.
2. **Facts per cell:** the cell keeps a map `submission id → [seconds from start, pending|final, verdict, score]`
   and derives `jury` and `public` views from it with pure functions. Incremental update = replace one fact and
   re-derive the cell, which is idempotent and order-independent by construction.

**How Scoreboard learns about results**
1. Scoreboard polls submissions. Lag, and a second path to keep correct.
2. Submissions calls Scoreboard. Forbidden edge.
3. **Observer interfaces in the caller's contracts:** `Submissions\Contracts\SubmissionObserver` and
   `Contests\Contracts\ContestObserver`, implemented by `Scoreboard\Services\Cells`, registered by tag and called
   inside the caller's transaction.

**Rejudge**
1. Re-run and overwrite. No preview.
2. Copy submissions into a shadow contest. Duplicates data, breaks references.
3. **Shadow attempts:** a batch adds attempt N+1 to every final submission with `rejudge_batch_id` set; results are
   stored on that attempt only, the submission keeps attempt N. The preview compares the two. Applying switches
   `current_attempt_no` in one transaction and recomputes the contest; cancelling marks the batch, and late results
   for it are Stale under the existing fencing.

## Decision
Facts per cell, observers, shadow attempts.

- `scoreboard_cells(contest, participant, problem)` stores `facts` and the derived `jury` and `public` jsonb.
  The public projection treats every fact at or after the freeze second as pending, so a hidden verdict does not
  exist in any public structure: not in the cell, not in the cache, not in the API, the page props or the event.
- `Rules::cell()` and `Rules::rank()` are pure: ICPC (solved at the first OK, penalty `floor(at/60) + tries ×
  penalty`, CE counted only if the contest says so, IE never, nothing after the first OK), IOI (best score).
- `Cells::recompute(contest)` rebuilds every cell from `ContestSubmissions::facts()`. Applying a rejudge and every
  contest change (settings, freeze, unfreeze, end, extra time, participants, problem repins) use it.
- `scoreboard_versions` holds a per-contest version bumped with every change; `Standings::board()` caches by contest,
  version, audience, freeze state and end time. A cache entry can therefore never outlive the data it was built from.
- After commit, `Live` broadcasts on `private-contests.{id}.jury` and, only if the hash of the public projection
  changed, on `private-contests.{id}.public`. Events carry a version or a short hash, never results; the page
  re-reads the API, which decides what this viewer may see.
- A participant sees the public board plus their own row built from jury cells (ambiguity A6).
- Rejudge jobs go to `jobs.rejudge`, the lowest of the three priorities (contest, practice, rejudge). Applying
  needs every item to be final, skips items whose new result is IE, snapshots the replaced results into the batch so
  the applied rejudge still shows what it changed, and is audited. One running batch per contest (partial unique
  index). Applying is a separate POST with `confirm` accepted.

The property test (`tests/Feature/Contests/ScoreboardPropertyTest.php`, 16 seeds × 45 events: submissions, results
in any order, duplicates, rejudge start/result/apply/cancel, freeze, extending the end) compares the incremental
cells with `recompute()` after every step. Two deliberate bugs (`=` → `??=` in the fact update; no recompute after
applying a rejudge) each made it fail.

## Price
- Cells grow with submissions: one fact per submission (four small values). A contest with 5 000 submissions on one
  cell is unlikely; the total is bounded by the contest size. Not measured beyond the tests.
- Every change re-derives one cell from all its facts: O(facts in the cell), not O(1).
- The board is rebuilt on the first read after each version bump. Not measured yet against the 1 000 reads/s target
  (phase 8). ADR-0007's 250 ms coalescing window is not implemented.
- Observers run inside the result transaction: a bug in Scoreboard rolls back the result. This is intended (the
  scoreboard must never disagree with results) but couples their availability.
- A rejudge doubles the attempts of a contest's submissions; attempts are small rows.

## Revisit when
The phase 8 load test misses the scoreboard targets, or contests regularly exceed a few thousand participants.
