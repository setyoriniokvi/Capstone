<?php

namespace Tests\Feature;

use App\Models\SupportFile;
use App\Models\Team;
use App\Notifications\SystemNotice;
use App\Services\QrService;
use Illuminate\Http\UploadedFile;
use Tests\DemoTestCase;

/** Fitur lintas peran: pemantauan tim, notifikasi, QR, dan file pendukung. */
class SharedFeaturesTest extends DemoTestCase
{
    public function test_admin_progress_monitoring_searches_and_filters_accepted_teams(): void
    {
        $admin = $this->user('admin@gmail.com');
        $names = fn ($response) => $response->viewData('teams')->getCollection()->pluck('name')->all();

        $all = $this->actingAs($admin)->get(route('admin.monitoring.progress'))->assertOk()
            ->assertSeeText('Topik dosen')->assertSeeText('Topik mandiri')->assertSeeText('Detail tim');
        $this->assertNotContains('Tim Samudra', $names($all));

        $byName = $this->get(route('admin.monitoring.progress', ['q' => 'lintang']));
        $this->assertSame(['Tim Lintang'], $names($byName));

        $lintang = Team::query()->where('name', 'Tim Lintang')->with('members.user')->first();
        $member = $lintang->members->first()->user;
        $this->assertContains('Tim Lintang', $names($this->get(route('admin.monitoring.progress', ['q' => $member->name]))));
        $this->assertContains('Tim Lintang', $names($this->get(route('admin.monitoring.progress', ['q' => 'penjadwalan perawatan']))));

        $byPeminatan = $this->get(route('admin.monitoring.progress', ['peminatan' => $member->specialization]));
        $this->assertContains('Tim Lintang', $names($byPeminatan));
        foreach ($byPeminatan->viewData('teams') as $team) {
            $this->assertTrue($team->members->contains(fn ($m) => $m->user->specialization === $member->specialization));
        }
    }

    public function test_mark_all_notifications_read_in_background(): void
    {
        $user = $this->user('dosen@gmail.com');
        SystemNotice::sendTo([$user], 'Uji', 'Notifikasi uji.');
        $this->assertGreaterThan(0, $user->unreadNotifications()->count());

        // Lonceng memanggil di latar belakang (JSON) → 204 tanpa redirect
        $this->actingAs($user)->postJson(route('notifications.read-all'))->assertNoContent();
        $this->assertSame(0, $user->unreadNotifications()->count());

        // Tanpa JavaScript tetap kembali ke halaman asal
        $this->actingAs($user)->from(route('dosen.dashboard'))->post(route('notifications.read-all'))->assertRedirect(route('dosen.dashboard'));
    }

    public function test_qr_resolution_rules(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $token = $team->activeQrToken()->token;
        $supervisor = $this->user('dosen@gmail.com');

        // Belum login → login dulu (F59)
        $this->get(route('qr.resolve', $token))->assertRedirect(route('login'));

        // Token tak dikenal / format salah (F32)
        $this->actingAs($supervisor)->get(route('qr.resolve', str_repeat('x', 48)))->assertNotFound();

        // Pembimbing pada jendela proposal yang terbuka → langsung ke form (F58)
        $this->actingAs($supervisor)->get(route('qr.resolve', $token))
            ->assertRedirect(route('dosen.assessments.edit', [$team, 'proposal', 'via' => 'qr']));

        // Bukan dosen tim → ditolak walau memegang tautan
        $this->actingAs($this->user('dosen5@gmail.com'))->get(route('qr.resolve', $token))->assertForbidden();

        // Penguji tanpa tahap aktif miliknya
        $this->actingAs($this->user('dosen3@gmail.com'))->get(route('qr.resolve', $token))->assertStatus(409);

        // QR dibuat ulang → yang lama tidak berlaku
        app(QrService::class)->regenerate($team);
        $this->actingAs($supervisor)->get(route('qr.resolve', $token))->assertStatus(410);
    }

    public function test_support_files_are_visible_only_to_chosen_roles(): void
    {
        $admin = $this->user('admin@gmail.com');
        $student = $this->user('mahasiswa@gmail.com');
        $lecturer = $this->user('dosen@gmail.com');
        $upload = fn (array $roles) => ['title' => 'Rubrik dosen', 'category' => 'Panduan', 'visible_to' => $roles,
            'file' => UploadedFile::fake()->create('rubrik.pdf', 50, 'application/pdf')];

        $this->actingAs($admin)->get(route('admin.files.index'))->assertOk()
            ->assertSee('Tambah File')->assertSee('Role akses melihat')->assertSee('Dapat dilihat:')->assertSee('Unduh')->assertSee('Hapus');

        // Role akses wajib dipilih; hanya dosen / mahasiswa
        $this->actingAs($admin)->post(route('admin.files.store'), $upload([]))->assertSessionHasErrors('visible_to');
        $this->actingAs($admin)->post(route('admin.files.store'), $upload(['admin']))->assertSessionHasErrors('visible_to.0');
        $this->actingAs($admin)->post(route('admin.files.store'), $upload(['dosen']))->assertSessionHasNoErrors();
        $file = SupportFile::query()->where('title', 'Rubrik dosen')->firstOrFail();
        $this->assertSame(['dosen'], $file->visible_to);

        // Dosen melihat & mengunduh; mahasiswa tidak melihat di daftar dan ditolak bila membuka tautannya
        $this->actingAs($lecturer)->get(route('files.index'))->assertOk()->assertSee('Rubrik dosen');
        $this->actingAs($lecturer)->get(route('files.download', $file))->assertOk();
        $this->actingAs($student)->get(route('files.index'))->assertOk()->assertDontSee('Rubrik dosen');
        $this->actingAs($student)->get(route('files.download', $file))->assertForbidden();
        $this->actingAs($student)->get(route('files.show', $file))->assertForbidden();
        $this->actingAs($admin)->get(route('files.show', $file))->assertOk();

        // Ubah: role akses dibuka juga untuk mahasiswa (file lama tetap dipakai bila tidak diganti)
        $this->actingAs($admin)->put(route('admin.files.update', $file), ['title' => 'Rubrik bersama', 'category' => 'Panduan', 'visible_to' => []])
            ->assertSessionHasErrors('visible_to');
        $this->actingAs($admin)->put(route('admin.files.update', $file), ['title' => 'Rubrik bersama', 'category' => 'Panduan', 'visible_to' => ['dosen', 'mahasiswa']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Rubrik bersama', 'rubrik.pdf'], [$file->fresh()->title, $file->fresh()->original_name]);
        $this->actingAs($student)->get(route('files.download', $file))->assertOk();

        $this->actingAs($admin)->delete(route('admin.files.destroy', $file))->assertSessionHasNoErrors();
        $this->assertModelMissing($file);
    }
}
