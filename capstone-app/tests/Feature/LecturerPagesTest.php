<?php

namespace Tests\Feature;

use App\Models\Period;
use App\Models\Team;
use App\Models\TeamLecturer;
use Illuminate\Support\Facades\Storage;
use Tests\DemoTestCase;

/** Halaman dosen: dashboard, tim bimbingan / uji, timeline, daftar penilaian. */
class LecturerPagesTest extends DemoTestCase
{
    public function test_lecturer_dashboard_greets_with_lecturer_code_and_roles(): void
    {
        $this->actingAs($this->user('dosen2@gmail.com'))->get(route('dosen.dashboard'))->assertOk()
            ->assertSee('Selamat datang, Bapak/Ibu HSP.')
            ->assertSee('Pembimbing')
            // Pengingat Penilaian menggantikan kartu Tim Mahasiswa
            ->assertSee('Pengingat Penilaian')->assertDontSee('Log disetujui');
    }

    public function test_lecturer_assessment_list_has_team_search_and_component_tabs(): void
    {
        $assignment = TeamLecturer::query()->where('role', 'pembimbing')
            ->whereHas('team', fn ($q) => $q->where('period_id', Period::active()->id)->where('status', 'diterima'))->firstOrFail();
        [$lecturer, $team] = [$assignment->lecturer, $assignment->team];

        // Tanpa dropdown filter; tab pertama = Proposal, berisi tim beserta anggota, jenis topik & peran
        $this->actingAs($lecturer)->get(route('dosen.assessments.index'))->assertOk()
            ->assertSee('Cari nama tim')->assertDontSee('Tim bimbingan')
            ->assertSee(route('dosen.assessments.index', ['komponen' => 'laporan_progress']))
            ->assertSee($team->name)->assertSee($team->members->first()->user->name)->assertSee('Jenis Topik')
            ->assertSee(e(route('dosen.assessments.edit', [$team, 'proposal'])), false);

        // Tab lain membuka formulir bentuk penilaian itu; tab di luar wewenang kembali ke tab pertama
        $this->actingAs($lecturer)->get(route('dosen.assessments.index', ['komponen' => 'laporan_progress']))->assertOk()
            ->assertSee(e(route('dosen.assessments.edit', [$team, 'laporan_progress'])), false)
            ->assertDontSee(e(route('dosen.assessments.edit', [$team, 'proposal'])), false);
        $this->actingAs($lecturer)->get(route('dosen.assessments.index', ['komponen' => 'tidak_ada']))->assertOk()
            ->assertSee(e(route('dosen.assessments.edit', [$team, 'proposal'])), false);
    }

    public function test_lecturer_team_menus_split_by_role_with_search_and_topic_filter(): void
    {
        $dosen3 = $this->user('dosen3@gmail.com');

        // dosen3: pembimbing Tim Lintang (topik mandiri), penguji Tim Arunika (topik dosen)
        $this->actingAs($dosen3)->get(route('dosen.teams.supervised'))->assertOk()
            ->assertSee('Tim Bimbingan')->assertSee('Tim Lintang')->assertDontSee('Tim Arunika')
            ->assertSee('Dimas Prakoso')->assertSee('Ketua')->assertSee('Topik Mandiri')->assertSee('Lihat detail');
        $this->actingAs($dosen3)->get(route('dosen.teams.examined'))->assertOk()
            ->assertSee('Tim Arunika')->assertDontSee('Tim Lintang')->assertSee('Topik Dosen');

        // Filter jenis topik & pencarian nama anggota berjalan di browser: baris membawa data-filter-jenis & data-search
        $this->actingAs($dosen3)->get(route('dosen.teams.supervised', ['jenis' => 'dosen']))->assertOk()
            ->assertSee('Tim Lintang')->assertSee('data-filter-jenis="mandiri"', false)->assertSee('<option value="dosen" selected', false)
            ->assertSee('dimas prakoso')->assertSee('Tidak ada tim yang cocok dengan pencarian atau filter.');
    }

    public function test_lecturer_team_detail_overlay_replaces_old_detail_page(): void
    {
        $dosen = $this->user('dosen@gmail.com');
        $team = Team::query()->where('name', 'Tim Arunika')->first();

        // Overlay berisi kelima kartu; ?tim= membukanya langsung
        $this->actingAs($dosen)->get(route('dosen.teams.supervised', ['tim' => $team->id]))->assertOk()
            ->assertSee('data-open="true"', false)
            ->assertSee('Topik dan Objek Final')->assertSee('Sesi Bimbingan')->assertSee('Deliverable')->assertSee('Hasil Penilaian')
            ->assertSee('Asal daerah')->assertSee('Lihat KHS')
            // Submission: tombol Nilai membuka penilaian bentuk penilaian dokumen itu (proposal → proposal, sebagai pembimbing)
            ->assertSee(e(route('dosen.assessments.edit', [$team, 'proposal'])), false)
            ->assertSee(e(route('dosen.assessments.edit', [$team, 'sidang_pembimbing'])), false)
            ->assertSee('sesi minimal')->assertSee('Syarat minimal terpenuhi')
            ->assertSee('Diisi mahasiswa (antar-anggota tim)')
            ->assertSee('Kemampuan Komunikasi dan Memfasilitasi Tim')->assertSee('Belum mengisi')
            // Rincian per penilai di bawah rata-rata: Alya sudah menilai, Bima belum (-)
            ->assertSee('Alya <span class="tabular">', false)->assertSee('Bima <span class="tabular">-</span>', false)
            ->assertSee(e(route('dosen.logbooks.index', ['tab' => 'log'])).'#tim-'.$team->id, false);

        // Tombol "Lihat detail" sesi bimbingan menggulir ke tim tersebut di tabel History Bimbingan
        $this->actingAs($dosen)->get(route('dosen.logbooks.index', ['tab' => 'log']))->assertOk()
            ->assertSee('id="tim-'.$team->id.'"', false)->assertSee('History Bimbingan');

        // Halaman detail lama sudah dihapus
        $this->actingAs($dosen)->get('/dosen/tim/'.$team->id)->assertNotFound();

        // Dosen tim boleh membuka KHS anggota; dosen lain tidak
        $member = $team->members()->where('invite_status', 'diterima')->first();
        $member->update(['khs_path' => 'khs/test.pdf']);
        Storage::disk('local')->put('khs/test.pdf', '%PDF-1.4');
        $this->actingAs($dosen)->get(route('attachments.download', [$team, $member, 'khs']))->assertOk();
        $this->actingAs($this->user('dosen5@gmail.com'))->get(route('attachments.download', [$team, $member, 'khs']))->assertForbidden();
    }

    public function test_lecturer_timeline_shows_assessment_deadlines_only_for_lecturers(): void
    {
        $this->actingAs($this->user('dosen2@gmail.com'))->get(route('dosen.dashboard'))->assertOk()
            ->assertSee('Deadline penilaian dosen')
            ->assertSee('Penilaian Proposal')
            ->assertDontSee('Penilaian Peer Review');

        $this->actingAs($this->user('mahasiswa@gmail.com'))->get(route('mahasiswa.dashboard'))->assertOk()
            ->assertDontSee('Deadline penilaian dosen');
    }
}
