<?php

namespace App\Models;

use App\Support\PeriodContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kredensial layanan luar per periode: token Fonnte + nomor WhatsApp pengirim (menu Konfigurasi), client ID & secret
 * OAuth Google Drive (kartu Koneksi Google Drive di menu Konfigurasi), dan SMTP email (kartu Email; kosong = MAIL_* .env).
 * Token, secret & password terenkripsi (APP_KEY).
 * Tiap periode berdiri sendiri: isian kosong = periode itu memang tanpa nilai (tidak ada cadangan .env).
 * Nilai .env hanya disalin sekali ke periode yang sudah ada (migrasi copy_env_integrations_to_periods).
 */
class PeriodIntegration extends Model
{
    protected $fillable = ['period_id', 'fonnte_token', 'wa_sender', 'drive_auth', 'drive_client_id', 'drive_client_secret', 'drive_service_account',
        'mail_host', 'mail_port', 'mail_scheme', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name', 'updated_by'];

    protected $hidden = ['fonnte_token', 'drive_client_secret', 'drive_service_account', 'mail_password'];

    /** Enkripsi koneksi SMTP: kosong = otomatis (port 465 → SSL, lainnya STARTTLS bila tersedia). */
    public const MAIL_SCHEMES = ['' => 'Otomatis (sesuai port)', 'smtps' => 'SSL (port 465)', 'smtp' => 'STARTTLS / tanpa SSL (port 587 / 25)'];

    protected function casts(): array
    {
        return ['fonnte_token' => 'encrypted', 'drive_client_secret' => 'encrypted', 'drive_service_account' => 'encrypted',
            'mail_password' => 'encrypted', 'mail_port' => 'integer'];
    }

    /** Periode ini memakai SMTP sendiri (host diisi di menu Konfigurasi); selain itu MAIL_* dari .env. */
    public function hasMail(): bool
    {
        return filled($this->mail_host);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    /** Konfigurasi periode konteks (Dashboard Periode / periode dokumen / periode reminder); null bila belum diisi. */
    public static function current(): ?self
    {
        $id = PeriodContext::id();
        if (! $id) {
            return null;
        }
        $key = 'period.integration.'.$id;
        // scoped: diingat selama satu request / satu job antrean, lalu dibaca ulang (nilai baru dari admin ikut terpakai)
        if (! app()->bound($key)) {
            app()->scoped($key, fn () => self::query()->where('period_id', $id)->first() ?? false);
        }

        return app($key) ?: null;
    }

    /** Simpan sebagian kolom untuk satu periode (baris dibuat bila belum ada). */
    public static function store(int $periodId, array $values, int $userId): void
    {
        $config = self::query()->firstOrNew(['period_id' => $periodId]);
        $config->fill($values + ['updated_by' => $userId])->save();
        self::forget($periodId);
    }

    /** Lupakan nilai yang diingat selama request (setelah disimpan). */
    public static function forget(int $periodId): void
    {
        app()->forgetInstance('period.integration.'.$periodId);
    }

    public static function fonnteToken(): ?string
    {
        return self::current()?->fonnte_token ?: null;
    }

    public static function waSender(): ?string
    {
        return self::current()?->wa_sender ?: null;
    }

    /** Mode Google Drive periode ini; belum dipilih = OAuth. */
    public const DRIVE_AUTHS = ['oauth' => 'OAuth (akun Google admin)', 'service_account' => 'Service account'];

    public static function driveAuth(): string
    {
        $auth = self::current()?->drive_auth;

        return array_key_exists((string) $auth, self::DRIVE_AUTHS) ? $auth : 'oauth';
    }

    /** Isi file JSON service account periode ini (terdekripsi), null bila belum diunggah. */
    public static function driveServiceAccount(): ?array
    {
        $json = self::current()?->drive_service_account;

        return $json ? json_decode($json, true) : null;
    }

    public static function driveClientId(): ?string
    {
        return self::current()?->drive_client_id ?: null;
    }

    public static function driveClientSecret(): ?string
    {
        return self::current()?->drive_client_secret ?: null;
    }
}
