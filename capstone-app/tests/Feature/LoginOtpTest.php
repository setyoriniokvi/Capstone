<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\LoginCode;
use App\Services\Auth\LoginVerification;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Verifikasi dua langkah: OTP email 6 digit (10 menit) untuk dosen & mahasiswa, "ingat perangkat" 30 hari, admin tanpa OTP. */
class LoginOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
        config(['capstone.login_otp' => true]);
        Notification::fake();
    }

    private function sentCode(User $user): string
    {
        $code = null;
        Notification::assertSentTo($user, LoginCode::class, function (LoginCode $n) use (&$code) {
            $code = $n->code;

            return true;
        });

        return $code;
    }

    public function test_lecturer_and_student_need_email_code_and_admin_does_not(): void
    {
        foreach (['dosen@gmail.com' => 'dosen.dashboard', 'mahasiswa@gmail.com' => 'mahasiswa.dashboard'] as $email => $home) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->post(route('login.attempt'), ['email' => $email, 'password' => 'password'])->assertRedirect(route('login.otp'));
            $this->assertGuest();
            $code = $this->sentCode($user);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
            $this->assertNotSame($code, DB::table('login_codes')->where('user_id', $user->id)->value('code_hash')); // hanya hash
            $this->get(route('login.otp'))->assertOk()->assertSee($email)->assertSee('Ingat perangkat ini 30 hari');

            $wrong = $code === '000000' ? '111111' : '000000';
            $this->post(route('login.otp.verify'), ['code' => $wrong])->assertSessionHasErrors('code');
            $this->assertGuest();

            $this->post(route('login.otp.verify'), ['code' => $code])->assertRedirect(route($home));
            $this->assertAuthenticatedAs($user);
            $this->assertDatabaseMissing('login_codes', ['user_id' => $user->id]); // sekali pakai
            $this->post(route('logout'));
        }

        $admin = User::query()->where('email', 'admin@gmail.com')->firstOrFail();
        $this->post(route('login.attempt'), ['email' => 'admin@gmail.com', 'password' => 'password'])->assertRedirect(route('admin.periods.index'));
        $this->assertAuthenticatedAs($admin);
        Notification::assertNotSentTo($admin, LoginCode::class);
    }

    public function test_remembered_device_skips_code_for_thirty_days(): void
    {
        $user = User::query()->where('email', 'dosen@gmail.com')->firstOrFail();
        $this->post(route('login.attempt'), ['email' => $user->email, 'password' => 'password']);
        $response = $this->post(route('login.otp.verify'), ['code' => $this->sentCode($user), 'trust_device' => '1']);
        $cookie = $response->getCookie(LoginVerification::COOKIE, false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $token = explode('|', decrypt($cookie->getValue(), false), 2)[1]; // nilai cookie = prefix|token
        $this->post(route('logout'));

        // Perangkat yang sama: tanpa kode
        Notification::fake();
        $this->withCookie(LoginVerification::COOKIE, $token)
            ->post(route('login.attempt'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('dosen.dashboard'));
        Notification::assertNothingSent();
        $this->post(route('logout'));

        // Token itu tidak berlaku untuk akun lain
        $student = User::query()->where('email', 'mahasiswa@gmail.com')->firstOrFail();
        $this->withCookie(LoginVerification::COOKIE, $token)
            ->post(route('login.attempt'), ['email' => $student->email, 'password' => 'password'])->assertRedirect(route('login.otp'));
        $this->assertGuest();

        // Setelah 30 hari: kode diminta lagi
        $this->flushSession();
        $this->travel(31)->days();
        $this->withCookie(LoginVerification::COOKIE, $token)
            ->post(route('login.attempt'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('login.otp'));
    }

    public function test_code_expires_after_ten_minutes_and_locks_after_five_wrong_tries(): void
    {
        $user = User::query()->where('email', 'mahasiswa@gmail.com')->firstOrFail();
        $this->post(route('login.attempt'), ['email' => $user->email, 'password' => 'password']);
        $code = $this->sentCode($user);
        $this->travel(11)->minutes();
        $this->post(route('login.otp.verify'), ['code' => $code])->assertSessionHasErrors(['code' => 'Kode sudah kedaluwarsa. Klik "Kirim ulang kode" untuk mendapatkan kode baru.']);
        $this->assertGuest();

        // Kirim ulang → kode baru; 5 kali salah → kode benar pun ditolak
        Notification::fake();
        $this->post(route('login.otp.resend'))->assertSessionHas('status');
        $code = $this->sentCode($user);
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < LoginVerification::MAX_ATTEMPTS; $i++) {
            $this->post(route('login.otp.verify'), ['code' => $wrong]);
        }
        $this->post(route('login.otp.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
        // 1 kedaluwarsa + 5 salah + 1 kode benar saat terkunci, semuanya tercatat di log aktivitas
        $this->assertSame(LoginVerification::MAX_ATTEMPTS + 2, DB::table('activity_logs')->where('user_id', $user->id)->where('action', 'login.otp_gagal')->count());

        // Kirim ulang terlalu cepat ditolak
        $this->post(route('login.otp.resend'))->assertSessionHasErrors('code');
    }

    public function test_otp_page_requires_correct_password_first(): void
    {
        $this->get(route('login.otp'))->assertRedirect(route('login'));
        $this->post(route('login.otp.verify'), ['code' => '123456'])->assertRedirect(route('login'));
        $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'salah'])->assertSessionHasErrors('email');
        $this->get(route('login.otp'))->assertRedirect(route('login'));
        Notification::assertNothingSent();
    }

    public function test_failed_email_keeps_user_logged_out(): void
    {
        $this->mock(LoginVerification::class, function ($mock) {
            $mock->shouldReceive('required')->andReturnTrue();
            $mock->shouldReceive('trusted')->andReturnFalse();
            $mock->shouldReceive('issue')->andThrow(new \RuntimeException('SMTP mati'));
        });
        $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Kode verifikasi gagal dikirim ke email Anda. Coba lagi beberapa saat lagi atau hubungi admin Capstone.']);
        $this->assertGuest();
    }

    public function test_otp_only_list_limits_code_to_listed_accounts(): void
    {
        config(['capstone.login_otp_only' => ['mahasiswa@gmail.com']]);

        $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'password'])->assertRedirect(route('dosen.dashboard'));
        $this->post(route('logout'));
        Notification::assertNothingSent();

        $this->post(route('login.attempt'), ['email' => 'mahasiswa@gmail.com', 'password' => 'password'])->assertRedirect(route('login.otp'));
        $this->assertGuest();
        Notification::assertSentTo(User::query()->where('email', 'mahasiswa@gmail.com')->first(), LoginCode::class);
    }
}
