<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('departments', 'head_user_id')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->foreignId('head_user_id')->nullable()->after('head_of_department')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('departments', 'head_user_id')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('head_user_id');
        });
    }
};
