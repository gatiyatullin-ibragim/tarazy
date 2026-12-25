<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Phase 5: problem versions (brief §7: "опубликованная версия неизменяема, посылка помнит свою версию").
 *
 * - A problem keeps its identity, slug, topics and difficulty; everything judged lives in a version.
 * - Subtasks list their tests (a test may count for several subtasks); points add up to 100 (checked on publish).
 * - At most one draft per problem. A published version never changes or disappears (trigger), and neither do its
 *   tests, subtasks or author solutions.
 * - problems.published_version_id points to a published version of the same problem (composite FK + trigger).
 * - submissions remember the version they were judged against, consistent with their problem (composite FK).
 * - Package checks (author solutions + test validation) are submissions of kind author_solution / validation.
 *
 * Expand → migrate → contract happen in one migration because nothing is deployed yet (KNOWN_LIMITATIONS); from the
 * first release on they are separate migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE problem_versions (
              id bigserial PRIMARY KEY,
              problem_id bigint NOT NULL REFERENCES problems(id) ON DELETE RESTRICT,
              number integer NOT NULL CHECK (number >= 1),
              status varchar(16) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published')),
              title varchar(200) NOT NULL CHECK (length(btrim(title)) > 0),
              statement_md text NOT NULL DEFAULT '' CHECK (octet_length(statement_md) <= 131072),
              statement_html text NOT NULL DEFAULT '',
              cpu_ms integer NOT NULL DEFAULT 1000,
              wall_ms integer NOT NULL DEFAULT 3000,
              memory_kib integer NOT NULL DEFAULT 262144,
              output_kib integer NOT NULL DEFAULT 65536,
              checker varchar(16) NOT NULL DEFAULT 'tokens',
              float_epsilon double precision,
              checker_language varchar(32),
              checker_source text,
              checker_source_sha256 char(64),
              validator_language varchar(32),
              validator_source text,
              created_by bigint REFERENCES users(id) ON DELETE SET NULL,
              published_by bigint REFERENCES users(id) ON DELETE SET NULL,
              published_at timestamptz,
              created_at timestamptz NOT NULL DEFAULT now(),
              updated_at timestamptz NOT NULL DEFAULT now(),
              UNIQUE (problem_id, number),
              UNIQUE (id, problem_id),
              CONSTRAINT problem_versions_limits CHECK (cpu_ms BETWEEN 100 AND 20000 AND wall_ms BETWEEN cpu_ms AND 60000
                AND memory_kib BETWEEN 16384 AND 2097152 AND output_kib BETWEEN 1 AND 262144),
              CONSTRAINT problem_versions_checker CHECK (
                (checker IN ('exact', 'tokens') AND float_epsilon IS NULL AND checker_source IS NULL)
                OR (checker = 'float' AND float_epsilon > 0 AND checker_source IS NULL)
                OR (checker = 'custom' AND float_epsilon IS NULL AND checker_language ~ '^checker-[a-z0-9.+_-]+$'
                    AND checker_source IS NOT NULL AND octet_length(checker_source) BETWEEN 1 AND 65536
                    AND checker_source_sha256 ~ '^[0-9a-f]{64}$')),
              CONSTRAINT problem_versions_validator CHECK ((validator_source IS NULL) = (validator_language IS NULL)
                AND (validator_source IS NULL OR octet_length(validator_source) BETWEEN 1 AND 65536)),
              CONSTRAINT problem_versions_published CHECK ((status = 'published') = (published_at IS NOT NULL))
            );
            CREATE UNIQUE INDEX problem_versions_one_draft ON problem_versions (problem_id) WHERE status = 'draft';

            CREATE TABLE problem_subtasks (
              id bigserial PRIMARY KEY,
              version_id bigint NOT NULL REFERENCES problem_versions(id) ON DELETE CASCADE,
              number integer NOT NULL CHECK (number BETWEEN 1 AND 50),
              points integer NOT NULL CHECK (points BETWEEN 0 AND 100),
              title varchar(200) NOT NULL DEFAULT '',
              -- Test ordinals; a test may belong to several subtasks (samples usually belong to all).
              tests integer[] NOT NULL CHECK (cardinality(tests) BETWEEN 1 AND 1000),
              UNIQUE (version_id, number)
            );

            CREATE TABLE problem_solutions (
              id bigserial PRIMARY KEY,
              version_id bigint NOT NULL REFERENCES problem_versions(id) ON DELETE CASCADE,
              name varchar(64) NOT NULL CHECK (name ~ '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'),
              language varchar(32) NOT NULL,
              source text NOT NULL CHECK (octet_length(source) BETWEEN 1 AND 65536),
              expected varchar(8) NOT NULL CHECK (expected IN ('OK', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE', 'FAIL')),
              UNIQUE (version_id, name)
            );

            -- Tests move from problems to versions.
            ALTER TABLE problem_tests ADD COLUMN version_id bigint REFERENCES problem_versions(id) ON DELETE CASCADE;

            ALTER TABLE problems ADD COLUMN topics text[] NOT NULL DEFAULT '{}';
            ALTER TABLE problems ADD COLUMN difficulty smallint NOT NULL DEFAULT 1 CHECK (difficulty BETWEEN 1 AND 5);
            ALTER TABLE problems ADD COLUMN published_version_id bigint;

            -- Migrate: every existing problem becomes version 1, published if it was published.
            INSERT INTO problem_versions (problem_id, number, status, title, statement_md, cpu_ms, wall_ms, memory_kib,
                output_kib, checker, float_epsilon, created_by, published_by, published_at, created_at, updated_at)
              SELECT id, 1, CASE WHEN is_published THEN 'published' ELSE 'draft' END, title, statement, cpu_ms, wall_ms,
                memory_kib, output_kib, checker, float_epsilon, author_id, CASE WHEN is_published THEN author_id END,
                CASE WHEN is_published THEN updated_at END, created_at, updated_at
              FROM problems;
            UPDATE problem_tests t SET version_id = v.id FROM problem_versions v WHERE v.problem_id = t.problem_id;
            UPDATE problems p SET published_version_id = v.id
              FROM problem_versions v WHERE v.problem_id = p.id AND v.status = 'published';

            -- Contract.
            ALTER TABLE problem_tests ALTER COLUMN version_id SET NOT NULL;
            ALTER TABLE problem_tests DROP CONSTRAINT problem_tests_problem_id_ordinal_unique;
            ALTER TABLE problem_tests DROP COLUMN problem_id;
            ALTER TABLE problem_tests ADD CONSTRAINT problem_tests_version_ordinal UNIQUE (version_id, ordinal);
            ALTER TABLE problems DROP CONSTRAINT problems_limits, DROP CONSTRAINT problems_checker;
            ALTER TABLE problems DROP COLUMN title, DROP COLUMN statement, DROP COLUMN cpu_ms, DROP COLUMN wall_ms,
              DROP COLUMN memory_kib, DROP COLUMN output_kib, DROP COLUMN checker, DROP COLUMN float_epsilon,
              DROP COLUMN is_published;
            ALTER TABLE problems ADD CONSTRAINT problems_published_version
              FOREIGN KEY (published_version_id, id) REFERENCES problem_versions (id, problem_id);

            -- Published content is frozen: versions, and everything that belongs to them.
            CREATE OR REPLACE FUNCTION problem_version_frozen() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF TG_OP = 'UPDATE' AND OLD.status = 'draft' THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'DELETE' AND OLD.status = 'draft' THEN
                RETURN OLD;
              END IF;
              RAISE EXCEPTION 'published problem version % is immutable', OLD.id USING ERRCODE = 'check_violation';
            END $$;
            CREATE TRIGGER problem_versions_frozen BEFORE UPDATE OR DELETE ON problem_versions
              FOR EACH ROW EXECUTE FUNCTION problem_version_frozen();

            CREATE OR REPLACE FUNCTION problem_version_part_frozen() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
              v_status varchar;
            BEGIN
              SELECT status INTO v_status FROM problem_versions
                WHERE id = CASE WHEN TG_OP = 'DELETE' THEN OLD.version_id ELSE NEW.version_id END;
              -- The version itself is being deleted (a draft, by cascade): nothing to protect.
              IF v_status IS NULL OR v_status = 'draft' THEN
                IF TG_OP = 'UPDATE' AND OLD.version_id <> NEW.version_id THEN
                  RAISE EXCEPTION '% rows cannot move between versions', TG_TABLE_NAME USING ERRCODE = 'check_violation';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              RAISE EXCEPTION '% of a published version are immutable', TG_TABLE_NAME USING ERRCODE = 'check_violation';
            END $$;
            CREATE TRIGGER problem_tests_frozen BEFORE INSERT OR UPDATE OR DELETE ON problem_tests
              FOR EACH ROW EXECUTE FUNCTION problem_version_part_frozen();
            CREATE TRIGGER problem_subtasks_frozen BEFORE INSERT OR UPDATE OR DELETE ON problem_subtasks
              FOR EACH ROW EXECUTE FUNCTION problem_version_part_frozen();
            CREATE TRIGGER problem_solutions_frozen BEFORE INSERT OR UPDATE OR DELETE ON problem_solutions
              FOR EACH ROW EXECUTE FUNCTION problem_version_part_frozen();

            -- The current version of a problem must be published.
            CREATE OR REPLACE FUNCTION problem_published_version_check() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.published_version_id IS NOT NULL AND NOT EXISTS (
                  SELECT 1 FROM problem_versions WHERE id = NEW.published_version_id AND status = 'published') THEN
                RAISE EXCEPTION 'problem % may only point to a published version', NEW.id USING ERRCODE = 'check_violation';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER problems_published_version BEFORE INSERT OR UPDATE OF published_version_id ON problems
              FOR EACH ROW EXECUTE FUNCTION problem_published_version_check();

            -- Submissions remember their version; package checks are submissions too.
            ALTER TABLE submissions ADD COLUMN problem_version_id bigint;
            UPDATE submissions s SET problem_version_id = p.published_version_id FROM problems p WHERE p.id = s.problem_id;
            UPDATE submissions s SET problem_version_id = v.id FROM problem_versions v
              WHERE s.problem_version_id IS NULL AND v.problem_id = s.problem_id AND v.number = 1;
            ALTER TABLE submissions ALTER COLUMN problem_version_id SET NOT NULL;
            ALTER TABLE submissions ADD CONSTRAINT submissions_problem_version
              FOREIGN KEY (problem_version_id, problem_id) REFERENCES problem_versions (id, problem_id) ON DELETE RESTRICT;
            CREATE INDEX submissions_problem_version ON submissions (problem_version_id);

            CREATE TABLE package_checks (
              id bigserial PRIMARY KEY,
              public_id char(26) NOT NULL UNIQUE,
              problem_id bigint NOT NULL,
              problem_version_id bigint NOT NULL,
              fingerprint char(64) NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
              requested_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
              status varchar(16) NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'passed', 'failed')),
              created_at timestamptz NOT NULL DEFAULT now(),
              finished_at timestamptz,
              FOREIGN KEY (problem_version_id, problem_id) REFERENCES problem_versions (id, problem_id) ON DELETE CASCADE,
              CONSTRAINT package_checks_finished CHECK ((status = 'running') = (finished_at IS NULL))
            );
            CREATE INDEX package_checks_version ON package_checks (problem_version_id, id DESC);

            ALTER TABLE submissions ADD COLUMN kind varchar(16) NOT NULL DEFAULT 'solution'
              CHECK (kind IN ('solution', 'author_solution', 'validation'));
            ALTER TABLE submissions ADD COLUMN package_check_id bigint REFERENCES package_checks(id) ON DELETE CASCADE;
            ALTER TABLE submissions ADD COLUMN package_role varchar(64);
            ALTER TABLE submissions ADD COLUMN expected_verdict varchar(8)
              CHECK (expected_verdict IN ('OK', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE', 'FAIL'));
            ALTER TABLE submissions ADD CONSTRAINT submissions_kind CHECK (
              (kind = 'solution' AND package_check_id IS NULL AND package_role IS NULL AND expected_verdict IS NULL)
              OR (kind = 'author_solution' AND package_check_id IS NOT NULL AND package_role IS NOT NULL
                  AND expected_verdict IS NOT NULL)
              OR (kind = 'validation' AND package_check_id IS NOT NULL AND expected_verdict IS NULL));
            CREATE INDEX submissions_user_solutions ON submissions (user_id, id DESC) WHERE kind = 'solution';
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Not reversible: problem versions replace columns of problems (restore from backup).');
    }
};
