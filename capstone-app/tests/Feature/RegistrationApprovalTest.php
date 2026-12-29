<?php

namespace Tests\Feature;

use App\Models\ForbiddenKeyword;
use App\Models\Period;
use App\Models\Team;
use App\Models\Topic;
use App\Models\TopicApplication;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\DemoTestCase;

/** Registrasi tim: pengajuan mahasiswa sampai keputusan admin. */
class RegistrationApprovalTest extends DemoTestCase
{
    public function test_full_registration_and_topic_flow(): void
    {
        $member = User::query()->where('nim', '102022300013')->first(); // s13 — SKS kurang
        $admin = User::query()->where('role', 'admin')->first();

        $other = $this->user('mahasiswa10@gmail.com');
        $other->memberships()->delete();
        $khs = fn () => UploadedFile::fake()->create('khs.pdf', 100, 'application/pdf');
        $course = Period::active()->registrationRule->courses()->firstOrFail();
        $person = fn (User $u, string $region) => [
            'nim' => $u->nim, 'name' => $u->name, 'email' => $u->email, 'specialization' => '', 'sks_passed' => $u->sks_passed,
            'grades' => [$course->id => 'B'], 'origin_region' => $region, 'class_name' => 'SI-47-02', 'khs' => $khs(),
        ];
        // Ketua membuat akun sekaligus mendaftarkan tim di halaman registrasi publik (F21)
        $form = fn (User $mate) => [
            'name' => 'Tim Uji',
            'leader' => [
                'nim' => '1030100', 'name' => 'Ketua Uji', 'email' => 'ketua.uji@student.test', 'specialization' => 'Enterprise Resource Planning',
                'sks_passed' => 125, 'grades' => [$course->id => 'A'], 'origin_region' => 'Kota Bandung', 'class_name' => 'SI-47-01', 'khs' => $khs(),
                'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
            ],
            'members' => [$person($mate, 'Kota Medan')],
        ];

        // F21 — anggota yang tidak memenuhi prasyarat (SKS kurang) ditolak sistem
        $this->post(route('register.store'), $form($member))->assertSessionHasErrors('members.0.sks_passed');
        $this->assertFalse(User::query()->where('nim', '1030100')->exists());

        // KHS anggota wajib
        $incomplete = $form($other);
        unset($incomplete['members'][0]['khs']);
        $this->post(route('register.store'), $incomplete)->assertSessionHasErrors('members.0.khs');

        // Registrasi lengkap langsung diajukan ke admin
        $this->post(route('register.store'), $form($other))->assertSessionHasNoErrors();
        $leader = User::query()->where('nim', '1030100')->sole();
        $team = $leader->teamFor(Period::active());
        $this->assertSame('menunggu', $team->status);
        $this->assertSame($team->id, $other->teamFor(Period::active())?->id);
        $this->assertSame('Kota Medan', $other->fresh()->origin_region);
        $this->assertSame([$course->code => 'B'], $other->fresh()->course_grades);
        $this->assertSame('Enterprise Data Management', $other->fresh()->specialization, 'Peminatan kosong tidak menimpa data admin');
        $this->assertSame(100, $team->screening_score);

        // Sesama anggota dapat melihat KHS anggota lain
        $otherMember = $team->members()->where('user_id', $other->id)->first();
        $this->actingAs($leader)->get(route('attachments.download', [$team, $otherMember, 'khs']))->assertOk();

        // F6 — penolakan wajib catatan, lalu diterima
        $this->actingAs($admin)->post(route('admin.teams.decide', $team), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('diterima', $team->fresh()->status);
        $this->assertNotNull($team->activeQrToken(), 'QR dibuat saat tim diterima (F30)');

        // F23 + F7 — topik mandiri dengan kata kunci terlarang ditandai
        ForbiddenKeyword::create(['keyword' => 'sistem informasi akademik']);
        $this->actingAs($leader)->post(route('mahasiswa.topic.store'), [
            'title' => 'Sistem Informasi Akademik terpadu',
            'description' => str_repeat('Permasalahan integrasi data antar unit. ', 3),
            'object' => 'PT Contoh Logistik',
            'object_detail' => "Gudang Cikarang.\nProfil: https://contoh-logistik.co.id/profil. <b>tebal</b>",
        ])->assertSessionHasNoErrors();
        $topic = $team->fresh()->independentTopic;
        $this->assertSame(['sistem informasi akademik'], $topic->keyword_hits);
        $this->assertSame('PT Contoh Logistik', $topic->object);
        // Detail Topik/Objek (opsional): tautan dapat diklik (tab baru), HTML lain tetap di-escape
        $link = '<a href="https://contoh-logistik.co.id/profil" target="_blank" rel="noopener noreferrer" class="link break-all">https://contoh-logistik.co.id/profil</a>.';
        $this->actingAs($leader)->get(route('mahasiswa.topic.index'))->assertOk()
            ->assertSee('Detail Topik/Objek')->assertSee($link, false)->assertSee('&lt;b&gt;tebal&lt;/b&gt;', false);
        $this->actingAs($admin)->withSession([Period::WORKSPACE_KEY => $team->period_id])->get(route('admin.topics.index'))->assertOk()
            ->assertSee($link, false);
        $portfolio = ['portfolio_url' => 'https://drive.google.com/drive/folders/portofolio-tim'];

        // Topik mandiri & topik dosen paralel: boleh melamar topik dosen sebelum topik mandiri diputuskan admin
        $bankTopic = Topic::query()->published()->where('title', 'like', 'Dashboard%')->first();
        $this->actingAs($leader)->post(route('mahasiswa.bank.apply', $bankTopic), $portfolio)->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('admin.topics.decide', $topic), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame($topic->id, $team->fresh()->final_topic_id);

        // F22 + F43 — dosen menerima lamaran → dosen otomatis pembimbing & topik final tergantikan (F8)
        $application = TopicApplication::query()->where('team_id', $team->id)->first();
        $this->assertSame($portfolio['portfolio_url'], $application->portfolio_url);
        $this->actingAs($this->user('dosen2@gmail.com'))->post(route('dosen.applications.decide', $application), ['decision' => 'approve'])->assertSessionHasNoErrors();

        $team->refresh();
        $this->assertSame($bankTopic->id, $team->final_topic_id);
        $this->assertSame($bankTopic->lecturer_id, $team->supervisor->lecturer_id);
        $this->assertSame('sistem', $team->supervisor->source);
        $this->assertSame(0, $bankTopic->fresh()->remainingQuota());
    }

    public function test_admin_approves_selected_team_registrations_at_once(): void
    {
        $admin = $this->user('admin@gmail.com');
        $pending = Team::query()->where('name', 'Tim Samudra')->firstOrFail();
        $accepted = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $this->assertSame('menunggu', $pending->status);
        $session = [Period::WORKSPACE_KEY => $pending->period_id];

        // Rincian screening tampil langsung di tabel; waktu diajukan hanya di detail
        $check = collect($pending->screening)->first();
        $this->actingAs($admin)->withSession($session)->get(route('admin.teams.index'))->assertOk()
            ->assertSee('Setujui pilihan')->assertSee('Pilih semua tim yang menunggu')->assertSee($check['label'])->assertDontSee('<th>Diajukan</th>', false);

        $this->actingAs($admin)->withSession($session)->post(route('admin.teams.approve-many'), [])->assertSessionHasErrors('teams');
        // Tim yang sudah diputuskan ikut terkirim → dilewati
        $this->actingAs($admin)->withSession($session)->post(route('admin.teams.approve-many'), ['teams' => [$pending->id, $accepted->id]])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_starts_with($s, '1 registrasi tim diterima.'));
        $this->assertSame('diterima', $pending->fresh()->status);
        $this->assertNotNull($pending->fresh()->activeQrToken());
    }

    public function test_admin_rejects_selected_team_registrations_at_once(): void
    {
        $admin = $this->user('admin@gmail.com');
        $pending = Team::query()->where('name', 'Tim Samudra')->firstOrFail();
        $accepted = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $session = [Period::WORKSPACE_KEY => $pending->period_id];

        $this->actingAs($admin)->withSession($session)->get(route('admin.teams.index'))->assertOk()->assertSee('Tolak pilihan');

        // Cari & filter syarat menyaring di browser: baris membawa teks cari dan status syaratnya; riwayat kartu terpisah
        $failed = collect($pending->screening ?? [])->contains('passed', false);
        $this->actingAs($admin)->withSession($session)->get(route('admin.teams.index'))->assertOk()
            ->assertSee('data-requirement="'.($failed ? 'belum' : 'terpenuhi').'"', false)
            ->assertSee('data-search="'.mb_strtolower($pending->name), false)->assertDontSee('riwayat-judul', false);
        $this->actingAs($admin)->withSession($session)->get(route('admin.logs.index'))->assertOk()
            ->assertSee('riwayat-judul', false)->assertSee($accepted->name);

        $this->actingAs($admin)->withSession($session)->post(route('admin.teams.reject-many'), [])->assertSessionHasErrors('teams');
        // Tim yang sudah diterima ikut terkirim → dilewati, tetap diterima
        $this->actingAs($admin)->withSession($session)->post(route('admin.teams.reject-many'), ['teams' => [$pending->id, $accepted->id], 'notes' => 'KHS buram'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_starts_with($s, '1 registrasi tim ditolak.'));
        $this->assertSame('ditolak', $pending->fresh()->status);
        $this->assertSame('KHS buram', $pending->fresh()->review_notes);
        $this->assertSame('diterima', $accepted->fresh()->status);
    }

    public function test_admin_adds_team_and_opens_detail_modal(): void
    {
        $admin = User::query()->where('role', 'admin')->first();
        [$leader, $member] = [$this->user('mahasiswa10@gmail.com'), $this->user('mahasiswa13@gmail.com')];

        // Semua isian wajib: minimal dua mahasiswa (ketua + anggota)
        $this->actingAs($admin)->post(route('admin.teams.store'), ['_team' => 'baru', 'name' => 'Tim Baru', 'members' => [$leader->id]])
            ->assertSessionHasErrors('members');

        $this->actingAs($admin)->post(route('admin.teams.store'), ['_team' => 'baru', 'name' => 'Tim Baru', 'members' => [$leader->id, $member->id]])
            ->assertSessionHasNoErrors();
        $team = Team::query()->where('name', 'Tim Baru')->sole();
        $this->assertSame('menunggu', $team->status);
        $this->assertSame($leader->id, $team->leader_id);
        $this->assertNotNull($team->screening);

        // Mahasiswa yang sudah bertim tidak bisa dipilih lagi
        $this->actingAs($admin)->post(route('admin.teams.store'), ['_team' => 'baru', 'name' => 'Tim Lain', 'members' => [$leader->id, $this->user('mahasiswa14@gmail.com')->id]])
            ->assertSessionHasErrors('members.0');

        // Tolak tanpa catatan boleh (catatan opsional); mahasiswa tetap mendapat notifikasi
        $this->actingAs($admin)->post(route('admin.teams.decide', $team), ['decision' => 'reject'])->assertSessionHasNoErrors();
        $this->assertSame('ditolak', $team->fresh()->status);
        $this->assertSame('Registrasi tim ditolak', $leader->notifications()->latest()->first()->data['title'] ?? null);

        // Tautan lama halaman detail membuka modal detail di daftar
        $this->actingAs($admin)->get(route('admin.teams.show', $team))->assertRedirect(route('admin.teams.index', ['tim' => $team->id]));
        $this->actingAs($admin)->get(route('admin.teams.index', ['tim' => $team->id]))->assertOk()
            ->assertSee('Hasil Screening')->assertDontSee('Tambah anggota (NIM)')->assertDontSee('Lihat Domisili')->assertSee('data-open="true"', false);
    }
}
