<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invites', function (Blueprint $t) {
            // Soft-cancel + audit. We keep the row instead of deleting so a
            // principal can answer "did anyone cancel this invite?" later.
            $t->dateTime('cancelled_at', 3)->nullable()->after('accepted_at');
            $t->string('cancelled_by', 36)->nullable()->after('cancelled_at');
            $t->foreign('cancelled_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invites', function (Blueprint $t) {
            $t->dropForeign(['cancelled_by']);
            $t->dropColumn(['cancelled_at', 'cancelled_by']);
        });
    }
};
