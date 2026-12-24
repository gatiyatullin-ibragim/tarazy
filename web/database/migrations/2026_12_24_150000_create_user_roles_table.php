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
        Schema::create('user_roles', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('granted_at')->useCurrent();
            $table->primary(['user_id', 'role']);
            $table->index('role');
        });
        DB::statement("ALTER TABLE user_roles ADD CONSTRAINT user_roles_role_known CHECK (role IN ('student', 'teacher', 'admin'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
    }
};
