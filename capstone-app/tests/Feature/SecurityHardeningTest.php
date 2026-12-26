<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Audit keamanan produksi: pencabutan akses perangkat lain saat password berubah, dan batas percobaan login per akun. */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
    }

    /** Login dengan "ingat saya" lalu kembalikan nama & nilai cookie recaller (perangkat lain). */
    private function rememberCookieFor(string $email): array
    {
        $response = $this->post(route('login.attempt'), ['email' => $email, 'password' => 'password', 'remember' => '1']);
        $name = Auth::guard('web')->getRecallerName();
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $name);
        $this->assertNotNull($cookie);
        $this->resetAuth();

        return [$name, $cookie->getValue()];
    }

    private function resetAuth(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
    }

    public function test_changing_own_password_revokes_remember_cookie_and_other_sessions(): void
    {
        $lecturer = User::query()->where('email', 'dosen@gmail.com')->firstOrFail();
        [$name, $value] = $this->rememberCookieFor('dosen@gmail.com');

        // Kontrol: cookie berfungsi sebelum password diganti
        $this->withUnencryptedCookie($name, $value)->get(route('dosen.dashboard'))->assertOk();
        $this->resetAuth();

        DB::table('sessions')->insert(['id' => 'perangkat-lain', 'user_id' => $lecturer->id, 'payload' => '', 'last_activity' => time()]);
        $this->actingAs($lecturer->fresh())->put(route('dosen.password.update'), [
            'current_password' => 'password', 'password' => 'passwordBaru9', 'password_confirmation' => 'passwordBaru9',
        ])->assertSessionHasNoErrors();
        $this->resetAuth();

        $this->withUnencryptedCookie($name, $value)->get(route('dosen.dashboard'))->assertRedirect(route('login'));
        $this->assertDatabaseMissing('sessions', ['id' => 'perangkat-lain']);
    }

    public function test_password_reset_by_admin_revokes_the_users_devices_but_not_the_admin(): void
    {
        $student = User::query()->where('email', 'mahasiswa@gmail.com')->firstOrFail();
        $admin = User::query()->where('role', 'admin')->firstOrFail();
        [$name, $value] = $this->rememberCookieFor('mahasiswa@gmail.com');
        DB::table('sessions')->insert([
            ['id' => 'sesi-mahasiswa', 'user_id' => $student->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'sesi-admin', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->actingAs($admin);
        $student->fresh()->update(['password' => 'diaturAdmin1']);
        $this->resetAuth();

        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-mahasiswa']);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-admin']);
        $this->withUnencryptedCookie($name, $value)->get(route('mahasiswa.dashboard'))->assertRedirect(route('login'));
    }

    public function test_other_updates_do_not_revoke_sessions(): void
    {
        $student = User::query()->where('email', 'mahasiswa@gmail.com')->firstOrFail();
        $token = $student->remember_token;
        DB::table('sessions')->insert(['id' => 'sesi-mahasiswa', 'user_id' => $student->id, 'payload' => '', 'last_activity' => time()]);

        $student->update(['phone' => '08123456789']);

        $this->assertDatabaseHas('sessions', ['id' => 'sesi-mahasiswa']);
        $this->assertSame($token, $student->fresh()->remember_token);
    }

    public function test_failed_logins_are_limited_per_account_regardless_of_ip(): void
    {
        foreach (range(1, 10) as $i) {
            // IP berbeda tiap percobaan: batas per IP (throttle:10,1) tidak akan menahan pola ini
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'salah-'.$i])
                ->assertSessionHasErrors('email');
        }

        // Password benar pun ditolak selama akun dikunci sementara
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('Terlalu banyak percobaan', session('errors')->first('email'));

        // Akun lain tidak terpengaruh
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.2'])
            ->post(route('login.attempt'), ['email' => 'mahasiswa@gmail.com', 'password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }

    /** APP_DEBUG=false (production): galat server tidak menampilkan pesan, stack trace, atau path file. */
    public function test_server_errors_do_not_leak_details_when_debug_is_off(): void
    {
        config(['app.debug' => false]);
        Route::middleware('web')->get('/_uji-galat', fn () => throw new \RuntimeException('rahasia-db-password-xyz'));

        $response = $this->get('/_uji-galat');

        $response->assertStatus(500);
        $response->assertDontSee('rahasia-db-password-xyz');
        $response->assertDontSee('vendor', false);
        $response->assertDontSee('SecurityHardeningTest', false);
        $response->assertDontSee(base_path(), false);
    }

    public function test_security_headers_and_hsts_only_on_https_production(): void
    {
        $plain = $this->get(route('login'));
        $plain->assertHeader('Permissions-Policy');
        $plain->assertHeader('X-Content-Type-Options', 'nosniff');
        $plain->assertHeaderMissing('Strict-Transport-Security');
        $this->assertStringNotContainsString('fonts.googleapis.com', $plain->headers->get('Content-Security-Policy'));

        $this->app['env'] = 'production';
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_successful_login_resets_the_failed_counter(): void
    {
        foreach (range(1, 9) as $i) {
            $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'salah']);
        }
        $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'password'])->assertSessionHasNoErrors();
        $this->post('/logout');

        // Penghitung kembali nol: satu kegagalan baru tidak langsung mengunci
        $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'salah']);
        $this->post(route('login.attempt'), ['email' => 'dosen@gmail.com', 'password' => 'password'])->assertSessionHasNoErrors();
    }
}
