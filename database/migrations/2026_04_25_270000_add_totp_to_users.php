<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            // TOTP 2FA — currently used for super-admin role; principals
            // will adopt later once we have non-founder admins.
            //   totp_secret       — base32 secret, encrypted at rest via cast
            //   totp_enabled_at   — when the user finished enrollment
            //   totp_recovery     — JSON array of bcrypt hashes (one per code)
            $t->text('totp_secret')->nullable()->after('email_verified_at');
            $t->timestamp('totp_enabled_at', 3)->nullable()->after('totp_secret');
            $t->text('totp_recovery')->nullable()->after('totp_enabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['totp_secret', 'totp_enabled_at', 'totp_recovery']);
        });
    }
};
