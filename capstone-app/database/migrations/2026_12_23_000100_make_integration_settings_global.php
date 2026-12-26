<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Konfigurasi layanan luar (WhatsApp Fonnte, Email SMTP, Koneksi Google Drive) tidak lagi per periode: satu
 * konfigurasi untuk seluruh aplikasi, diatur admin fakultas dari Kelola Periode → Konfigurasi.
 *
 * Data lama dipindahkan per kelompok (WhatsApp / Email / Google Drive) dari periode terbaik yang sudah mengisinya:
 * periode aktif lebih dulu, lalu yang terakhir diubah. Satu kelompok selalu diambil utuh dari satu periode (mis.
 * Client ID & Client Secret tidak dicampur dari dua periode). Token akun Google (OAuth) periode tersebut disalin ke
 * storage/app/private/google-drive-oauth.json. Nilai terenkripsi disalin apa adanya (APP_KEY sama).
 */
return new class extends Migration
{
    private const GROUPS = [
        'whatsapp' => ['fonnte_token', 'wa_sender'],
        'mail' => ['mail_host', 'mail_port', 'mail_scheme', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name'],
        'drive' => ['drive_auth', 'drive_client_id', 'drive_client_secret', 'drive_service_account'],
    ];

    public function up(): void
    {
        Schema::create('integration_settings', function (Blueprint $table) {
            $table->id();
            $table->text('fonnte_token')->nullable();
            $table->string('wa_sender', 30)->nullable();
            $table->string('mail_host', 255)->nullable();
            $table->unsignedSmallInteger('mail_port')->nullable();
            $table->string('mail_scheme', 10)->nullable();
            $table->string('mail_username', 255)->nullable();
            $table->text('mail_password')->nullable();
            $table->string('mail_from_address', 255)->nullable();
            $table->string('mail_from_name', 100)->nullable();
            $table->string('drive_auth', 20)->nullable();
            $table->string('drive_client_id', 255)->nullable();
            $table->text('drive_client_secret')->nullable();
            $table->text('drive_service_account')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        if (Schema::hasTable('period_integrations')) {
            $this->copyFromPeriods();
            Schema::drop('period_integrations');
        }
    }

    private function copyFromPeriods(): void
    {
        $rows = DB::table('period_integrations')
            ->join('periods', 'periods.id', '=', 'period_integrations.period_id')
            ->orderByDesc('periods.is_active')->orderByDesc('period_integrations.updated_at')->orderByDesc('period_integrations.id')
            ->select('period_integrations.*')->get();
        if ($rows->isEmpty()) {
            return;
        }

        $values = [];
        $drivePeriod = null;
        foreach (self::GROUPS as $group => $columns) {
            // Kelompok dianggap terisi bila salah satu kolom pentingnya terisi (drive_auth saja belum berarti terisi)
            $key = match ($group) {
                'whatsapp' => ['fonnte_token', 'wa_sender'],
                'mail' => ['mail_host'],
                'drive' => ['drive_client_id', 'drive_client_secret', 'drive_service_account'],
            };
            $source = $rows->first(fn ($row) => collect($key)->contains(fn ($column) => filled($row->{$column})));
            if (! $source) {
                continue;
            }
            foreach ($columns as $column) {
                $values[$column] = $source->{$column};
            }
            if ($group === 'drive') {
                $drivePeriod = $source->period_id;
            }
        }

        DB::table('integration_settings')->insert($values + ['updated_by' => $rows->first()->updated_by, 'created_at' => now(), 'updated_at' => now()]);

        $disk = Storage::disk('local');
        $periodFile = $drivePeriod ? "google-drive-oauth-{$drivePeriod}.json" : null;
        if ($periodFile && $disk->exists($periodFile) && ! $disk->exists('google-drive-oauth.json')) {
            $disk->put('google-drive-oauth.json', $disk->get($periodFile));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_settings');

        // Struktur lama dibuat ulang (kosong); file token per periode tidak dihapus oleh up(), jadi tetap ada.
        if (! Schema::hasTable('period_integrations')) {
            Schema::create('period_integrations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('period_id')->unique()->constrained()->cascadeOnDelete();
                $table->text('fonnte_token')->nullable();
                $table->string('wa_sender', 30)->nullable();
                $table->string('mail_host', 255)->nullable();
                $table->unsignedSmallInteger('mail_port')->nullable();
                $table->string('mail_scheme', 10)->nullable();
                $table->string('mail_username', 255)->nullable();
                $table->text('mail_password')->nullable();
                $table->string('mail_from_address', 255)->nullable();
                $table->string('mail_from_name', 100)->nullable();
                $table->string('drive_auth', 20)->nullable();
                $table->string('drive_client_id', 255)->nullable();
                $table->text('drive_client_secret')->nullable();
                $table->text('drive_service_account')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }
};
