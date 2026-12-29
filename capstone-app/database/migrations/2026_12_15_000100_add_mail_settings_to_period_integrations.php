<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Konfigurasi: pengaturan email (SMTP, mis. Brevo) per periode. Password SMTP terenkripsi (APP_KEY).
 * Kolom kosong = periode memakai MAIL_* dari .env. Hanya menambah kolom; data lama tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('period_integrations', function (Blueprint $table) {
            $table->string('mail_host', 255)->nullable()->after('wa_sender');
            $table->unsignedSmallInteger('mail_port')->nullable()->after('mail_host');
            $table->string('mail_scheme', 10)->nullable()->after('mail_port');
            $table->string('mail_username', 255)->nullable()->after('mail_scheme');
            $table->text('mail_password')->nullable()->after('mail_username');
            $table->string('mail_from_address', 255)->nullable()->after('mail_password');
            $table->string('mail_from_name', 100)->nullable()->after('mail_from_address');
        });
    }

    public function down(): void
    {
        Schema::table('period_integrations', function (Blueprint $table) {
            $table->dropColumn(['mail_host', 'mail_port', 'mail_scheme', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name']);
        });
    }
};
