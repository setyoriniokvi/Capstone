<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Konfigurasi: kredensial layanan luar per periode. Token Fonnte & client secret Google disimpan terenkripsi
 * (APP_KEY); kolom kosong = memakai nilai di .env.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('period_integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('fonnte_token')->nullable();
            $table->string('wa_sender', 30)->nullable();
            $table->string('drive_client_id', 255)->nullable();
            $table->text('drive_client_secret')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('period_integrations');
    }
};
