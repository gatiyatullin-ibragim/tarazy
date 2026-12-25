<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Problems (phase 4 minimum: what judging needs). The editor, versions and packages arrive in phase 5.
 * Test files live in object storage under their SHA-256 (ADR-0010); the database keeps only the hashes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('problems', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('slug', 64)->unique();
            $table->string('title', 200);
            $table->text('statement');
            $table->integer('cpu_ms');
            $table->integer('wall_ms');
            $table->integer('memory_kib');
            $table->integer('output_kib')->default(65536);
            $table->string('checker', 16)->default('tokens');
            $table->double('float_epsilon')->nullable();
            $table->boolean('is_published')->default(false);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE problems
              ADD CONSTRAINT problems_slug CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
              ADD CONSTRAINT problems_limits CHECK (cpu_ms BETWEEN 100 AND 20000 AND wall_ms BETWEEN cpu_ms AND 60000
                AND memory_kib BETWEEN 16384 AND 2097152 AND output_kib BETWEEN 1 AND 262144),
              ADD CONSTRAINT problems_checker CHECK (checker IN ('exact', 'tokens', 'float')
                AND ((checker = 'float') = (float_epsilon IS NOT NULL AND float_epsilon > 0)))
            SQL);

        Schema::create('problem_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('problem_id')->constrained()->cascadeOnDelete();
            $table->integer('ordinal');
            $table->char('input_sha256', 64);
            $table->char('answer_sha256', 64);
            $table->integer('input_bytes');
            $table->integer('answer_bytes');
            $table->boolean('is_sample')->default(false);
            $table->unique(['problem_id', 'ordinal']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE problem_tests
              ADD CONSTRAINT problem_tests_ordinal CHECK (ordinal BETWEEN 1 AND 1000),
              ADD CONSTRAINT problem_tests_sha CHECK (input_sha256 ~ '^[0-9a-f]{64}$' AND answer_sha256 ~ '^[0-9a-f]{64}$'),
              ADD CONSTRAINT problem_tests_bytes CHECK (input_bytes >= 0 AND answer_bytes >= 0)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('problem_tests');
        Schema::dropIfExists('problems');
    }
};
