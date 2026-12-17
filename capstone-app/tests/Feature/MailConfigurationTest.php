<?php

namespace Tests\Feature;

use App\Models\Period;
use App\Models\PeriodIntegration;
use App\Models\User;
use App\Notifications\LoginCode;
use App\Services\Auth\LoginVerification;
use App\Support\MailSettings;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Email (SMTP, mis. Brevo) diatur admin per periode di menu Konfigurasi; host kosong = MAIL_* dari .env. */
class MailConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
        $this->admin = User::query()->where('role', 'admin')->first();
        $this->period = Period::active();
        config([
            'mail.default' => 'array',
            'mail.mailers.smtp.host' => 'smtp.env.test',
            'mail.mailers.smtp.port' => 2525,
            'mail.from' => ['address' => 'env@example.com', 'name' => 'Env'],
        ]);
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession([Period::WORKSPACE_KEY => $this->period->id]);
    }

    private function brevo(array $override = []): array
    {
        return array_merge([
            'mail_host' => 'smtp-relay.brevo.com', 'mail_port' => 587, 'mail_scheme' => '',
            'mail_username' => 'login@smtp-brevo.com', 'mail_password' => 'xsmtpsib-rahasia',
            'mail_from_address' => 'noreply@sicapsi.com', 'mail_from_name' => 'SICAPSI',
        ], $override);
    }

    public function test_admin_saves_smtp_settings_encrypted_and_sees_them_masked(): void
    {
        $this->asAdmin()->get(route('admin.config.index'))->assertOk()
            ->assertSeeInOrder(['WhatsApp (Fonnte)', 'Email (SMTP)', 'Koneksi Google Drive'])->assertSee('Memakai pengaturan server');

        $this->asAdmin()->put(route('admin.config.mail'), $this->brevo())->assertSessionHasNoErrors()->assertRedirect(route('admin.config.index'));

        $raw = DB::table('period_integrations')->where('period_id', $this->period->id)->first();
        $this->assertSame('smtp-relay.brevo.com', $raw->mail_host);
        $this->assertSame(587, (int) $raw->mail_port);
        $this->assertNotSame('xsmtpsib-rahasia', $raw->mail_password); // terenkripsi
        $this->assertSame('xsmtpsib-rahasia', PeriodIntegration::query()->where('period_id', $this->period->id)->first()->mail_password);
        $this->assertDatabaseHas('activity_logs', ['action' => 'config_mail']);
        $this->assertStringNotContainsString('xsmtpsib-rahasia', (string) DB::table('activity_logs')->where('action', 'config_mail')->value('meta'));

        $this->asAdmin()->get(route('admin.config.index'))->assertSee('Dipakai periode ini')
            ->assertSee('id="mail_password"', false)->assertSee('value="smtp-relay.brevo.com"', false);
    }

    public function test_validation_requires_port_and_sender_when_host_is_filled(): void
    {
        $this->asAdmin()->put(route('admin.config.mail'), $this->brevo(['mail_port' => '', 'mail_from_address' => '']))
            ->assertSessionHasErrors(['mail_port', 'mail_from_address']);
        $this->asAdmin()->put(route('admin.config.mail'), $this->brevo(['mail_port' => 70000, 'mail_scheme' => 'tls', 'mail_host' => 'smtp brevo']))
            ->assertSessionHasErrors(['mail_port', 'mail_scheme', 'mail_host']);
        $this->assertDatabaseMissing('period_integrations', ['mail_host' => 'smtp-relay.brevo.com']);
    }

    public function test_apply_switches_mailer_to_period_smtp_and_back_to_env(): void
    {
        $this->asAdmin()->put(route('admin.config.mail'), $this->brevo(['mail_scheme' => 'smtps', 'mail_port' => 465]))->assertSessionHasNoErrors();

        MailSettings::apply($this->period);
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp-relay.brevo.com', config('mail.mailers.smtp.host'));
        $this->assertSame(465, config('mail.mailers.smtp.port'));
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame('xsmtpsib-rahasia', config('mail.mailers.smtp.password'));
        $this->assertSame(['address' => 'noreply@sicapsi.com', 'name' => 'SICAPSI'], config('mail.from'));

        // Host dikosongkan = semua kolom email dihapus, kembali ke .env
        $this->asAdmin()->put(route('admin.config.mail'), ['mail_host' => ''])->assertSessionHasNoErrors();
        $this->assertNull(PeriodIntegration::query()->where('period_id', $this->period->id)->first()->mail_password);
        MailSettings::apply($this->period);
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('smtp.env.test', config('mail.mailers.smtp.host'));
        $this->assertSame('env@example.com', config('mail.from.address'));
    }

    public function test_login_code_is_sent_with_the_students_period_smtp(): void
    {
        $this->asAdmin()->put(route('admin.config.mail'), $this->brevo())->assertSessionHasNoErrors();
        $student = User::query()->where('role', 'mahasiswa')->whereHas('periods', fn ($q) => $q->where('periods.id', $this->period->id))->first()
            ?? tap(User::query()->where('role', 'mahasiswa')->first(), fn (User $u) => $u->joinPeriod($this->period, true));
        $this->assertNotNull($student);

        Notification::fake(); // tanpa koneksi SMTP sungguhan; yang dicek: mailer yang disiapkan sebelum kode dikirim
        app(LoginVerification::class)->issue($student);
        Notification::assertSentTo($student, LoginCode::class);
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp-relay.brevo.com', config('mail.mailers.smtp.host'));
        $this->assertSame('noreply@sicapsi.com', config('mail.from.address'));
    }
}
