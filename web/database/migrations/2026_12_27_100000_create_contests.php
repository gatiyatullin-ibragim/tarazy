<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Phase 6: groups, contests, scoreboard, rejudges (brief §4, §7; ADR-0007, ADR-0014).
 *
 * Owners (a module never writes another module's tables):
 * - Groups: groups, group_members.
 * - Contests: contests, contest_problems, contest_participants, contest_announcements, contest_clarifications.
 * - Submissions: submissions.contest_id/scoring/score, submission_attempts.score/problem_version_id/rejudge_batch_id,
 *   rejudge_batches.
 * - Scoreboard: scoreboard_cells, scoreboard_versions.
 * - Problems: problems.listed (false = only reachable through contests).
 *
 * Purely additive, so down() works.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE problems ADD COLUMN listed boolean NOT NULL DEFAULT true;

            CREATE TABLE groups (
              id bigserial PRIMARY KEY,
              public_id char(26) NOT NULL UNIQUE,
              name varchar(120) NOT NULL CHECK (length(btrim(name)) > 0),
              owner_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX groups_owner ON groups (owner_id);
            CREATE TABLE group_members (
              group_id bigint NOT NULL REFERENCES groups(id) ON DELETE CASCADE,
              user_id bigint NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              added_at timestamptz NOT NULL DEFAULT now(),
              PRIMARY KEY (group_id, user_id)
            );
            CREATE INDEX group_members_user ON group_members (user_id);

            CREATE TABLE contests (
              id bigserial PRIMARY KEY,
              public_id char(26) NOT NULL UNIQUE,
              title varchar(200) NOT NULL CHECK (length(btrim(title)) > 0),
              owner_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              rules varchar(8) NOT NULL CHECK (rules IN ('icpc', 'ioi')),
              starts_at timestamptz NOT NULL,
              ends_at timestamptz NOT NULL,
              freeze_at timestamptz,
              unfrozen_at timestamptz,
              penalty_minutes integer NOT NULL DEFAULT 20 CHECK (penalty_minutes BETWEEN 0 AND 120),
              penalize_ce boolean NOT NULL DEFAULT false,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              CONSTRAINT contests_schedule CHECK (starts_at < ends_at AND ends_at <= starts_at + interval '30 days'),
              CONSTRAINT contests_freeze CHECK (freeze_at IS NULL OR (freeze_at >= starts_at AND freeze_at <= ends_at)),
              CONSTRAINT contests_unfreeze CHECK (unfrozen_at IS NULL OR freeze_at IS NOT NULL)
            );
            CREATE INDEX contests_owner ON contests (owner_id);
            CREATE INDEX contests_starts ON contests (starts_at);

            CREATE TABLE contest_problems (
              id bigserial PRIMARY KEY,
              contest_id bigint NOT NULL REFERENCES contests(id) ON DELETE CASCADE,
              label varchar(3) NOT NULL CHECK (label ~ '^[A-Z][0-9]?$'),
              problem_id bigint NOT NULL,
              problem_version_id bigint NOT NULL,
              UNIQUE (contest_id, label),
              UNIQUE (contest_id, problem_id),
              UNIQUE (id, contest_id),
              FOREIGN KEY (problem_version_id, problem_id) REFERENCES problem_versions (id, problem_id) ON DELETE RESTRICT
            );
            -- A contest judges only published versions (they are immutable, so the pin stays meaningful).
            CREATE OR REPLACE FUNCTION contest_problem_published() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM problem_versions WHERE id = NEW.problem_version_id AND status = 'published') THEN
                RAISE EXCEPTION 'contest problems must pin a published version' USING ERRCODE = 'check_violation';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER contest_problems_published BEFORE INSERT OR UPDATE OF problem_version_id ON contest_problems
              FOR EACH ROW EXECUTE FUNCTION contest_problem_published();

            CREATE TABLE contest_participants (
              contest_id bigint NOT NULL REFERENCES contests(id) ON DELETE CASCADE,
              user_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              extra_minutes integer NOT NULL DEFAULT 0 CHECK (extra_minutes BETWEEN 0 AND 1440),
              added_at timestamptz NOT NULL DEFAULT now(),
              PRIMARY KEY (contest_id, user_id)
            );
            CREATE INDEX contest_participants_user ON contest_participants (user_id);

            CREATE TABLE contest_announcements (
              id bigserial PRIMARY KEY,
              contest_id bigint NOT NULL REFERENCES contests(id) ON DELETE CASCADE,
              author_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              body text NOT NULL CHECK (length(btrim(body)) > 0 AND length(body) <= 2000),
              created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX contest_announcements_contest ON contest_announcements (contest_id, id);

            CREATE TABLE contest_clarifications (
              id bigserial PRIMARY KEY,
              public_id char(26) NOT NULL UNIQUE,
              contest_id bigint NOT NULL REFERENCES contests(id) ON DELETE CASCADE,
              user_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              contest_problem_id bigint,
              question text NOT NULL CHECK (length(btrim(question)) > 0 AND length(question) <= 2000),
              answer text CHECK (answer IS NULL OR (length(btrim(answer)) > 0 AND length(answer) <= 2000)),
              answered_by bigint REFERENCES users(id) ON DELETE RESTRICT,
              answered_at timestamptz,
              public boolean NOT NULL DEFAULT false,
              created_at timestamptz NOT NULL DEFAULT now(),
              FOREIGN KEY (contest_problem_id, contest_id) REFERENCES contest_problems (id, contest_id) ON DELETE CASCADE,
              CONSTRAINT clarifications_answer CHECK ((answer IS NULL) = (answered_at IS NULL) AND (answer IS NULL) = (answered_by IS NULL)),
              CONSTRAINT clarifications_public CHECK (NOT public OR answer IS NOT NULL)
            );
            CREATE INDEX contest_clarifications_contest ON contest_clarifications (contest_id, id);

            CREATE TABLE rejudge_batches (
              id bigserial PRIMARY KEY,
              public_id char(26) NOT NULL UNIQUE,
              contest_id bigint NOT NULL REFERENCES contests(id) ON DELETE CASCADE,
              scope jsonb NOT NULL DEFAULT '{}',
              status varchar(16) NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'applied', 'cancelled')),
              requested_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              decided_by bigint REFERENCES users(id) ON DELETE RESTRICT,
              created_at timestamptz NOT NULL DEFAULT now(),
              decided_at timestamptz,
              CONSTRAINT rejudge_batches_decided CHECK ((status = 'running') = (decided_at IS NULL))
            );
            -- One open rejudge per contest: two previews over the same submissions could not both be applied.
            CREATE UNIQUE INDEX rejudge_batches_one_running ON rejudge_batches (contest_id) WHERE status = 'running';

            ALTER TABLE submissions ADD COLUMN contest_id bigint REFERENCES contests(id) ON DELETE RESTRICT;
            ALTER TABLE submissions ADD COLUMN scoring varchar(8) NOT NULL DEFAULT 'verdict' CHECK (scoring IN ('verdict', 'points'));
            ALTER TABLE submissions ADD COLUMN score smallint CHECK (score BETWEEN 0 AND 100);
            ALTER TABLE submissions ADD CONSTRAINT submissions_contest_kind CHECK (contest_id IS NULL OR kind = 'solution');
            CREATE INDEX submissions_contest ON submissions (contest_id, id) WHERE contest_id IS NOT NULL;

            ALTER TABLE submission_attempts ADD COLUMN score smallint CHECK (score BETWEEN 0 AND 100);
            ALTER TABLE submission_attempts ADD COLUMN problem_version_id bigint REFERENCES problem_versions(id) ON DELETE RESTRICT;
            ALTER TABLE submission_attempts ADD COLUMN rejudge_batch_id bigint REFERENCES rejudge_batches(id) ON DELETE RESTRICT;
            CREATE INDEX submission_attempts_batch ON submission_attempts (rejudge_batch_id) WHERE rejudge_batch_id IS NOT NULL;

            -- A submission follows its current attempt. It may move to any state when a newer attempt takes over
            -- (a rejudge starts, or an applied rejudge replaces a final verdict); otherwise it only moves forward.
            CREATE OR REPLACE FUNCTION submission_status_transition() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
              rank_old int := array_position(ARRAY['queued', 'compiling', 'running'], OLD.status);
              rank_new int := array_position(ARRAY['queued', 'compiling', 'running'], NEW.status);
            BEGIN
              IF NEW.status = OLD.status THEN
                RETURN NEW;
              END IF;
              IF rank_old IS NOT NULL AND (rank_new IS NULL OR rank_new > rank_old) THEN
                RETURN NEW;
              END IF;
              -- Nested, not AND: plpgsql does not promise short-circuit, and attempts have no current_attempt_no.
              IF TG_TABLE_NAME = 'submissions' THEN
                IF NEW.current_attempt_no > OLD.current_attempt_no THEN
                  RETURN NEW;
                END IF;
              END IF;
              RAISE EXCEPTION 'forbidden % status transition % -> %', TG_TABLE_NAME, OLD.status, NEW.status
                USING ERRCODE = 'check_violation';
            END $$;

            CREATE TABLE scoreboard_cells (
              contest_id bigint NOT NULL,
              user_id bigint NOT NULL,
              contest_problem_id bigint NOT NULL,
              -- submission public id -> [seconds from start, "pending"|"final", verdict|null, score|null]
              facts jsonb NOT NULL DEFAULT '{}',
              -- What the jury sees (everything) and what everyone else sees (results before the freeze only).
              jury jsonb NOT NULL,
              public jsonb NOT NULL,
              PRIMARY KEY (contest_id, user_id, contest_problem_id),
              FOREIGN KEY (contest_id, user_id) REFERENCES contest_participants (contest_id, user_id) ON DELETE CASCADE,
              FOREIGN KEY (contest_problem_id, contest_id) REFERENCES contest_problems (id, contest_id) ON DELETE CASCADE
            );
            CREATE TABLE scoreboard_versions (
              contest_id bigint PRIMARY KEY REFERENCES contests(id) ON DELETE CASCADE,
              version bigint NOT NULL DEFAULT 0
            );
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS scoreboard_versions, scoreboard_cells;
            ALTER TABLE submission_attempts DROP COLUMN IF EXISTS rejudge_batch_id, DROP COLUMN IF EXISTS problem_version_id,
              DROP COLUMN IF EXISTS score;
            ALTER TABLE submissions DROP COLUMN IF EXISTS score, DROP COLUMN IF EXISTS scoring, DROP COLUMN IF EXISTS contest_id;
            DROP TABLE IF EXISTS rejudge_batches, contest_clarifications, contest_announcements, contest_participants,
              contest_problems, contests, group_members, groups;
            DROP FUNCTION IF EXISTS contest_problem_published();
            ALTER TABLE problems DROP COLUMN IF EXISTS listed;
            CREATE OR REPLACE FUNCTION submission_status_transition() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
              rank_old int := array_position(ARRAY['queued', 'compiling', 'running'], OLD.status);
              rank_new int := array_position(ARRAY['queued', 'compiling', 'running'], NEW.status);
            BEGIN
              IF NEW.status = OLD.status THEN
                RETURN NEW;
              END IF;
              IF rank_old IS NOT NULL AND (rank_new IS NULL OR rank_new > rank_old) THEN
                RETURN NEW;
              END IF;
              IF TG_TABLE_NAME = 'submissions' AND NEW.status = 'queued' THEN
                IF NEW.current_attempt_no > OLD.current_attempt_no THEN
                  RETURN NEW;
                END IF;
              END IF;
              RAISE EXCEPTION 'forbidden % status transition % -> %', TG_TABLE_NAME, OLD.status, NEW.status
                USING ERRCODE = 'check_violation';
            END $$;
            SQL);
    }
};
