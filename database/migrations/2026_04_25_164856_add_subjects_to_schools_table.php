<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            // Nullable JSON. When NULL the platform default subjects (the 7 in
            // App\Sms\Subjects) are used. Once a principal saves a list, the
            // school's grades flow uses that list strictly.
            $t->json('subjects')->nullable()->after('sms_sender');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn('subjects');
        });
    }
};
