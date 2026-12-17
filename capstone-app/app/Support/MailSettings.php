<?php

namespace App\Support;

use App\Models\Period;
use App\Models\PeriodIntegration;
use App\Models\User;

/**
 * SMTP per periode (menu Konfigurasi → Email). Dipanggil tepat sebelum mengirim email: bila periode mengisi host SMTP,
 * mailer "smtp" & alamat pengirim memakai nilai periode itu; bila tidak, kembali ke MAIL_* dari .env. Mailer dibuat
 * ulang (purge) agar perubahan langsung berlaku dalam proses yang sama (request, job antrean, scheduler).
 */
final class MailSettings
{
    public static function apply(Period|int|null $period = null): void
    {
        // Nilai bawaan dari .env, dicatat sekali per instance aplikasi (sebelum ditimpa periode mana pun)
        if (! app()->bound('mail.env-defaults')) {
            app()->instance('mail.env-defaults', ['default' => config('mail.default'), 'smtp' => (array) config('mail.mailers.smtp'), 'from' => (array) config('mail.from')]);
        }
        $env = app('mail.env-defaults');
        $id = $period instanceof Period ? $period->id : ($period ?? PeriodContext::id());
        $config = $id ? PeriodIntegration::query()->where('period_id', $id)->first() : null;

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

    /** Untuk email ke pengguna di luar konteks periode (kode OTP login): periode aktif terbaru akun tersebut. */
    public static function applyForUser(User $user): void
    {
        $period = $user->periods()->where('periods.is_active', true)->latest('periods.starts_on')->orderByDesc('periods.id')->first()
            ?? Period::active();
        self::apply($period);
    }
}
