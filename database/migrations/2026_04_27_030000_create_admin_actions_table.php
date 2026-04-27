<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only audit log of platform-admin operational actions:
 * comp top-ups, trial extensions, suspensions, etc.
 *
 * Why a separate table (not kyc_notes / generic activity log):
 *   - kyc_notes is unstructured prose; we want machine-queryable rows
 *   - we never edit/delete these; mutability would defeat the audit purpose
 *   - lets the school detail page render a "what did I do to this school"
 *     timeline without parsing free text
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('admin_actions', function (Blueprint $t) {
            $t->bigIncrements('id');
            // Nullable so the row survives the admin user being deleted
            // (FK is ON DELETE SET NULL) — audit log must outlive any
            // single staff member. NOT NULL + SET NULL is a contradiction
            // that MySQL refuses with SQLSTATE 1830.
            $t->string('admin_id', 36)->nullable();
            $t->string('school_id', 36);

            // The action discriminator. Kept as a string (not enum) so
            // adding a new lever later doesn't require a migration; we
            // accept the cost of a typo here for the flexibility.
            $t->string('action', 64);

            // Per-action structured payload — credits granted, days added,
            // suspension reason, etc. Always JSON for forward compat.
            $t->json('payload')->nullable();

            // Free-text reason the admin typed at the time of the action.
            // Indexed lightly for grep/UI search; not full-text.
            $t->string('reason', 500)->nullable();

            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('admin_id')->references('id')->on('users')->nullOnDelete();
            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->index(['school_id', 'created_at'], 'admin_actions_school_recent_idx');
            $t->index(['action', 'created_at'],    'admin_actions_action_recent_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_actions');
    }
};
