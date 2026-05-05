<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schools — the tenant root. Every other table either belongs to a
 * school or audits actions taken on one. Columns ordered by signup
 * concern (identity → school config → KYC → billing → moderation).
 *
 * Note on suspended_by FK: the FK target is `users`, which is created
 * AFTER schools (users.school_id depends on this table). The FK is
 * added inside the users CREATE migration once both tables exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $t) {
            // ── Identity ──────────────────────────────────
            $t->string('id', 36)->primary();
            $t->string('name');
            $t->string('phone', 20);
            $t->string('address')->nullable();

            // ── KYC (license + region/city + school type) ─
            $t->string('license_number', 64)->nullable();
            $t->string('region', 64)->nullable();
            $t->string('city', 64)->nullable();
            $t->enum('school_type', ['public', 'private', 'mission', 'ngo'])->nullable();
            $t->enum('kyc_status', ['pending', 'verified', 'rejected'])->default('pending');
            $t->timestamp('kyc_verified_at', 3)->nullable();
            $t->string('kyc_verified_by', 36)->nullable();
            $t->text('kyc_notes')->nullable();

            // ── SMS / school config ───────────────────────
            // NULL = unset; resolution falls through to the platform-admin
            // row's sms_sender, then the env-driven config. SmsService
            // refuses every send when no layer is allocated, surfacing
            // sms.error.senderNotAllocated instead of a generic gateway
            // rejection.
            $t->string('sms_sender', 64)->nullable();
            // NULL = use platform default (App\Sms\Subjects). When a
            // principal saves a list, the school's grades flow uses it strictly.
            $t->json('subjects')->nullable();
            // e.g. ["1","2","3","4","5"]; empty/null falls back to free-text.
            $t->json('grade_levels')->nullable();
            // Section labels, flat list shared across grades, e.g. ["A","B"].
            $t->json('sections')->nullable();
            // JSON array of Carbon dayOfWeek ints (0=Sun..6=Sat). Default
            // resolved at app level to [1,2,3,4,5] when null.
            $t->json('class_days')->nullable();

            // ── Billing ───────────────────────────────────
            $t->enum('plan', ['trial', 'school', 'starter', 'standard', 'pro', 'basic'])->default('trial');
            $t->dateTime('trial_ends_at', 3)->nullable();
            $t->dateTime('current_period_end', 3)->nullable();
            // Pre-paid SMS bundles: spent on top of the monthly cap, carries
            // over month to month.
            $t->unsignedInteger('sms_topup_balance')->default(0);
            $t->timestamp('topup_purchased_at')->nullable();

            // ── Moderation (platform-admin override) ──────
            // suspended_at: blocks SMS regardless of plan/cap state.
            $t->timestamp('suspended_at')->nullable();
            $t->string('suspended_reason', 500)->nullable();
            $t->string('suspended_by', 36)->nullable();
            // Free-form admin notes — separate from kyc_notes (the
            // structured KYC trail). Visible only in admin views.
            $t->text('admin_notes')->nullable();

            $t->timestamp('created_at', 3)->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schools');
    }
};
