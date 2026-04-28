<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            // KYC / "is this a real school?" fields. Captured at signup,
            // surfaced to platform admin for manual review before paid
            // billing is unlocked. Trial flow does NOT depend on these —
            // a school can sign up, take attendance, send notes, and use
            // SMS through trial without verification.
            $t->string('license_number', 64)->nullable()->after('address');
            $t->string('region', 64)->nullable()->after('license_number');
            $t->string('city', 64)->nullable()->after('region');
            $t->enum('school_type', ['public', 'private', 'mission', 'ngo'])
                ->nullable()->after('city');

            $t->enum('kyc_status', ['pending', 'verified', 'rejected'])
                ->default('pending')->after('school_type');
            $t->timestamp('kyc_verified_at', 3)->nullable()->after('kyc_status');
            $t->string('kyc_verified_by', 36)->nullable()->after('kyc_verified_at');
            $t->text('kyc_notes')->nullable()->after('kyc_verified_by');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $t) {
            $t->dropColumn([
                'license_number', 'region', 'city', 'school_type',
                'kyc_status', 'kyc_verified_at', 'kyc_verified_by', 'kyc_notes',
            ]);
        });
    }
};
