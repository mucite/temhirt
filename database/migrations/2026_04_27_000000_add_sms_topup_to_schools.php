<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            // Pre-paid SMS bundles. Spent in addition to the included
            // monthly cap, decremented per-send by SmsService once monthly
            // usage exceeds MONTHLY_SMS_CAP. Carries over month to month.
            $t->unsignedInteger('sms_topup_balance')->default(0)->after('current_period_end');
            // Last successful top-up purchase. Useful for support and the
            // admin schools list — quick "have they ever bought?" signal.
            $t->timestamp('topup_purchased_at')->nullable()->after('sms_topup_balance');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn(['sms_topup_balance', 'topup_purchased_at']);
        });
    }
};
