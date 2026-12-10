<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Sekali jalan: kredensial di .env (FONNTE_TOKEN, GOOGLE_DRIVE_CLIENT_ID, GOOGLE_DRIVE_CLIENT_SECRET) disalin ke setiap
 * periode yang sudah ada, karena sejak ini tiap periode berdiri sendiri (tanpa cadangan .env). Nilai yang sudah diisi
 * periode tidak ditimpa. Token & secret dienkripsi seperti cast "encrypted" di PeriodIntegration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $token = config('capstone.fonnte.token');
        $clientId = config('capstone.drive.oauth.client_id');
        $secret = config('capstone.drive.oauth.client_secret');
        if (blank($token) && blank($clientId) && blank($secret)) {
            return;
        }

        foreach (DB::table('periods')->pluck('id') as $periodId) {
            $row = DB::table('period_integrations')->where('period_id', $periodId)->first();
            $values = array_filter([
                'fonnte_token' => blank($row?->fonnte_token) && filled($token) ? Crypt::encryptString($token) : null,
                'drive_client_id' => blank($row?->drive_client_id) && filled($clientId) ? $clientId : null,
                'drive_client_secret' => blank($row?->drive_client_secret) && filled($secret) ? Crypt::encryptString($secret) : null,
            ]);
            if (! $values) {
                continue;
            }
            if ($row) {
                DB::table('period_integrations')->where('id', $row->id)->update($values + ['updated_at' => now()]);
            } else {
                DB::table('period_integrations')->insert($values + ['period_id' => $periodId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Salinan tidak dihapus: nilainya sudah menjadi milik masing-masing periode.
    }
};
