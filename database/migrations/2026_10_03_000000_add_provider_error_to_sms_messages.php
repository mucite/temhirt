<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the SMS provider's verbatim rejection text on the row.
 *
 * error_message holds a short sms.error.* category for schools, and
 * sms.error.refused is the catch-all when the provider's text matches no
 * known bucket. The only copy of that text was a warning log line — which
 * a production LOG_LEVEL=error drops, leaving support nothing to go on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->text('provider_error')->nullable()->after('error_message');
        });
    }

    public function down(): void
    {
        Schema::table('sms_messages', function (Blueprint $t) {
            $t->dropColumn('provider_error');
        });
    }
};
