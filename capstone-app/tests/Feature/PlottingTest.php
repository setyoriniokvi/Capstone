<?php

namespace Tests\Feature;

use App\Models\LoadQuota;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Services\LoadBalanceService;
use Tests\DemoTestCase;

/** Kuota dosen dan plotting pembimbing / penguji. */
class PlottingTest extends DemoTestCase
{
    public function test_admin_manages_lecturer_quotas_for_many_lecturers_at_once(): void
    {
        $admin = $this->user('admin@gmail.com');
        $period = Period::active();
        $session = [Period::WORKSPACE_KEY => $period->id];
        $values = ['supervise_min' => 1, 'supervise_max' => 4, 'examine_min' => 1, 'examine_max' => 3];
        [$a, $b] = [$this->user('dosen4@gmail.com'), $this->user('dosen5@gmail.com')];

        $this->actingAs($admin)->withSession($session)->get(route('admin.quotas.index'))->assertOk()
            ->assertSee('Tambah Kuota')->assertSee('Kuota Pembimbing')->assertSee('Kuota Penguji')->assertSee('Semua dosen');

        // Dosen tertentu wajib memilih dosen; boleh lebih dari satu sekaligus
        $this->actingAs($admin)->withSession($session)->post(route('admin.quotas.store'), ['scope' => 'dosen'] + $values)->assertSessionHasErrors('lecturer_ids');
        $this->actingAs($admin)->withSession($session)->post(route('admin.quotas.store'), ['scope' => 'dosen', 'lecturer_ids' => [$a->id, $b->id]] + $values)->assertSessionHasNoErrors();
        $quotas = LoadQuota::query()->where('period_id', $period->id)->where('scope', 'dosen')->whereIn('lecturer_id', [$a->id, $b->id])->get();
        $this->assertCount(2, $quotas);
        $this->assertSame(4, app(LoadBalanceService::class)->quotaFor($a, $period)['pembimbing']['max']);

        // Edit hanya nilai kuota; minimum ≤ maksimum tetap divalidasi
        $quota = $quotas->first();
        $this->actingAs($admin)->withSession($session)->put(route('admin.quotas.update', $quota), ['supervise_min' => 9] + $values)->assertSessionHasErrors('supervise_min');
        $this->actingAs($admin)->withSession($session)->put(route('admin.quotas.update', $quota), ['supervise_max' => 6] + $values)->assertSessionHasNoErrors();
        $this->assertSame(6, $quota->fresh()->supervise_max);

        // Reset: kuota dosen menjadi 0 (aturan per dosen bernilai 0)
        $this->actingAs($admin)->withSession($session)->post(route('admin.quotas.reset', $a))->assertSessionHasNoErrors();
        $this->assertSame(0, (new LoadBalanceService)->quotaFor($a, $period)['pembimbing']['max']);
        $this->assertSame(0, (new LoadBalanceService)->quotaFor($a, $period)['penguji']['max']);

        // Daftar dosen: kuota yang berlaku per dosen; hapus aturan per dosen → kembali ke global
        $this->actingAs($admin)->withSession($session)->get(route('admin.quotas.index'))->assertOk()
            ->assertSee('Kuota per dosen')->assertSee('Cari kode atau nama dosen')->assertSee('Aturan per dosen')->assertDontSee('Mengikuti aturan global');
        $this->actingAs($admin)->withSession($session)->delete(route('admin.quotas.destroy', $quota))->assertSessionHasNoErrors();
        $this->assertModelMissing($quota);
        $global = LoadQuota::query()->where('period_id', $period->id)->where('scope', 'global')->first();
        $this->assertSame((int) $global->supervise_max, (new LoadBalanceService)->quotaFor($quota->lecturer, $period)['pembimbing']['max']);
    }

    public function test_admin_plots_teams_per_lecturer(): void
    {
        $admin = $this->user('admin@gmail.com');
        $lecturer = $this->user('dosen4@gmail.com');
        $team = Team::query()->where('name', 'Tim Lintang')->firstOrFail();
        $other = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $session = [Period::WORKSPACE_KEY => $team->period_id];

        // Tab Plotting Dosen: ringkasan flag dan tombol "Detail Plottingan" per dosen
        $this->actingAs($admin)->withSession($session)->get(route('admin.plotting.index', ['tab' => 'dosen']))->assertOk()
            ->assertSee('Detail Plottingan')->assertSee('Dosen status bimbing/uji UNDER')->assertSee('Tambah tim bimbingan');

        // Tambah dari Detail Plottingan: boleh berbeda peminatan (mis. dosen peminatan tim sudah penuh),
        // menggantikan pembimbing sebelumnya, lalu kembali ke tab Plotting Dosen dengan modal dosen terbuka
        $add = fn (Team $t, string $role) => $this->actingAs($admin)->withSession($session)
            ->post(route('admin.plotting.team', $t), ['role' => $role, 'lecturer_id' => $lecturer->id, 'return' => 'dosen']);
        $add($team, 'pembimbing')->assertSessionHasNoErrors()->assertRedirect(route('admin.plotting.index', ['tab' => 'dosen']))->assertSessionHas('plot_lecturer', $lecturer->id);
        $add($other, 'penguji')->assertSessionHasNoErrors();
        $this->assertSame($lecturer->id, $team->supervisor()->first()->lecturer_id);
        $this->assertSame($lecturer->id, $other->examiner()->first()->lecturer_id);

        // Satu tim tidak boleh dibimbing dan diuji dosen yang sama
        $add($team, 'penguji')->assertSessionHasErrors('lecturer_id')->assertSessionHas('plot_lecturer', $lecturer->id);

        // Lepas
        $this->actingAs($admin)->withSession($session)->delete(route('admin.plotting.destroy', $other->examiner()->first()), ['return' => 'dosen'])
            ->assertRedirect(route('admin.plotting.index', ['tab' => 'dosen']));
        $this->assertNull($other->examiner()->first());
        $this->assertSame($lecturer->id, $team->supervisor()->first()->lecturer_id);
    }

    public function test_admin_plots_lecturer_per_team_by_specialization(): void
    {
        $admin = $this->user('admin@gmail.com');
        $team = Team::query()->where('name', 'Tim Lintang')->firstOrFail();
        $session = [Period::WORKSPACE_KEY => $team->period_id];
        $specializations = $team->members->pluck('user.specialization')->filter()->unique();
        $matching = User::query()->lecturers()->whereHas('lecturerProfile', fn ($q) => $q->whereIn('specialization', $specializations))
            ->where('id', '!=', $team->supervisor()->first()?->lecturer_id)->firstOrFail();

        // Tab bawaan: daftar tim dengan kolom peminatan & dosen, tombol Plot dosen / Edit / Hapus
        $this->actingAs($admin)->withSession($session)->get(route('admin.plotting.index'))->assertOk()
            ->assertSee('Plotting Tim Mahasiswa')->assertSee('Dosen Pembimbing')->assertSee('Dosen Penguji')
            ->assertSee('Plot dosen')->assertSee($specializations->first())->assertSee('Topik Mandiri');

        // Tim yang topiknya belum final (masih menunggu) tidak tampil dan tidak dapat diplot
        $pendingTopic = Team::query()->where('status', 'diterima')->whereNull('final_topic_id')->firstOrFail();
        $this->actingAs($admin)->withSession($session)->get(route('admin.plotting.index'))->assertDontSee($pendingTopic->name);
        $this->actingAs($admin)->withSession($session)->post(route('admin.plotting.team', $pendingTopic), ['role' => 'pembimbing', 'lecturer_id' => $matching->id])
            ->assertNotFound();

        // Plot dosen sesuai peminatan tim → kembali ke tab Plotting Tim Mahasiswa
        $this->actingAs($admin)->withSession($session)->post(route('admin.plotting.team', $team), ['role' => 'penguji', 'lecturer_id' => $matching->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.plotting.index'));
        $assignment = $team->examiner()->first();
        $this->assertSame($matching->id, $assignment->lecturer_id);

        // Hapus = lepas dosen dari peran itu
        $this->actingAs($admin)->withSession($session)->delete(route('admin.plotting.destroy', $assignment))->assertSessionHasNoErrors();
        $this->assertNull($team->examiner()->first());
    }

    public function test_load_balancing_flags(): void
    {
        $service = app(LoadBalanceService::class);
        // Minimum hanya untuk flag UNDER; maksimum = kuota, sisa berkurang tiap tim yang diplot
        $quota = ['min' => 2, 'max' => 5];
        $this->assertSame('UNDER', $service->flag(1, $quota));
        $this->assertSame('OK', $service->flag(5, $quota));
        $this->assertSame('OVER', $service->flag(6, $quota));
        $this->assertSame(3, $service->remaining(2, $quota));
        $this->assertSame(0, $service->remaining(6, $quota));
        $this->assertTrue($service->isAvailable(4, $quota));
        $this->assertFalse($service->isAvailable(5, $quota));
        // Kuota 0 (hasil Reset) = tidak menerima tim
        $this->assertFalse($service->isAvailable(0, ['min' => 0, 'max' => 0]));
    }
}
