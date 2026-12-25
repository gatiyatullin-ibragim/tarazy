<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Submissions, their attempts, per-test results and the transactional outbox (ADR-0005, ADR-0006).
 * The invariants that keep "zero losses, zero duplicates" honest live here, not only in PHP:
 * - one submission per (user, idempotency key);
 * - one attempt per (submission, attempt_no); one result row per (attempt, test);
 * - status transitions and status/verdict consistency are checked by triggers and CHECKs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('problem_id')->constrained('problems')->restrictOnDelete();
            $table->string('language', 32);
            $table->text('source');
            $table->char('source_sha256', 64);
            $table->string('status', 16)->default('queued');
            $table->string('verdict', 3)->nullable();
            $table->integer('current_attempt_no')->default(1);
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->timestampsTz();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'id']);
            $table->index(['status', 'id']);
        });

        Schema::create('submission_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
            $table->integer('attempt_no');
            $table->string('priority', 16);
            $table->string('status', 16)->default('queued');
            $table->string('verdict', 3)->nullable();
            $table->text('compile_log')->nullable();
            $table->text('internal_error')->nullable();
            $table->string('worker_id', 128)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['submission_id', 'attempt_no']);
        });

        Schema::create('submission_test_results', function (Blueprint $table) {
            $table->foreignId('attempt_id')->constrained('submission_attempts')->cascadeOnDelete();
            $table->integer('ordinal');
            $table->string('verdict', 3);
            $table->integer('cpu_ms');
            $table->integer('wall_ms');
            $table->integer('memory_kib');
            $table->integer('exit_code')->nullable();
            $table->integer('signal')->nullable();
            $table->integer('reruns')->default(0);
            $table->primary(['attempt_id', 'ordinal']);
        });

        Schema::create('outbox', function (Blueprint $table) {
            $table->id();
            $table->string('stream', 64);
            $table->jsonb('payload');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('published_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            CREATE INDEX outbox_unpublished ON outbox (id) WHERE published_at IS NULL;

            ALTER TABLE submissions
              ADD CONSTRAINT submissions_language CHECK (language ~ '^[a-z0-9][a-z0-9.+_-]{0,31}$'),
              ADD CONSTRAINT submissions_source_size CHECK (octet_length(source) BETWEEN 1 AND 65536),
              ADD CONSTRAINT submissions_attempt CHECK (current_attempt_no >= 1),
              ADD CONSTRAINT submissions_status CHECK (status IN ('queued', 'compiling', 'running', 'judged', 'failed')),
              ADD CONSTRAINT submissions_verdict CHECK (
                (status = 'judged' AND verdict IN ('OK', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE', 'SV'))
                OR (status = 'failed' AND verdict = 'IE')
                OR (status IN ('queued', 'compiling', 'running') AND verdict IS NULL));

            ALTER TABLE submission_attempts
              ADD CONSTRAINT attempts_no CHECK (attempt_no >= 1),
              ADD CONSTRAINT attempts_priority CHECK (priority IN ('contest', 'practice', 'rejudge')),
              ADD CONSTRAINT attempts_status CHECK (status IN ('queued', 'compiling', 'running', 'judged', 'failed')),
              ADD CONSTRAINT attempts_verdict CHECK (
                (status = 'judged' AND verdict IN ('OK', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE', 'SV'))
                OR (status = 'failed' AND verdict = 'IE')
                OR (status IN ('queued', 'compiling', 'running') AND verdict IS NULL)),
              ADD CONSTRAINT attempts_finished CHECK ((status IN ('judged', 'failed')) = (finished_at IS NOT NULL));

            ALTER TABLE submission_test_results
              ADD CONSTRAINT test_results_ordinal CHECK (ordinal BETWEEN 1 AND 1000),
              ADD CONSTRAINT test_results_verdict CHECK (verdict IN ('OK', 'WA', 'TLE', 'MLE', 'RE', 'OLE', 'SV', 'IE')),
              ADD CONSTRAINT test_results_numbers CHECK (cpu_ms >= 0 AND wall_ms >= 0 AND memory_kib >= 0 AND reruns >= 0);

            -- Allowed transitions (docs/architecture/submission-flow.md). Progress is lossy, so an attempt may
            -- skip forward (queued -> running, queued -> judged); it never moves back, and a final attempt is final.
            -- A submission follows its current attempt, plus any -> queued when a new attempt starts (rejudge).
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
              IF TG_TABLE_NAME = 'submissions' AND NEW.status = 'queued' THEN
                IF NEW.current_attempt_no > OLD.current_attempt_no THEN
                  RETURN NEW;
                END IF;
              END IF;
              RAISE EXCEPTION 'forbidden % status transition % -> %', TG_TABLE_NAME, OLD.status, NEW.status
                USING ERRCODE = 'check_violation';
            END $$;
            CREATE TRIGGER submissions_status_transition BEFORE UPDATE OF status ON submissions
              FOR EACH ROW EXECUTE FUNCTION submission_status_transition();
            CREATE TRIGGER attempts_status_transition BEFORE UPDATE OF status ON submission_attempts
              FOR EACH ROW EXECUTE FUNCTION submission_status_transition();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
        Schema::dropIfExists('submission_test_results');
        Schema::dropIfExists('submission_attempts');
        Schema::dropIfExists('submissions');
        DB::unprepared('DROP FUNCTION IF EXISTS submission_status_transition()');
    }
};
