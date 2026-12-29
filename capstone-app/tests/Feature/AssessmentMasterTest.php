<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentComponent;
use App\Models\Clo;
use App\Models\DocumentRubric;
use App\Models\Indicator;
use App\Models\OralRubricLevel;
use App\Models\PeerAspect;
use App\Models\PeerReview;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Services\ScoreCalculator;
use App\Support\ScoringConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\DemoTestCase;

/** Master penilaian: CLO, indikator, bentuk penilaian, dan rubrik. */
class AssessmentMasterTest extends DemoTestCase
{
    public function test_assessment_master_matches_rubric_workbook(): void
    {
        $calculator = app(ScoreCalculator::class);
        $this->assertSame(8, Clo::query()->count());
        $this->assertSame(30, Indicator::query()->count());
        $this->assertSame(30, DocumentRubric::query()->count());
        $this->assertSame([5, 4, 3, 2, 1], OralRubricLevel::query()->orderByDesc('level')->pluck('level')->all());
        $summary = $calculator->weightSummary();
        $this->assertEquals(100, $summary['clo_total']);
        foreach ($summary['components'] as $component => $totals) {
            $this->assertEquals($totals['clo'], $totals['indicator'], "Bobot CLO = bobot indikator pada {$component}");
        }
        $this->assertSame('dokumen_lisan', Indicator::query()->where('code', '1.1')->value('scheme'));
    }

    public function test_admin_manages_clos_in_bulk(): void
    {
        $admin = $this->user('admin@gmail.com');
        $clo8 = Clo::query()->where('code', 'CLO8')->firstOrFail();

        // Tabel resume: CLO · Komponen Penilaian · Skema · Bobot, total di bawah
        $this->actingAs($admin)->get(route('admin.clos.index'))->assertOk()
            ->assertSee('Tambah CLO')->assertSee('Edit Pilihan')->assertSee('Hapus Pilihan')
            ->assertSee('Komponen Penilaian')->assertSee('Total Penilaian')->assertSee('Mampu melaksanakan kerja tim');

        // Tambah: kode unik; bobot = jumlah bobot per bentuk penilaian
        $base = ['description' => 'Mampu menguji coba', 'assessment_scheme' => 'Capstone Design dan Project'];
        $this->actingAs($admin)->post(route('admin.clos.store'), $base + ['code' => 'CLO1'])->assertSessionHasErrors('code');
        $this->actingAs($admin)->post(route('admin.clos.store'), $base + ['code' => 'clo9', 'weights' => ['proposal' => 2, 'pameran' => 1]])->assertSessionHasNoErrors();
        $clo9 = Clo::query()->where('code', 'CLO9')->firstOrFail();
        $this->assertEquals(3, $clo9->weight);

        // Edit Pilihan: beberapa CLO sekaligus (boleh bertukar kode), kode bentrok ditolak
        $this->actingAs($admin)->put(route('admin.clos.update-many'), ['rows' => [
            $clo9->id => ['code' => 'CLO1'] + $base,
        ]])->assertSessionHasErrors("rows.{$clo9->id}.code");
        $this->actingAs($admin)->put(route('admin.clos.update-many'), ['rows' => [
            $clo9->id => ['code' => 'CLO10', 'description' => 'Deskripsi baru', 'weights' => ['proposal' => 4]] + $base,
            $clo8->id => ['code' => 'CLO8', 'description' => $clo8->description, 'assessment_scheme' => $clo8->assessment_scheme,
                'weights' => ['sidang_pembimbing' => 3, 'sidang_penguji' => 2]],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(['CLO10', 'Deskripsi baru', 4.0], [$clo9->fresh()->code, $clo9->fresh()->description, $clo9->fresh()->weight]);

        // Hapus Pilihan: CLO yang masih punya indikator ditolak (tidak ada yang terhapus)
        $this->actingAs($admin)->delete(route('admin.clos.destroy-many'), ['ids' => [$clo9->id, $clo8->id]])->assertSessionHasErrors('ids');
        $this->assertModelExists($clo9);
        $this->actingAs($admin)->delete(route('admin.clos.destroy-many'), ['ids' => [$clo9->id]])->assertSessionHasNoErrors();
        $this->assertModelMissing($clo9);
    }

    public function test_admin_manages_indicators_and_components_in_bulk(): void
    {
        $admin = $this->user('admin@gmail.com');
        $clo1 = Clo::query()->where('code', 'CLO1')->firstOrFail();
        $base = ['clo_id' => $clo1->id, 'name' => 'Indikator uji', 'evidence' => 'Bab 1', 'scheme' => 'dokumen'];

        // Tabel seperti lembar Indikator: centang baris, centang judul kolom bentuk penilaian, baris total
        $this->actingAs($admin)->get(route('admin.indicators.index'))->assertOk()
            ->assertSee('Tambah Indikator')->assertSee('Edit Pilihan')->assertSee('Hapus Pilihan')
            ->assertSee('Bukti / Bab')->assertSee('Skema Penilaian')->assertSee('data-select-col', false)
            ->assertSee('Identifikasi Permasalahan Riil');

        // Tambah: ID unik, bobot % = jumlah bobot per bentuk penilaian
        $this->actingAs($admin)->post(route('admin.indicators.store'), $base + ['code' => '1.1'])->assertSessionHasErrors('code');
        $this->actingAs($admin)->post(route('admin.indicators.store'), $base + ['code' => '1.9', 'weights' => ['proposal' => 1, 'pameran' => 0.5]])->assertSessionHasNoErrors();
        $new = Indicator::query()->where('code', '1.9')->firstOrFail();
        $this->assertEquals(1.5, $new->weight);

        // Edit Pilihan: indikator + bentuk penilaian sekaligus; peer review tidak dapat diubah
        $this->actingAs($admin)->put(route('admin.indicators.update-many'), [
            'components' => ['peer_review' => ['label' => 'Peer', 'roles' => ['pembimbing']]],
        ])->assertSessionHasErrors('components.peer_review.label');
        $this->actingAs($admin)->put(route('admin.indicators.update-many'), [
            'rows' => [$new->id => ['code' => '1.8', 'name' => 'Indikator baru', 'weights' => ['proposal' => 2]] + $base],
            'components' => ['pameran' => ['label' => 'Pameran Prototipe', 'roles' => ['penguji', 'pembimbing']]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['1.8', 'Indikator baru', 2.0], [$new->fresh()->code, $new->fresh()->name, $new->fresh()->weight]);
        $pameran = AssessmentComponent::query()->where('key', 'pameran')->first();
        $this->assertSame(['Pameran Prototipe', ['pembimbing', 'penguji']], [$pameran->label, $pameran->roles]);

        // Hapus Pilihan: indikator yang sudah dinilai / bentuk penilaian yang sudah bernilai ditolak; selain itu terhapus
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $used = Indicator::query()->where('code', '1.1')->first();
        $assessment = Assessment::query()->firstOrCreate(['team_id' => $team->id, 'assessor_id' => $team->supervisor->lecturer_id, 'component' => 'proposal'], ['assessor_role' => 'pembimbing', 'status' => 'draft']);
        $assessment->scores()->updateOrCreate(['indicator_id' => $used->id], ['score' => 4, 'factor' => 1]);
        $this->actingAs($admin)->delete(route('admin.indicators.destroy-many'), ['ids' => [$used->id]])->assertSessionHasErrors('selection');
        $this->actingAs($admin)->delete(route('admin.indicators.destroy-many'), ['components' => ['proposal']])->assertSessionHasErrors('selection');
        $this->actingAs($admin)->delete(route('admin.indicators.destroy-many'), ['ids' => [$new->id], 'components' => ['pameran']])->assertSessionHasNoErrors();
        $this->assertModelMissing($new);
        $this->assertNull(AssessmentComponent::query()->where('key', 'pameran')->first());
        // Hanya bobot milik periode ini yang ikut terhapus; bobot data master bawaan / periode lain dengan kunci sama tetap ada.
        $periodIndicators = DB::table('indicators')->where('period_id', $clo1->period_id)->pluck('id');
        $this->assertSame(0, DB::table('indicator_component_weights')->where('component', 'pameran')->whereIn('indicator_id', $periodIndicators)->count());
        $this->assertGreaterThan(0, DB::table('indicator_component_weights')->where('component', 'pameran')->whereNotIn('indicator_id', $periodIndicators)->count());
    }

    public function test_score_calculation_card_is_information_only(): void
    {
        $admin = $this->user('admin@gmail.com');
        $calculator = app(ScoreCalculator::class);
        $docLisan = $calculator->indicators()->firstWhere('code', '1.1');   // Dokumen + Lisan, bobot proposal 2
        $dokumen = $calculator->indicators()->firstWhere('code', '6.1');    // Dokumen, bobot sidang pembimbing 2

        // Kartu informasi di atas tabel indikator, isi dari berkas rubrik, tanpa tombol ubah
        $this->actingAs($admin)->get(route('admin.indicators.index'))->assertOk()
            ->assertSee('Cara nilai dihitung')->assertSee('Faktor Lisan')->assertSee('Ubah rumus')->assertDontSee('gerbang anti-AI')->assertDontSee('Tambah Baris');

        // Faktor lisan hanya untuk skema lisan; indikator lain dikali 1,00
        $this->assertEqualsWithDelta(0.8, $calculator->indicatorValue($docLisan, 'proposal', 4, 0.5), 0.001);
        $this->assertEqualsWithDelta(1.9, $calculator->indicatorValue($dokumen, 'sidang_pembimbing', 5, 0.5), 0.001);
    }

    public function test_admin_manages_rubrics_in_bulk(): void
    {
        $admin = $this->user('admin@gmail.com');
        [$a, $b] = Indicator::query()->orderBy('code')->take(2)->get()->all();
        $levels = collect(range(0, 5))->mapWithKeys(fn ($l) => ["level_{$l}" => "Deskripsi tingkat {$l}"])->all();

        $this->actingAs($admin)->get(route('admin.rubrics.index'))->assertOk()
            ->assertSee('Tambah Rubrik')->assertSee('Edit Pilihan')->assertSee('Hapus Pilihan')
            ->assertSee('5 - Sangat Baik (95)')->assertDontSee('Contoh pemenuhan tingkat 5')->assertSee($a->rubric->level_5);

        // Hapus Pilihan → indikator tetap, rubrik hilang; Tambah: tingkat 0 & 1 wajib, tingkat 2–5 boleh kosong dari atas
        $this->actingAs($admin)->delete(route('admin.rubrics.destroy-many'), ['ids' => [$a->id, $b->id]])->assertSessionHasNoErrors();
        $this->assertNull($a->rubric()->first());
        $this->assertModelExists($a);
        $this->actingAs($admin)->post(route('admin.rubrics.store'), ['indicator_id' => $a->id, 'level_1' => ''] + $levels)->assertSessionHasErrors('level_1');
        $this->actingAs($admin)->post(route('admin.rubrics.store'), ['indicator_id' => $a->id, 'level_4' => ''] + $levels)->assertSessionHasErrors('level_4');
        $this->actingAs($admin)->post(route('admin.rubrics.store'), ['indicator_id' => $a->id] + $levels)->assertSessionHasNoErrors();
        $this->assertNull($a->rubric()->first()->assessment_points);
        $this->actingAs($admin)->post(route('admin.rubrics.store'), ['indicator_id' => $b->id, 'assessment_points' => 'Poin'] + $levels)->assertSessionHasNoErrors();

        // Edit Pilihan: beberapa rubrik sekaligus; data indikator (kode, nama) tidak dapat diubah dari sini
        $this->actingAs($admin)->put(route('admin.rubrics.update-many'), ['rows' => [
            $a->id => ['level_5' => 'Baru A', 'code' => '9.9', 'name' => 'Nama lain'] + $levels,
            $b->id => ['assessment_points' => 'Poin B'] + $levels,
        ]])->assertSessionHasNoErrors();
        $this->assertSame('Baru A', $a->rubric()->first()->level_5);
        $this->assertFalse(Schema::hasColumn('document_rubrics', 'example_level_5'));
        $this->assertSame('Poin B', $b->rubric()->first()->assessment_points);
        $this->assertSame([$a->code, $a->name], [$a->fresh()->code, $a->fresh()->name]);

        // Rubrik lisan: tabel, Tambah (semua wajib), Edit Pilihan (level unik), Hapus Pilihan
        $this->actingAs($admin)->get(route('admin.oral.index'))->assertOk()->assertSee('Tambah Level')->assertSee('Perilaku teramati pada verifikasi lisan')->assertSee('Menguasai penuh');
        [$l5, $l4] = OralRubricLevel::query()->orderByDesc('level')->take(2)->get()->all();
        $this->actingAs($admin)->put(route('admin.oral.update-many'), ['rows' => [
            $l5->id => ['level' => 4, 'factor' => 1, 'label' => 'A', 'behavior' => 'x'],
        ]])->assertSessionHasErrors("rows.{$l5->id}.level");
        $this->actingAs($admin)->put(route('admin.oral.update-many'), ['rows' => [
            $l5->id => ['level' => 5, 'factor' => 1, 'label' => 'Menguasai penuh', 'behavior' => 'Baru 5'],
            $l4->id => ['level' => 4, 'factor' => 0.9, 'label' => 'Menguasai', 'behavior' => 'Baru 4'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame('Baru 4', $l4->fresh()->behavior);
        $this->actingAs($admin)->delete(route('admin.oral.destroy-many'), ['ids' => [$l4->id]])->assertSessionHasNoErrors();
        $this->assertModelMissing($l4);
        $this->actingAs($admin)->post(route('admin.oral.store'), ['level' => 4, 'factor' => 0.9, 'label' => 'Menguasai'])->assertSessionHasErrors('behavior');
        $this->actingAs($admin)->post(route('admin.oral.store'), ['level' => 4, 'factor' => 0.9, 'label' => 'Menguasai', 'behavior' => 'B'])->assertSessionHasNoErrors();
    }

    public function test_admin_manages_peer_review_rubric_used_by_student_form(): void
    {
        $admin = User::query()->where('role', 'admin')->first();
        $student = $this->user('mahasiswa@gmail.com');
        $session = [Period::WORKSPACE_KEY => Period::active()->id];

        // Rubrik bawaan (6 aspek, deskripsi nilai 1–5) dari rubrik peer review yang sudah ada
        $this->assertSame(6, PeerAspect::query()->count());
        $komunikasi = PeerAspect::query()->where('key', 'komunikasi')->sole();
        $this->assertSame(config('peer_rubric.komunikasi.levels.5'), $komunikasi->level_5);
        $this->actingAs($admin)->withSession($session)->get(route('admin.peer-rubric.index'))->assertOk()
            ->assertSee('Rubrik Peer Review')->assertSee('Kemampuan Komunikasi dan Memfasilitasi Tim')->assertSee('Nilai 90')
            ->assertSee('6 aspek');

        // Tambah: wajib semua
        $fields = ['_form' => 'tambah', 'name' => 'Kemampuan presentasi', 'definition' => 'Menyampaikan hasil kerja tim di depan audiens.',
            'level_1' => 'Tidak tampil', 'level_2' => 'Membaca slide', 'level_3' => 'Cukup jelas', 'level_4' => 'Jelas dan runtut', 'level_5' => 'Meyakinkan dan menjawab pertanyaan'];
        $this->actingAs($admin)->withSession($session)->post(route('admin.peer-rubric.store'), ['level_3' => ''] + $fields)
            ->assertSessionHasErrors(['level_3' => 'Deskripsi nilai 65 wajib diisi.']);
        $this->actingAs($admin)->withSession($session)->post(route('admin.peer-rubric.store'), $fields)->assertSessionHasNoErrors();
        $new = PeerAspect::query()->where('name', 'Kemampuan presentasi')->sole();
        $this->assertSame('kemampuan_presentasi', $new->key);
        $this->assertSame(7, $new->sort_order);

        // Edit Pilihan (nama, definisi, deskripsi nilai); kunci aspek tidak berubah
        $this->actingAs($admin)->withSession($session)->put(route('admin.peer-rubric.update-many'), ['_form' => 'edit',
            'rows' => [$new->id => ['name' => 'Presentasi tim'] + collect($fields)->except(['_form', 'name'])->all()]])->assertSessionHasNoErrors();
        $this->assertSame(['Presentasi tim', 'kemampuan_presentasi'], [$new->fresh()->name, $new->fresh()->key]);

        // Formulir peer review mahasiswa memakai rubrik terbaru (7 aspek: nama & definisi)
        ScoringConfig::loadPeerRubric();
        $this->actingAs($student)->get(route('mahasiswa.peer.index'))->assertOk()
            ->assertSee('Presentasi tim')->assertSee('Menyampaikan hasil kerja tim di depan audiens.');
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $mate = $team->activeUsers()->whereKeyNot($student->id)->value('users.id');
        $this->actingAs($student)->post(route('mahasiswa.peer.store'), ['reviewee_id' => $mate, 'scores' => array_fill_keys(array_keys(config('capstone.peer_aspects')), 75)])
            ->assertSessionHasNoErrors();
        $this->assertSame(7, PeerReview::query()->where('reviewer_id', $student->id)->where('reviewee_id', $mate)->count());

        // Hapus Pilihan: aspek & nilai peer review pada aspek itu ikut terhapus
        $this->actingAs($admin)->withSession($session)->delete(route('admin.peer-rubric.destroy-many'), ['ids' => [$new->id]])->assertSessionHasNoErrors();
        $this->assertModelMissing($new);
        $this->assertSame(0, PeerReview::query()->where('aspect', 'kemampuan_presentasi')->count());
        $this->assertSame(6, PeerReview::query()->where('reviewer_id', $student->id)->where('reviewee_id', $mate)->count());
        ScoringConfig::loadPeerRubric();
        $this->assertCount(6, config('capstone.peer_aspects'));
    }
}
