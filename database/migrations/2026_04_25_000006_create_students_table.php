<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('students', function (Blueprint $t) {
            $t->string('id', 36)->primary();
            $t->string('school_id', 36);
            $t->string('class_id', 36);
            $t->string('name');
            $t->string('parent_name');
            $t->string('parent_phone', 20);
            $t->enum('parent_language', ['am', 'en'])->default('am');
            $t->enum('fee_status', ['paid', 'unpaid', 'partial'])->default('unpaid');
            $t->boolean('is_active')->default(true);
            $t->timestamp('created_at', 3)->useCurrent();

            $t->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
            $t->foreign('class_id')->references('id')->on('classes')->cascadeOnDelete();
            $t->index('school_id',    'students_school_idx');
            $t->index('class_id',     'students_class_idx');
            $t->index('parent_phone', 'students_phone_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};
