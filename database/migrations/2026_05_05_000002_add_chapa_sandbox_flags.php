<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sandbox-payments support. Two boolean flags:
 *
 *   schools.chapa_sandbox       — admin-toggleable per school. When ON,
 *                                 every checkout the school initiates is
 *                                 routed through Chapa's TEST keys
 *                                 (CHAPA_SANDBOX_SECRET_KEY) so sales can
 *                                 demo the full Subscribe → checkout →
 *                                 webhook → school-active flow without
 *                                 moving real money.
 *
 *   subscriptions.is_sandbox    — captured at checkout-init time from the
 *                                 school flag. The webhook handler reads
 *                                 it back to verify the inbound signature
 *                                 with the correct secret. Persisting on
 *                                 the subscription (not deriving from the
 *                                 school) keeps the row self-contained:
 *                                 if the admin toggles the school back to
 *                                 live AFTER a sandbox checkout starts,
 *                                 the in-flight transaction still uses
 *                                 sandbox keys end-to-end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->boolean('chapa_sandbox')->default(false)->after('current_period_end');
        });

        Schema::table('subscriptions', function (Blueprint $t) {
            $t->boolean('is_sandbox')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn('chapa_sandbox');
        });

        Schema::table('subscriptions', function (Blueprint $t) {
            $t->dropColumn('is_sandbox');
        });
    }
};
