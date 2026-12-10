<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batas ukuran file per milestone dokumen (MB), diatur admin di form milestone Pengaturan Periode.
 * Milestone yang sudah ada memakai 10 MB (sama dengan batas global sebelumnya).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('milestones', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_size_mb')->default(10)->after('allowed_types');
        });
    }

    public function down(): void
    {
        Schema::table('milestones', function (Blueprint $table) {
            $table->dropColumn('max_size_mb');
        });
    }
};
