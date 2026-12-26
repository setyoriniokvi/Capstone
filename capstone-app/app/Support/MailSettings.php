<?php

namespace App\Support;

use App\Models\IntegrationSetting;

/**
 * SMTP aplikasi (Kelola Periode → Konfigurasi → Email). Dipanggil tepat sebelum mengirim email: bila host SMTP diisi,
 * mailer "smtp" & alamat pengirim memakai nilai tersebut; bila tidak, kembali ke MAIL_* dari .env. Mailer dibuat
 * ulang (purge) agar perubahan langsung berlaku dalam proses yang sama (request, job antrean, scheduler).
 */
final class MailSettings
{
    public static function apply(): void
    {
        // Nilai bawaan dari .env, dicatat sekali per instance aplikasi (sebelum ditimpa konfigurasi)
        if (! app()->bound('mail.env-defaults')) {
            app()->instance('mail.env-defaults', ['default' => config('mail.default'), 'smtp' => (array) config('mail.mailers.smtp'), 'from' => (array) config('mail.from')]);
        }
        $env = app('mail.env-defaults');
        // Dibaca langsung (bukan nilai yang diingat selama request) agar job antrean yang lama berjalan ikut nilai terbaru
        $config = IntegrationSetting::query()->oldest('id')->first();

        if ($config?->hasMail()) {
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp' => array_merge($env['smtp'], [
                    'transport' => 'smtp',
                    'host' => $config->mail_host,
                    'port' => $config->mail_port ?: 587,
                    'scheme' => $config->mail_scheme ?: null,
                    'username' => $config->mail_username,
                    'password' => $config->mail_password,
                ]),
                'mail.from' => [
                    'address' => $config->mail_from_address ?: $env['from']['address'] ?? null,
                    'name' => $config->mail_from_name ?: $env['from']['name'] ?? config('app.name'),
                ],
            ]);
        } else {
            config(['mail.default' => $env['default'], 'mail.mailers.smtp' => $env['smtp'], 'mail.from' => $env['from']]);
        }

        $manager = app('mail.manager');
        $manager->purge('smtp');
        $manager->purge(config('mail.default'));
    }
}
