<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_kind', 16);
            $table->string('action', 64);
            $table->string('subject_type', 64);
            $table->string('subject_id', 64);
            $table->jsonb('diff')->default('{}');
            $table->ipAddress('ip')->nullable();
            $table->timestampTz('at')->useCurrent();
            $table->index(['subject_type', 'subject_id']);
            $table->index('at');
        });
        DB::statement("ALTER TABLE audit_log ADD CONSTRAINT audit_log_actor_kind CHECK (actor_kind IN ('user', 'console', 'system'))");

        // Append-only, enforced by the database for every role including the owner.
        // The single allowed UPDATE is ON DELETE SET NULL of actor_id when an account is erased.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_log_append_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF TG_OP = 'UPDATE' AND NEW.actor_id IS NULL AND OLD.actor_id IS NOT NULL
                 AND (to_jsonb(NEW) - 'actor_id') = (to_jsonb(OLD) - 'actor_id') THEN
                RETURN NEW;
              END IF;
              RAISE EXCEPTION 'audit_log is append-only' USING ERRCODE = 'insufficient_privilege';
            END $$;
            CREATE TRIGGER audit_log_no_update_delete BEFORE UPDATE OR DELETE ON audit_log
              FOR EACH ROW EXECUTE FUNCTION audit_log_append_only();
            CREATE TRIGGER audit_log_no_truncate BEFORE TRUNCATE ON audit_log
              FOR EACH STATEMENT EXECUTE FUNCTION audit_log_append_only();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
        DB::unprepared('DROP FUNCTION IF EXISTS audit_log_append_only()');
    }
};
