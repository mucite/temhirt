<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Widen the users.role enum to include 'super_admin' — the
        // platform-wide operator. Distinct from school-level 'admin'
        // (which is just an enhanced principal). Super-admins live in a
        // dedicated platform school row so the school_id FK stays NOT NULL.
        // SQLite has no ENUM type, so this is a no-op there (test envs).
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE users
            MODIFY role ENUM('teacher', 'principal', 'admin', 'super_admin') NOT NULL DEFAULT 'teacher'");
    }

    public function down(): void
    {
        // Demote existing super_admin rows before narrowing the enum.
        // Without this, MySQL strict mode aborts the ALTER on truncation
        // and the rollback wedges mid-way.
        DB::table('users')->where('role', 'super_admin')->update(['role' => 'admin']);
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE users
            MODIFY role ENUM('teacher', 'principal', 'admin') NOT NULL DEFAULT 'teacher'");
    }
};
