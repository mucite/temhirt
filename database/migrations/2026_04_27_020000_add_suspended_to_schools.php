<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            // Platform-admin override: when set, the school cannot send SMS
            // regardless of plan/cap state. Used for anti-abuse, legal
            // requests, or non-payment after promised renewal. Cleared on
            // unsuspend; the admin_actions log is the audit trail.
            $t->timestamp('suspended_at')->nullable()->after('topup_purchased_at');
            $t->string('suspended_reason', 500)->nullable()->after('suspended_at');
            $t->string('suspended_by', 36)->nullable()->after('suspended_reason');

            // Free-form notes the founder wants to keep on a school —
            // separate from kyc_notes (which is the structured KYC trail).
            // Visible only in admin views.
            $t->text('admin_notes')->nullable()->after('suspended_by');

            $t->foreign('suspended_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropForeign(['suspended_by']);
            $t->dropColumn(['suspended_at', 'suspended_reason', 'suspended_by', 'admin_notes']);
        });
    }
};
