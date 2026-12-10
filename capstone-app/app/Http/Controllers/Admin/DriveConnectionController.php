<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Period;
use App\Models\PeriodIntegration;
use App\Services\Drive\DriveOAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * F33–F41 — mode OAuth Google Drive: admin menghubungkan / memutuskan akun Google yang menyimpan dokumen.
 * Persetujuan dilakukan di halaman Google; aplikasi hanya menerima kode lalu menukarnya dengan token.
 * Client ID & Client Secret OAuth diisi per periode di kartu Koneksi Google Drive (kosong = periode tanpa nilai).
 */
class DriveConnectionController extends Controller
{
    private const STATE_KEY = 'gdrive_oauth_state';

    /**
     * Mode (OAuth / service account) + kredensialnya, per periode.
     * OAuth: Client ID + Client Secret; field berisi nilai saat ini (secret disensor), dikosongkan = periode tanpa nilai.
     * Service account: file JSON dari Google Cloud (disimpan terenkripsi); tanpa file baru = file lama tetap dipakai.
     */
    public function credentials(Request $request): RedirectResponse
    {
        $period = Period::workspace();
        abort_unless($period, 404);
        $data = $request->validate([
            'drive_auth' => ['required', 'in:'.implode(',', array_keys(PeriodIntegration::DRIVE_AUTHS))],
            'drive_client_id' => ['nullable', 'string', 'max:255'],
            'drive_client_secret' => ['nullable', 'string', 'max:255'],
            'drive_service_account' => ['nullable', 'file', 'max:20'],
        ], ['drive_service_account.max' => 'Ukuran file JSON service account maksimal 20 KB.']);

        $values = [
            'drive_auth' => $data['drive_auth'],
            'drive_client_id' => filled($data['drive_client_id'] ?? null) ? trim($data['drive_client_id']) : null,
            'drive_client_secret' => filled($data['drive_client_secret'] ?? null) ? trim($data['drive_client_secret']) : null,
        ];
        if ($request->hasFile('drive_service_account')) {
            $json = trim((string) $request->file('drive_service_account')->get());
            $key = json_decode($json, true);
            if (! is_array($key) || ($key['type'] ?? null) !== 'service_account' || blank($key['client_email'] ?? null) || blank($key['private_key'] ?? null)) {
                return back()->withInput()->withErrors(['drive_service_account' => 'File bukan kunci JSON service account Google (harus berisi type "service_account", client_email, dan private_key).']);
            }
            $values['drive_service_account'] = $json;
        }
        PeriodIntegration::store($period->id, $values, $request->user()->id);
        // Nilai rahasia tidak ikut dicatat
        ActivityLog::record('config_drive', $period);

        return redirect()->route('admin.documents.index')->with('status', 'Koneksi Google Drive disimpan.');
    }

    public function connect(Request $request, DriveOAuth $oauth): RedirectResponse
    {
        if (PeriodIntegration::driveAuth() !== 'oauth' || ! $oauth->configured()) {
            return redirect()->route('admin.documents.index')->withErrors(['drive' => 'Pilih mode OAuth lalu isi Client ID & Client Secret di kartu Koneksi Google Drive terlebih dahulu.']);
        }

        // state acak dicocokkan saat kembali dari Google (cegah CSRF pada callback)
        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($oauth->authorizationUrl($state));
    }

    public function callback(Request $request, DriveOAuth $oauth): RedirectResponse
    {
        $expected = $request->session()->pull(self::STATE_KEY);
        if (! $expected || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect()->route('admin.documents.index')->withErrors(['drive' => 'Sesi menghubungkan Google Drive tidak valid atau kedaluwarsa. Coba lagi.']);
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('admin.documents.index')->withErrors(['drive' => 'Menghubungkan Google Drive dibatalkan.']);
        }

        try {
            $email = $oauth->connect((string) $request->query('code'));
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('admin.documents.index')->withErrors(['drive' => 'Gagal menghubungkan Google Drive: '.Str::limit($e->getMessage(), 300)]);
        }

        ActivityLog::record('drive_connect', null, ['email' => $email]);

        return redirect()->route('admin.documents.index')->with('status', "Google Drive terhubung dengan {$email}.");
    }

    public function destroy(DriveOAuth $oauth): RedirectResponse
    {
        $oauth->disconnect();
        ActivityLog::record('drive_disconnect');

        return redirect()->route('admin.documents.index')->with('status', 'Google Drive diputuskan. Sinkronisasi berikutnya akan gagal sampai akun dihubungkan lagi.');
    }
}
