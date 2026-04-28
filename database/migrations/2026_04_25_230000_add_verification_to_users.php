<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            // Phone-binding verification: stamped when the principal types
            // back the SMS code we sent at signup. Email is just a login
            // key in this app — phone is the verified identity.
            $t->timestamp('phone_verified_at', 3)->nullable()->after('phone');
            // Reserved for future email-link verification. Not used yet.
            $t->timestamp('email_verified_at', 3)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['phone_verified_at', 'email_verified_at']);
        });
    }
};
