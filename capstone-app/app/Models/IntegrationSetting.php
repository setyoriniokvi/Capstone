<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Kredensial layanan luar untuk seluruh aplikasi (satu baris, bukan per periode), diatur admin fakultas di
 * Kelola Periode → Konfigurasi: token Fonnte + nomor WhatsApp pengirim, SMTP email (kosong = MAIL_* .env), dan
 * Koneksi Google Drive (mode OAuth / service account beserta kredensialnya). Token, secret & password terenkripsi (APP_KEY).
 */
class IntegrationSetting extends Model
{
    protected $fillable = ['fonnte_token', 'wa_sender', 'drive_auth', 'drive_client_id', 'drive_client_secret', 'drive_service_account',
        'mail_host', 'mail_port', 'mail_scheme', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name', 'updated_by'];

    protected $hidden = ['fonnte_token', 'drive_client_secret', 'drive_service_account', 'mail_password'];

    /** Enkripsi koneksi SMTP: kosong = otomatis (port 465 → SSL, lainnya STARTTLS bila tersedia). */
    public const MAIL_SCHEMES = ['' => 'Otomatis (sesuai port)', 'smtps' => 'SSL (port 465)', 'smtp' => 'STARTTLS / tanpa SSL (port 587 / 25)'];

    /** Mode Google Drive; belum dipilih = OAuth. */
    public const DRIVE_AUTHS = ['oauth' => 'OAuth (akun Google admin)', 'service_account' => 'Service account'];

    private const CACHE = 'integration.settings';

    protected function casts(): array
    {
        return ['fonnte_token' => 'encrypted', 'drive_client_secret' => 'encrypted', 'drive_service_account' => 'encrypted',
            'mail_password' => 'encrypted', 'mail_port' => 'integer'];
    }

    /** Aplikasi memakai SMTP sendiri (host diisi di menu Konfigurasi); selain itu MAIL_* dari .env. */
    public function hasMail(): bool
    {
        return filled($this->mail_host);
    }

    /** Konfigurasi tersimpan; null bila belum pernah diisi. */
    public static function current(): ?self
    {
        // scoped: diingat selama satu request / satu job antrean, lalu dibaca ulang (nilai baru dari admin ikut terpakai)
        if (! app()->bound(self::CACHE)) {
            app()->scoped(self::CACHE, fn () => self::query()->oldest('id')->first() ?? false);
        }

        return app(self::CACHE) ?: null;
    }

    /** Simpan sebagian kolom (baris dibuat bila belum ada). */
    public static function store(array $values, int $userId): void
    {
        $config = self::current() ?? new self;
        $config->fill($values + ['updated_by' => $userId])->save();
        self::forget();
    }

    /** Lupakan nilai yang diingat selama request (setelah disimpan). */
    public static function forget(): void
    {
        app()->forgetInstance(self::CACHE);
    }

    public static function fonnteToken(): ?string
    {
        return self::current()?->fonnte_token ?: null;
    }

    public static function driveAuth(): string
    {
        $auth = self::current()?->drive_auth;

        return array_key_exists((string) $auth, self::DRIVE_AUTHS) ? $auth : 'oauth';
    }

    /** Isi file JSON service account (terdekripsi), null bila belum diunggah. */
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
