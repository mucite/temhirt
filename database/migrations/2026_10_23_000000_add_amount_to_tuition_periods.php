<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each owed period costs, in whole birr. Nullable: periods marked
 * before this existed, and schools that only want the reminder, carry
 * none, and the SMS then names the periods without a total.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tuition_periods', function (Blueprint $t) {
            $t->unsignedInteger('amount')->nullable()->after('period_label');
        });
    }

    public function down(): void
    {
        Schema::table('tuition_periods', function (Blueprint $t) {
            $t->dropColumn('amount');
        });
    }
};
