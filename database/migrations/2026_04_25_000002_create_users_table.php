<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users — every human (and the platform-admin row) the app knows about.
 * Tenant scope is the school_id FK; super_admins live in a dedicated
 * platform school so the FK stays NOT NULL.
 *
 * This migration also closes the cross-table FK back to schools
 * (suspended_by → users). The schools CREATE defined the column without
 * its FK because users didn't exist yet; we add the FK here, once both
 * tables are in place, so a single-purpose follow-up migration isn't
 * needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('name');
            $t->string('email', 320);
            $t->timestamp('email_verified_at', 3)->nullable();
            $t->string('phone', 20)->nullable();
            // Phone-binding verification: stamped when the principal
            // types back the SMS code we send at signup. Email is just
            // a login key in this app — phone is the verified identity.
            $t->timestamp('phone_verified_at', 3)->nullable();
            $t->string('password_hash');
            // 'super_admin' is the platform-wide operator. Distinct from
            // school-level 'admin' (an enhanced principal).
            $t->enum('role', ['teacher', 'principal', 'admin', 'super_admin'])->default('teacher');
            // TOTP 2FA — currently used for super-admin role; principals
            // adopt later. totp_secret is base32, encrypted at rest via
            // model cast; totp_recovery is a JSON array of bcrypt hashes.
            $t->text('totp_secret')->nullable();
            $t->timestamp('totp_enabled_at', 3)->nullable();
            $t->text('totp_recovery')->nullable();
            // Soft revoke: stamped instead of deleting so attendance and
            // grade history this user recorded keeps a valid FK target.
            $t->timestamp('deactivated_at', 3)->nullable();
            $t->string('deactivated_by', 36)->nullable();
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->unique('email', 'users_email_unique');
            $t->index('school_id', 'users_school_idx');
        });

        // Now that users exists, close the back-FK from schools.
        Schema::table('schools', function (Blueprint $t) {
            $t->foreign('suspended_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Drop the back-FK before users so MySQL doesn't refuse the
        // table drop with FK still referencing it.
        Schema::table('schools', function (Blueprint $t) {
            $t->dropForeign(['suspended_by']);
        });
        Schema::dropIfExists('users');
    }
};
