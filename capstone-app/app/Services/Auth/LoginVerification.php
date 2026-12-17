<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\LoginCode;
use App\Support\MailSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Verifikasi dua langkah login dosen & mahasiswa (admin tidak memakai OTP):
 *  - kode 6 digit dikirim ke email akun, berlaku CODE_MINUTES menit, maksimal MAX_ATTEMPTS kali salah;
 *  - "Ingat perangkat ini" menyimpan token acak di cookie (terenkripsi Laravel) selama TRUST_DAYS hari.
 * Kode & token hanya disimpan sebagai HMAC/hash, jadi isi database saja tidak cukup untuk masuk.
 */
class LoginVerification
{
    public const CODE_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const TRUST_DAYS = 30;

    public const COOKIE = 'capstone_perangkat';

    /**
     * Apakah akun ini wajib OTP: dosen & mahasiswa (LOGIN_OTP=false mematikan semuanya untuk pengembangan lokal).
     * Bila LOGIN_OTP_ONLY diisi (mis. saat demo), hanya email di daftar itu yang wajib OTP.
     */
    public function required(User $user): bool
    {
        if (! config('capstone.login_otp') || ! ($user->isLecturer() || $user->isStudent())) {
            return false;
        }
        $only = (array) config('capstone.login_otp_only');

        return $only === [] || in_array(strtolower($user->email), $only, true);
    }

    /** Perangkat ini sudah diingat untuk akun tersebut dan belum kedaluwarsa. */
    public function trusted(Request $request, User $user): bool
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || $token === '') {
            return false;
        }

        $device = DB::table('trusted_devices')->where('token_hash', hash('sha256', $token))
            ->where('user_id', $user->id)->where('expires_at', '>', now())->first();
        if ($device) {
            DB::table('trusted_devices')->where('id', $device->id)->update(['last_used_at' => now()]);
        }

        return (bool) $device;
    }

    /** Buat kode baru (menggantikan kode lama) dan kirim ke email akun. Melempar exception bila email gagal dikirim. */
    public function issue(User $user): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('login_codes')->updateOrInsert(['user_id' => $user->id], [
            'code_hash' => $this->hashCode($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            MailSettings::applyForUser($user); // SMTP periode (menu Konfigurasi → Email), bila diisi
            $user->notifyNow(new LoginCode($code, self::CODE_MINUTES));
        } catch (\Throwable $e) {
            DB::table('login_codes')->where('user_id', $user->id)->delete();
            throw $e;
        }
    }

    /** Waktu kode terakhir dibuat (untuk jeda kirim ulang), atau null. */
    public function issuedAt(User $user): ?Carbon
    {
        $created = DB::table('login_codes')->where('user_id', $user->id)->value('created_at');

        return $created ? Carbon::parse($created) : null;
    }

    /**
     * Cocokkan kode. Mengembalikan null bila benar (kode langsung dihapus: sekali pakai), atau pesan kesalahan.
     */
    public function verify(User $user, string $code): ?string
    {
        return DB::transaction(function () use ($user, $code) {
            $row = DB::table('login_codes')->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $row || Carbon::parse($row->expires_at)->isPast()) {
                return 'Kode sudah kedaluwarsa. Klik "Kirim ulang kode" untuk mendapatkan kode baru.';
            }
            if ($row->attempts >= self::MAX_ATTEMPTS) {
                return 'Terlalu banyak kode salah. Klik "Kirim ulang kode" untuk mendapatkan kode baru.';
            }
            if (! hash_equals($row->code_hash, $this->hashCode(trim($code)))) {
                DB::table('login_codes')->where('id', $row->id)->increment('attempts');
                $left = self::MAX_ATTEMPTS - $row->attempts - 1;

                return $left > 0 ? "Kode salah. Sisa percobaan: {$left}." : 'Kode salah. Klik "Kirim ulang kode" untuk mendapatkan kode baru.';
            }

            DB::table('login_codes')->where('id', $row->id)->delete();

            return null;
        });
    }

    /** Ingat perangkat ini: simpan hash token dan kembalikan cookie yang harus dipasang di response. */
    public function trust(Request $request, User $user): HttpCookie
    {
        $token = Str::random(64);
        DB::table('trusted_devices')->insert([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'ip_address' => $request->ip(),
            'expires_at' => now()->addDays(self::TRUST_DAYS),
            'last_used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('trusted_devices')->where('expires_at', '<=', now())->delete(); // bersihkan yang kedaluwarsa

        return Cookie::make(self::COOKIE, $token, self::TRUST_DAYS * 24 * 60, httpOnly: true, sameSite: 'lax');
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
