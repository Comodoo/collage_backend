<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            // The college's own examination number, e.g. PST4MEIIZANMETRO/2026/1
            $table->string('college_exam_number')->nullable()->after('registration_number')->index();
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropIndex(['college_exam_number']);
            $table->dropColumn('college_exam_number');
        });
    }
};
