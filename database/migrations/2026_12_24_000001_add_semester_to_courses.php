<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The semester a course is taught in (1 or 2); the course form already offered it but nothing stored it.
        Schema::table('courses', function (Blueprint $table) {
            $table->string('semester', 1)->nullable()->after('program_id');
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('semester');
        });
    }
};
