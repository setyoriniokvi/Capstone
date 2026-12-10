<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mode Google Drive per periode: "oauth" (akun Google yang dihubungkan admin) atau "service_account" (file JSON
 * service account, disimpan terenkripsi di sini). Sekali jalan: GOOGLE_DRIVE_AUTH dan isi file GOOGLE_DRIVE_CREDENTIALS
 * (bila terbaca) disalin ke periode yang sudah ada; nilai yang sudah diisi periode tidak ditimpa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('period_integrations', function (Blueprint $table) {
            $table->string('drive_auth', 20)->nullable()->after('wa_sender');
            $table->text('drive_service_account')->nullable()->after('drive_client_secret');
        });

        $auth = in_array(config('capstone.drive.auth'), ['oauth', 'service_account'], true) ? config('capstone.drive.auth') : null;
        $path = config('capstone.drive.credentials_path');
        $json = $path && is_readable($path) ? trim((string) file_get_contents($path)) : null;
        if (! $auth && ! $json) {
            return;
        }

        foreach (DB::table('periods')->pluck('id') as $periodId) {
            $row = DB::table('period_integrations')->where('period_id', $periodId)->first();
            $values = array_filter([
                'drive_auth' => blank($row?->drive_auth) ? $auth : null,
                'drive_service_account' => blank($row?->drive_service_account) && $json ? Crypt::encryptString($json) : null,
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
        Schema::table('period_integrations', function (Blueprint $table) {
            $table->dropColumn(['drive_auth', 'drive_service_account']);
        });
    }
};
