<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\ReminderRule;
use App\Models\Team;
use App\Models\TeamLecturer;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\DemoTestCase;

/** Pengingat penilaian dosen: otomatis, manual, API n8n, dan Fonnte. */
class ReminderTest extends DemoTestCase
{
    public function test_reminder_api_dedupes_and_stops_when_done(): void
    {
        config(['capstone.automation.token' => 'secret']);
        $period = Period::active();
        $period->assessmentWindows()->where('component', 'proposal')->update(['opens_at' => now()->subDays(3), 'due_at' => now()->addHours(24)]);

        $this->postJson('/api/automation/reminders/claim')->assertUnauthorized();

        $first = $this->postJson('/api/automation/reminders/claim', [], ['X-Automation-Token' => 'secret'])->assertOk()->json('data');
        $proposal = collect($first)->where('job_type', 'penilaian')->values();
        // Tim Lintang (pembimbing dsn3) belum dinilai proposal → email + WA
        $this->assertCount(2, $proposal);
        $this->assertStringContainsString('Tim Lintang', $proposal[0]['message']);
        $this->assertNotEmpty($proposal[0]['remaining_text']);

        // Pemeriksaan berikutnya tidak menggandakan (F54)
        $second = $this->postJson('/api/automation/reminders/claim', [], ['X-Automation-Token' => 'secret'])->json('data');
        $this->assertCount(0, collect($second)->where('job_type', 'penilaian'));

        $this->postJson("/api/automation/reminders/{$proposal[0]['id']}/report", ['status' => 'terkirim'], ['X-Automation-Token' => 'secret'])->assertOk();
        $this->postJson("/api/automation/reminders/{$proposal[1]['id']}/report", ['status' => 'gagal', 'error' => 'Fonnte timeout'], ['X-Automation-Token' => 'secret'])->assertOk();

        // Dosen menyelesaikan penilaian → pengingat ulang yang gagal dibatalkan, tidak dikirim (F53)
        $team = Team::query()->where('name', 'Tim Lintang')->first();
        Assessment::create(['team_id' => $team->id, 'assessor_id' => $this->user('dosen3@gmail.com')->id, 'component' => 'proposal', 'assessor_role' => 'pembimbing', 'status' => 'final', 'submitted_at' => now()]);
        $third = $this->postJson('/api/automation/reminders/claim', [], ['X-Automation-Token' => 'secret'])->json('data');
        $this->assertCount(0, collect($third)->where('job_type', 'penilaian'));
        $this->assertSame('dibatalkan', ReminderDispatch::find($proposal[1]['id'])->status);
        $this->assertSame('terkirim', ReminderDispatch::find($proposal[0]['id'])->status);
    }

    public function test_manual_reminder_requires_contact(): void
    {
        config(['capstone.automation.sender' => 'n8n']);
        $admin = User::query()->where('role', 'admin')->first();
        $dsn4 = $this->user('dosen4@gmail.com'); // tanpa nomor WA
        $team = Team::query()->where('name', 'Tim Bentala')->first();
        TeamLecturer::create(['team_id' => $team->id, 'lecturer_id' => $dsn4->id, 'role' => 'penguji', 'source' => 'admin']);

        $this->actingAs($admin)->post(route('admin.monitoring.remind'), ['lecturer_ids' => [$dsn4->id], 'channels' => ['email', 'whatsapp']])->assertSessionHasNoErrors();
        $this->assertSame('antre', ReminderDispatch::query()->where('lecturer_id', $dsn4->id)->where('channel', 'email')->value('status'));
        $this->assertSame('gagal', ReminderDispatch::query()->where('lecturer_id', $dsn4->id)->where('channel', 'whatsapp')->value('status'));
    }

    public function test_reminders_sent_directly_via_fonnte_whatsapp(): void
    {
        config(['capstone.automation.sender' => 'app']);
        $this->integrations(['fonnte_token' => 'token-fonnte']);
        Mail::fake();
        $fonnteDown = false;
        Http::fake(['api.fonnte.com/send' => function () use (&$fonnteDown) {
            return Http::response($fonnteDown
                ? ['status' => false, 'reason' => 'invalid token']
                : ['status' => true, 'detail' => 'success! message in queue']);
        }]);
        $admin = User::query()->where('role', 'admin')->first();
        $dsn4 = $this->user('dosen4@gmail.com');
        $dsn4->forceFill(['phone' => '0812-3456-7890'])->save();
        $team = Team::query()->where('name', 'Tim Bentala')->first();
        TeamLecturer::create(['team_id' => $team->id, 'lecturer_id' => $dsn4->id, 'role' => 'penguji', 'source' => 'admin']);

        // Reminder manual langsung terkirim: WhatsApp lewat Fonnte (token di header Authorization, nomor 62…), email lewat SMTP
        $this->actingAs($admin)->post(route('admin.monitoring.remind'), ['lecturer_ids' => [$dsn4->id], 'channels' => ['email', 'whatsapp']])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($status) => str_contains($status, 'pengingat terkirim'));
        $manual = ReminderDispatch::query()->where('lecturer_id', $dsn4->id)->where('trigger', 'manual')->get();
        $this->assertSame(['email', 'whatsapp'], $manual->pluck('channel')->unique()->sort()->values()->all());
        $this->assertSame(['terkirim'], $manual->pluck('status')->unique()->values()->all());
        Http::assertSent(fn ($request) => $request->url() === 'https://api.fonnte.com/send'
            && $request->header('Authorization') === ['token-fonnte'] && $request['target'] === '6281234567890'
            && str_contains($request['message'], 'Tim Bentala'));

        // Uji Reminder: WhatsApp dan/atau email (minimal salah satu), pesan wajib; alasan gagal dari Fonnte ditampilkan
        $uji = fn (array $data) => $this->actingAs($admin)->post(route('admin.reminders.test'), $data + ['_form' => 'uji']);
        $uji(['test_message' => 'Halo'])->assertSessionHasErrors(['test_phone', 'test_email']);
        $uji(['test_phone' => '081234567890'])->assertSessionHasErrors('test_message');
        $uji(['test_phone' => '081234567890', 'test_message' => 'Uji WA'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Pesan uji terkirim ke WhatsApp 6281234567890.');
        Http::assertSent(fn ($request) => $request['target'] === '6281234567890' && $request['message'] === 'Uji WA');
        $uji(['test_email' => 'uji@gmail.com', 'test_message' => 'Uji email'])->assertSessionHas('status', 'Pesan uji terkirim ke email uji@gmail.com.');
        $uji(['test_phone' => '0812 3456 7890', 'test_email' => 'uji@gmail.com', 'test_message' => 'Uji keduanya'])
            ->assertSessionHas('status', 'Pesan uji terkirim ke WhatsApp 6281234567890 dan email uji@gmail.com.');
        $fonnteDown = true;
        $uji(['test_phone' => '081234567890', 'test_message' => 'Uji WA'])->assertSessionHasErrors(['test_phone' => 'Fonnte: invalid token']);
        $fonnteDown = false;
        $uji(['test_phone' => 'bukan nomor', 'test_message' => 'Uji'])->assertSessionHasErrors('test_phone');

        // Tanpa token: kanal WhatsApp gagal dengan alasan jelas, email tetap terkirim
        $this->integrations(['fonnte_token' => null]);
        ReminderDispatch::query()->delete();
        $this->actingAs($admin)->post(route('admin.monitoring.remind'), ['lecturer_ids' => [$dsn4->id], 'channels' => ['whatsapp']]);
        $this->assertSame('Token Fonnte belum diisi di menu Konfigurasi.', ReminderDispatch::query()->where('channel', 'whatsapp')->value('last_error'));
        $this->artisan('capstone:send-reminders')->assertSuccessful();
    }

    public function test_admin_manages_automatic_reminders_with_custom_message(): void
    {
        config(['capstone.automation.sender' => 'app']);
        $this->integrations(['fonnte_token' => 'token-fonnte']);
        Mail::fake();
        Http::fake(['api.fonnte.com/send' => Http::response(['status' => true])]);
        $admin = User::query()->where('role', 'admin')->first();
        ReminderRule::query()->delete();

        // Halaman Reminder Otomatis: kartu Pengiriman Reminder dengan Tambah, Kirim Manual Reminder, Uji Reminder
        $this->actingAs($admin)->get(route('admin.reminders.index'))->assertOk()
            ->assertSee('Pengiriman Reminder')->assertSee('Kirim Manual Reminder')->assertSee('Uji Reminder')->assertSee('Belum ada reminder otomatis')
            ->assertSee('Penilaian Proposal')->assertSee('Penilaian Sidang Capstone (Penguji)')->assertSee('Approval log bimbingan');

        // Tambah: wajib semua; jenis deadline penilaian per bentuk penilaian
        $base = ['_form' => 'tambah', 'deadline' => 'penilaian:proposal', 'hours_before' => 24, 'channels' => ['whatsapp'],
            'message' => "Halo {nama_dosen}, mohon nilai proposal:\n{daftar_tim}\nSebelum {deadline}."];
        $this->actingAs($admin)->post(route('admin.reminders.store'), ['_form' => 'tambah'])
            ->assertSessionHasErrors(['deadline']);
        $this->actingAs($admin)->post(route('admin.reminders.store'), ['message' => ''] + $base)->assertSessionHasErrors('message');
        $this->actingAs($admin)->post(route('admin.reminders.store'), ['channels' => []] + $base)->assertSessionHasErrors('channels');
        $this->actingAs($admin)->post(route('admin.reminders.store'), ['deadline' => 'penilaian:peer_review'] + $base)->assertSessionHasErrors('deadline');
        $this->actingAs($admin)->post(route('admin.reminders.store'), $base)->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.reminders.store'), $base)->assertSessionHasErrors('hours_before');
        $rule = ReminderRule::query()->sole();
        $this->assertSame(['penilaian', 'proposal', 24, ['whatsapp'], true], [$rule->job_type, $rule->component, $rule->hours_before, $rule->channels, $rule->is_active]);
        $this->actingAs($admin)->get(route('admin.reminders.index'))->assertSee('24 jam sebelum deadline')->assertSee('Halo {nama_dosen}');

        // Ubah, nonaktifkan / aktifkan
        $this->actingAs($admin)->put(route('admin.reminders.update', $rule), ['_form' => 'ubah-'.$rule->id, 'hours_before' => 30] + $base)->assertSessionHasNoErrors();
        $this->assertSame(30, $rule->fresh()->hours_before);
        $this->actingAs($admin)->patch(route('admin.reminders.toggle', $rule));
        $this->assertFalse($rule->fresh()->is_active);
        $this->actingAs($admin)->patch(route('admin.reminders.toggle', $rule));
        $this->assertTrue($rule->fresh()->is_active);

        // Reminder aktif terkirim otomatis dengan pesan tulisan admin, hanya untuk bentuk penilaian yang dipilih
        $period = Period::active();
        $period->assessmentWindows()->update(['opens_at' => now()->subDays(3), 'due_at' => now()->addHours(20)]);
        $this->artisan('capstone:send-reminders')->assertSuccessful();
        $sent = ReminderDispatch::query()->where('trigger', 'otomatis')->get();
        $this->assertNotEmpty($sent);
        $this->assertTrue($sent->every(fn ($d) => $d->channel === 'whatsapp' && str_contains($d->job_ref, ':proposal:')));
        $first = $sent->first();
        $this->assertStringStartsWith("Halo {$first->lecturer->name}, mohon nilai proposal:\n• ", $first->payload['message']);
        Http::assertSent(fn ($request) => str_starts_with($request['message'], 'Halo '));
        // Sudah terkirim → tidak dikirim ulang pada pemeriksaan berikutnya
        $this->artisan('capstone:send-reminders')->assertSuccessful();
        $this->assertSame($sent->count(), ReminderDispatch::query()->where('trigger', 'otomatis')->count());

        // Kirim Manual Reminder ke semua dosen yang belum lengkap menilai
        $this->actingAs($admin)->post(route('admin.reminders.manual'))->assertSessionHas('status', fn ($status) => str_starts_with($status, 'Reminder manual untuk'));
        $this->assertTrue(ReminderDispatch::query()->where('trigger', 'manual')->exists());

        // Hapus
        $this->actingAs($admin)->delete(route('admin.reminders.destroy', $rule))->assertSessionHasNoErrors();
        $this->assertModelMissing($rule);
    }
}
