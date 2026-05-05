<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add 'sales' to the users.role enum. The new role is a narrow admin-
 * panel actor — can list / create / approve schools and toggle the
 * Chapa sandbox flag, but is locked out of:
 *   - sender-ID writes (per-school + platform default + bulk)
 *   - suspend / unsuspend
 *   - comp-topup, extend-trial, extend-period
 *   - school deletion
 *   - the queue dashboard + retry / forget controls
 *
 * SuperAdmin middleware stays on the dangerous endpoints; a new
 * AdminStaff middleware (super-admin OR sales) gates the read +
 * onboarding endpoints sales needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            // MySQL: extend the enum in place. The original column was
            // created as ENUM('teacher','principal','admin','super_admin')
            // — add 'sales' alongside.
            DB::statement(
                "ALTER TABLE users MODIFY COLUMN role ENUM('teacher','principal','admin','super_admin','sales') NOT NULL DEFAULT 'teacher'"
            );

            return;
        }

        // SQLite (tests): the original `enum()` builder writes a CHECK
        // constraint that refuses 'sales'. SQLite can't widen a CHECK
        // without rewriting the table; the cleanest in-place workaround
        // is to swap the column for a plain TEXT (validation lives at
        // the app layer anyway). Uses ALTER RENAME / ADD / UPDATE / DROP
        // — supported in SQLite >= 3.35 and avoids a full table rebuild.
        DB::statement('ALTER TABLE users RENAME COLUMN role TO role_old');
        DB::statement("ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'teacher'");
        DB::statement('UPDATE users SET role = role_old');
        DB::statement('ALTER TABLE users DROP COLUMN role_old');
    }

    public function down(): void
    {
        // Coerce any sales rows back to a value the original enum allows
        // before re-imposing the constraint, otherwise MySQL strict mode
        // refuses the ALTER with a truncated-data error.
        DB::table('users')->where('role', 'sales')->update(['role' => 'principal']);

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE users MODIFY COLUMN role ENUM('teacher','principal','admin','super_admin') NOT NULL DEFAULT 'teacher'"
            );
        }
        // SQLite: leave the column as plain TEXT (the original CHECK is
        // gone; rolling it back would require another table rewrite).
    }
};
