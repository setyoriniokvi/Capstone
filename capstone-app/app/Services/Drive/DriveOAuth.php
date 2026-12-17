<?php

namespace App\Services\Drive;

use App\Models\PeriodIntegration;
use App\Support\PeriodContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * F33–F41 — mode OAuth Google Drive (GOOGLE_DRIVE_AUTH=oauth): admin menghubungkan akun Google-nya sendiri
 * (persetujuan di halaman Google, aplikasi tidak pernah melihat password). Refresh token disimpan terenkripsi
 * (APP_KEY) per periode di storage/app/private/google-drive-oauth-{periode}.json — di luar git — lalu dipakai untuk
 * meminta access token.
 */
class DriveOAuth
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    // Akses penuh Drive diperlukan karena folder tujuan dibuat admin sendiri (bukan oleh aplikasi); email untuk menampilkan akun terhubung.
    private const SCOPES = ['openid', 'email', 'https://www.googleapis.com/auth/drive'];

    /** Setiap periode menghubungkan akun Google-nya sendiri (periode konteks: Dashboard Periode / periode dokumen). */
    private function file(): string
    {
        return 'google-drive-oauth-'.(PeriodContext::id() ?? 'umum').'.json';
    }

    private function cacheKey(): string
    {
        return 'gdrive.oauth.access_token.'.(PeriodContext::id() ?? 'umum');
    }

    /** Client ID & secret OAuth sudah diisi (kartu Koneksi Google Drive, per periode). */
    public function configured(): bool
    {
        return filled(PeriodIntegration::driveClientId()) && filled(PeriodIntegration::driveClientSecret());
    }

    public function redirectUri(): string
    {
        return config('capstone.drive.oauth.redirect_uri') ?: route('admin.drive.callback');
    }

    /** URL halaman persetujuan Google. access_type=offline + prompt=consent agar Google selalu memberi refresh token. */
    public function authorizationUrl(string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => PeriodIntegration::driveClientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', self::SCOPES),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    /** Tukar kode dari Google dengan token, lalu simpan refresh token. @return string email akun yang terhubung */
    public function connect(string $code): string
    {
        $json = Http::asForm()->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => PeriodIntegration::driveClientId(),
            'client_secret' => PeriodIntegration::driveClientSecret(),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ])->throw()->json();

        if (empty($json['refresh_token'])) {
            throw new RuntimeException('Google tidak mengirim refresh token. Cabut akses aplikasi di myaccount.google.com/permissions lalu hubungkan ulang.');
        }
        if (! str_contains($json['scope'] ?? '', 'auth/drive')) {
            throw new RuntimeException('Akses Google Drive tidak diberikan. Centang izin Google Drive saat menghubungkan akun.');
        }

        $email = $this->emailFrom($json['id_token'] ?? null);
        $this->write(['refresh_token' => $json['refresh_token'], 'email' => $email, 'connected_at' => now()->toIso8601String()]);
        Cache::put($this->cacheKey(), $json['access_token'], max(60, (int) ($json['expires_in'] ?? 3600) - 120));

        return $email ?? 'akun Google';
    }

    /**
     * expired_at terisi bila Google menolak refresh token (invalid_grant: dicabut, password akun diganti, atau
     * kedaluwarsa — aplikasi OAuth berstatus "Testing" di Google Cloud hanya memberi refresh token 7 hari).
     *
     * @return array{email: ?string, connected_at: ?Carbon, expired_at: ?Carbon}|null
     */
    public function status(): ?array
    {
        $data = $this->read();

        return $data ? [
            'email' => $data['email'] ?? null,
            'connected_at' => isset($data['connected_at']) ? Carbon::parse($data['connected_at']) : null,
            'expired_at' => isset($data['expired_at']) ? Carbon::parse($data['expired_at']) : null,
        ] : null;
    }

    /** Access token dari refresh token (di-cache sampai mendekati kedaluwarsa). */
    public function accessToken(): string
    {
        if ($token = Cache::get($this->cacheKey())) {
            return $token;
        }

        $refresh = $this->read()['refresh_token'] ?? throw new RuntimeException('Akun Google Drive belum dihubungkan. Hubungkan di menu Konfigurasi.');
        $response = Http::asForm()->post(self::TOKEN_URL, [
            'refresh_token' => $refresh,
            'client_id' => PeriodIntegration::driveClientId(),
            'client_secret' => PeriodIntegration::driveClientSecret(),
            'grant_type' => 'refresh_token',
        ]);
        if ($response->json('error') === 'invalid_grant') {
            // Ditandai agar kartu Koneksi Google Drive menampilkan "kedaluwarsa" (bukan tetap tampak terhubung).
            // Menghubungkan ulang menulis data baru tanpa tanda ini.
            $data = $this->read() ?? [];
            if (! isset($data['expired_at'])) {
                $this->write($data + ['expired_at' => now()->toIso8601String()]);
            }
            throw new RuntimeException('Koneksi Google Drive kedaluwarsa atau dicabut. Hubungkan ulang akun di menu Konfigurasi.');
        }

        $json = $response->throw()->json();
        Cache::put($this->cacheKey(), $json['access_token'], max(60, (int) ($json['expires_in'] ?? 3600) - 120));

        return $json['access_token'];
    }

    /** Putuskan: cabut token di Google (bila bisa) dan hapus token tersimpan. */
    public function disconnect(): void
    {
        if ($refresh = $this->read()['refresh_token'] ?? null) {
            try {
                Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $refresh]);
            } catch (Throwable) {
                // Token tetap dihapus dari aplikasi walau pencabutan di Google gagal.
            }
        }
        Storage::disk('local')->delete($this->file());
        Cache::forget($this->cacheKey());
    }

    /** Email dari id_token (diterima langsung dari endpoint token Google lewat HTTPS, jadi cukup dibaca payload-nya). */
    private function emailFrom(?string $idToken): ?string
    {
        $payload = $idToken ? explode('.', $idToken)[1] ?? null : null;
        $claims = $payload ? json_decode(base64_decode(strtr($payload, '-_', '+/')), true) : null;

        return $claims['email'] ?? null;
    }

    private function read(): ?array
    {
        if (! Storage::disk('local')->exists($this->file())) {
            return null;
        }
        try {
            return json_decode(Crypt::decryptString(Storage::disk('local')->get($this->file())), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null; // APP_KEY berganti → token tidak terbaca, perlu dihubungkan ulang
        }
    }

    private function write(array $data): void
    {
        Storage::disk('local')->put($this->file(), Crypt::encryptString(json_encode($data)));
    }
}
