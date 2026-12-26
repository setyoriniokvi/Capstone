<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAdminPeriod;
use App\Models\ActivityLog;
use App\Models\Period;
use App\Models\User;
use App\Services\Auth\LoginVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * F1 — login dengan email + password. Akun dibuat admin (impor / input manual) atau lewat
 * registrasi tim mahasiswa (F21); peran diambil dari data akun. Dosen & mahasiswa memasukkan kode OTP dari email
 * setelah password benar (kecuali perangkat sudah diingat); admin langsung masuk.
 */
class LoginController extends Controller
{
    /** Batas percobaan gagal per akun (email), terlepas dari IP: menahan tebakan password dari banyak alamat IP. */
    private const MAX_FAILED_PER_ACCOUNT = 10;

    private const LOCKOUT_SECONDS = 900;

    /** Kunci sesi akun yang sudah lolos password dan menunggu kode OTP. */
    private const PENDING = 'login.pending';

    /** Batas waktu menyelesaikan OTP sejak password benar (detik). */
    private const PENDING_SECONDS = 1800;

    /** Jeda minimum antar permintaan kode baru (detik). */
    private const RESEND_SECONDS = 60;

    public function __construct(private LoginVerification $verification) {}

    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $email = Str::lower($credentials['email']);
        $throttleKey = 'login-account:'.$email;
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_FAILED_PER_ACCOUNT)) {
            $minutes = (int) ceil(RateLimiter::availableIn($throttleKey) / 60);

            return $this->rejected("Terlalu banyak percobaan masuk gagal untuk akun ini. Coba lagi dalam {$minutes} menit.");
        }

        $user = User::query()->where('email', $email)->first();
        // Akun anggota yang dibuat ketua belum punya password sampai tim diterima admin (tautan atur password).
        if ($user?->isStudent() && $user->awaitingActivation()) {
            return $this->rejected('Akun Anda belum memiliki password. Atur password lewat tautan di email yang dikirim saat tim Anda diterima admin.');
        }
        if (! $user || ! $user->password || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);

            return $this->rejected('Email atau password salah.');
        }
        if (! $user->is_active) {
            return $this->rejected('Akun Anda dinonaktifkan. Hubungi admin Capstone.');
        }
        // Admin prodi: satu akun dapat dipakai beberapa periode; tanpa periode tidak ada yang dapat dikelola.
        $adminPeriod = $user->isProdiAdmin() ? EnsureAdminPeriod::defaultPeriodFor($user) : null;
        if ($user->isProdiAdmin() && ! $adminPeriod) {
            return $this->rejected('Akun admin prodi ini belum ditautkan ke periode mana pun. Hubungi admin fakultas.');
        }
        RateLimiter::clear($throttleKey);

        return $this->verification->required($user) && ! $this->verification->trusted($request, $user)
            ? $this->startVerification($request, $user)
            : $this->complete($request, $user, $request->boolean('remember'), $adminPeriod);
    }

    private function rejected(string $message): RedirectResponse
    {
        return back()->withErrors(['email' => $message])->onlyInput('email');
    }

    /** Verifikasi dua langkah dosen & mahasiswa: password benar → kode OTP ke email, kecuali perangkat ini diingat. */
    private function startVerification(Request $request, User $user): RedirectResponse
    {
        try {
            $this->verification->issue($user);
        } catch (Throwable $e) {
            report($e);

            return $this->rejected('Kode verifikasi gagal dikirim ke email Anda. Coba lagi beberapa saat lagi atau hubungi admin Capstone.');
        }
        $request->session()->put(self::PENDING, ['user_id' => $user->id, 'remember' => $request->boolean('remember'), 'at' => now()->timestamp]);

        return redirect()->route('login.otp');
    }

    /** Halaman isi kode OTP (setelah password benar). */
    public function showOtp(Request $request): View|RedirectResponse
    {
        if (! $user = $this->pendingUser($request)) {
            return $this->verificationExpired();
        }

        return view('auth.login-otp', [
            'email' => $user->email,
            'minutes' => LoginVerification::CODE_MINUTES,
            'trustDays' => LoginVerification::TRUST_DAYS,
        ]);
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        if (! $user = $this->pendingUser($request)) {
            return $this->verificationExpired();
        }
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/']], ['code.regex' => 'Kode terdiri dari 6 angka.', 'code.required' => 'Masukkan kode dari email.']);

        if ($error = $this->verification->verify($user, $data['code'])) {
            ActivityLog::create(['user_id' => $user->id, 'action' => 'login.otp_gagal']);

            return back()->withErrors(['code' => $error]);
        }

        $remember = (bool) $request->session()->pull(self::PENDING)['remember'];
        $cookie = $request->boolean('trust_device') ? $this->verification->trust($request, $user) : null;
        $response = $this->complete($request, $user, $remember, null);

        return $cookie ? $response->withCookie($cookie) : $response;
    }

    public function resendOtp(Request $request): RedirectResponse
    {
        if (! $user = $this->pendingUser($request)) {
            return $this->verificationExpired();
        }
        $issued = $this->verification->issuedAt($user);
        if ($issued && $issued->diffInSeconds(now()) < self::RESEND_SECONDS) {
            $wait = self::RESEND_SECONDS - (int) $issued->diffInSeconds(now());

            return back()->withErrors(['code' => "Tunggu {$wait} detik sebelum meminta kode baru."]);
        }

        try {
            $this->verification->issue($user);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['code' => 'Kode verifikasi gagal dikirim. Coba lagi beberapa saat lagi atau hubungi admin Capstone.']);
        }

        return back()->with('status', 'Kode baru sudah dikirim ke email Anda.');
    }

    private function verificationExpired(): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['email' => 'Sesi verifikasi berakhir. Silakan masuk lagi.']);
    }

    /** Akun yang sedang menunggu OTP di sesi ini (password sudah benar), atau null bila tidak ada / kedaluwarsa. */
    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || now()->timestamp - ($pending['at'] ?? 0) > self::PENDING_SECONDS) {
            $request->session()->forget(self::PENDING);

            return null;
        }
        $user = User::query()->find($pending['user_id'] ?? null);
        if (! $user || ! $user->is_active) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return $user;
    }

    /** Selesaikan login (setelah password, dan OTP bila wajib). */
    private function complete(Request $request, User $user, bool $remember, ?Period $adminPeriod): RedirectResponse
    {
        $user->forceFill(['last_login_at' => now()])->save();

        // Setiap perangkat punya sesinya sendiri, jadi satu akun dapat dipakai di beberapa perangkat sekaligus.
        Auth::login($user, remember: $remember);
        $request->session()->regenerate();
        if ($adminPeriod) {
            session([Period::WORKSPACE_KEY => $adminPeriod->id]);
        }
        ActivityLog::record('login');

        // F59 — kembali ke halaman yang dituju (mis. halaman penilaian dari QR).
        return redirect()->intended(route($user->homeRoute()));
    }

    public function logout(Request $request): RedirectResponse
    {
        // Hanya perangkat ini: token "ingat saya" tidak diganti sehingga perangkat lain dengan akun yang sama tetap masuk.
        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
