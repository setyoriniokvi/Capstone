<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentComponent;
use App\Models\Clo;
use App\Models\Indicator;
use App\Models\PeerReview;
use App\Models\Team;
use App\Models\User;
use App\Services\RecapExporter;
use App\Services\Reminders\PendingWork;
use App\Services\ScoreCalculator;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\DemoTestCase;

/** Penilaian dosen, peer review, dan perhitungan nilai. */
class AssessmentTest extends DemoTestCase
{
    public function test_admin_manages_lecturer_assessment_schedule_with_two_assessors(): void
    {
        $admin = $this->user('admin@gmail.com');
        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $period = $team->period;

        // Bentuk penilaian & penilai wajib; jadwal opsional tetapi harus berpasangan
        $this->actingAs($admin)->post(route('admin.periods.components.store', $period), ['label' => 'Seminar Kemajuan', 'roles' => []])->assertSessionHasErrors('roles');
        $this->actingAs($admin)->post(route('admin.periods.components.store', $period), ['label' => 'Seminar Kemajuan', 'roles' => ['penguji'], 'opens_at' => now()->toDateTimeString()])->assertSessionHasErrors('due_at');
        $this->actingAs($admin)->post(route('admin.periods.components.store', $period), ['label' => 'Seminar Kemajuan', 'roles' => ['penguji', 'pembimbing']])->assertSessionHasNoErrors();

        $component = AssessmentComponent::query()->where('label', 'Seminar Kemajuan')->firstOrFail();
        $this->assertSame('seminar_kemajuan', $component->key);
        $this->assertSame(['pembimbing', 'penguji'], $component->roles);
        $this->assertFalse($period->assessmentWindows()->where('component', 'seminar_kemajuan')->exists());
        $this->actingAs($admin)->get(route('admin.periods.edit', $period))->assertOk()->assertSee('Seminar Kemajuan')->assertSee('Pembimbing &amp; Penguji', false)->assertSee('Belum diatur');

        // Jadwal diatur nanti lewat Ubah
        $this->actingAs($admin)->put(route('admin.periods.components.update', [$period, $component]), [
            'label' => 'Seminar Kemajuan', 'roles' => ['pembimbing', 'penguji'], 'opens_at' => now()->subDay()->toDateTimeString(), 'due_at' => now()->addWeek()->toDateTimeString(),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($period->assessmentWindows()->where('component', 'seminar_kemajuan')->exists());

        // Pembimbing dan penguji sama-sama berwenang menilai; masing-masing muncul di daftar penilaian
        $indicator = Indicator::query()->firstOrFail();
        DB::table('indicator_component_weights')->insert(['indicator_id' => $indicator->id, 'component' => 'seminar_kemajuan', 'weight' => 10]);
        $this->actingAs($team->supervisor->lecturer)->get(route('dosen.assessments.edit', [$team, 'seminar_kemajuan']))->assertOk();
        $this->actingAs($team->examiner->lecturer)->get(route('dosen.assessments.edit', [$team, 'seminar_kemajuan']))->assertOk();
        $rows = app(PendingWork::class)->incompleteAssessments($period)->where('component', 'seminar_kemajuan')->where('team.id', $team->id);
        $this->assertSame(['pembimbing', 'penguji'], $rows->pluck('role')->sort()->values()->all());

        // Nilai keduanya wajib final, poinnya dirata-rata: tingkat 5 (95) & 3 (70) dari bobot 10 → (9,5 + 7) / 2 = 8,25
        $calculator = app(ScoreCalculator::class);
        foreach (['pembimbing' => [$team->supervisor->lecturer_id, 5], 'penguji' => [$team->examiner->lecturer_id, 3]] as $role => [$assessor, $score]) {
            $summary = $calculator->componentSummary($team->fresh())->firstWhere('component', 'seminar_kemajuan');
            $this->assertNotSame('final', $summary['status']);
            Assessment::create(['team_id' => $team->id, 'assessor_id' => $assessor, 'component' => 'seminar_kemajuan', 'assessor_role' => $role, 'status' => 'final', 'submitted_at' => now()])
                ->scores()->create(['indicator_id' => $indicator->id, 'score' => $score, 'factor' => 1]);
        }
        $summary = (new ScoreCalculator)->componentSummary($team->fresh())->firstWhere('component', 'seminar_kemajuan');
        $this->assertSame('final', $summary['status']);
        $this->assertEqualsWithDelta(8.25, $summary['points'], 0.01);

        // Sudah ada nilai → tidak dapat dihapus
        $this->actingAs($admin)->delete(route('admin.periods.components.destroy', [$period, $component]))->assertSessionHasErrors('component');
        Assessment::query()->where('component', 'seminar_kemajuan')->delete();
        $this->actingAs($admin)->delete(route('admin.periods.components.destroy', [$period, $component]))->assertSessionHasNoErrors();
        $this->assertModelMissing($component);
        $this->assertFalse(DB::table('indicator_component_weights')->where('component', 'seminar_kemajuan')->exists());
        $this->assertArrayNotHasKey('seminar_kemajuan', config('capstone.components'));
    }

    public function test_grade_index_follows_capstone_scale(): void
    {
        $calculator = app(ScoreCalculator::class);
        // Batas bawah eksklusif: A bila NSM > 85, AB bila 75 < NSM ≤ 85, dst.
        foreach ([
            [100, 'A', 4.0], [85.01, 'A', 4.0], [85, 'AB', 3.5], [75.01, 'AB', 3.5], [75, 'B', 3.0], [65.01, 'B', 3.0],
            [65, 'BC', 2.5], [60.01, 'BC', 2.5], [60, 'C', 2.0], [50.01, 'C', 2.0], [50, 'D', 1.0], [40.01, 'D', 1.0], [40, 'E', 0.0], [0, 'E', 0.0],
        ] as [$score, $grade, $point]) {
            $info = $calculator->gradeInfo($score);
            $this->assertSame([$grade, $point], [$info['grade'], $info['point']], "NSM {$score}");
            $this->assertSame($grade, $calculator->grade($score));
        }
    }

    public function test_student_sees_final_lecturer_scores_per_stage(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->sole();
        $student = $team->activeUsers()->first();
        $calculator = app(ScoreCalculator::class);
        $proposal = $calculator->componentSummary($team)->firstWhere('component', 'proposal');
        $score = number_format($proposal['points'] / $proposal['max'] * 100, 2, ',', '.');

        // Draft dosen (belum final) tidak ditampilkan ke mahasiswa
        Assessment::create(['team_id' => $team->id, 'assessor_id' => $team->supervisor->lecturer_id, 'component' => 'laporan_progress',
            'assessor_role' => 'pembimbing', 'status' => 'draft', 'feedback' => 'Draf rahasia dosen']);

        $this->actingAs($student)->get(route('mahasiswa.assessments.index'))->assertOk()
            ->assertSee('Penilaian')->assertSee('Proposal')->assertSee('Sudah dinilai')->assertSee($score)
            ->assertSee('Contoh feedback: perkuat data pendukung')
            ->assertSee('Laporan Progress')->assertSee('Belum dinilai')->assertDontSee('Draf rahasia dosen')
            ->assertDontSee('Sumbangan ke nilai akhir')
            // Nilai akhir & indeks tidak ditampilkan ke mahasiswa
            ->assertDontSee('Nilai Akhir')->assertDontSee('Menunggu:');

        // Lengkapi semua tahapan dosen (skor 4 untuk setiap indikator) + peer review rekan (skor 4 tiap aspek)
        Assessment::query()->where('team_id', $team->id)->delete();
        foreach ($calculator->lecturerComponents() as $component) {
            $assessment = Assessment::create(['team_id' => $team->id, 'assessor_id' => $team->supervisor->lecturer_id, 'component' => $component,
                'assessor_role' => config("capstone.components.{$component}.role"), 'status' => 'final', 'submitted_at' => now()]);
            foreach ($calculator->indicatorsFor($component) as $indicator) {
                $assessment->scores()->create(['indicator_id' => $indicator->id, 'score' => 4, 'factor' => 1]);
            }
        }
        PeerReview::query()->where('team_id', $team->id)->delete();
        $members = $team->activeUsers()->get();
        foreach ($members as $reviewer) {
            foreach ($members->whereNotIn('id', [$reviewer->id]) as $reviewee) {
                foreach (array_keys(config('capstone.peer_aspects')) as $aspect) {
                    PeerReview::create(['team_id' => $team->id, 'reviewer_id' => $reviewer->id, 'reviewee_id' => $reviewee->id, 'aspect' => $aspect, 'score' => 75]);
                }
            }
        }

        // Ketentuan: nilai indikator = (skor/5) × bobot bentuk penilaian × faktor; peer review = (rata-rata nilai ÷ 100) × bobot;
        // nilai akhir = Σ seluruh nilai indikator (= Σ CLO)
        $expected = 0.0;
        foreach (array_keys(config('capstone.components')) as $component) {
            foreach ($calculator->indicatorsFor($component) as $indicator) {
                $expected += ($component === 'peer_review' ? 75 / 100 : 4 / 5) * $indicator->weightFor($component);
            }
        }
        $expected = round($expected, 2);
        $grade = $calculator->gradeInfo($expected);
        $this->assertSame($expected, round((new ScoreCalculator)->forTeam($team->fresh())['rows']->firstWhere('student.id', $student->id)['total'], 2));
        // Semua tahapan final: mahasiswa melihat nilai tiap asesmen (4/5 = 80,00), tetapi tetap tanpa nilai akhir / indeks
        $this->actingAs($student)->get(route('mahasiswa.assessments.index'))->assertOk()
            ->assertSee('80,00')->assertDontSee('Nilai Akhir')->assertDontSee('Nilai Angka Mutu')
            ->assertDontSeeText(number_format($grade['point'], 1, ',', '.').' · '.$grade['label']);

        // Tim belum diterima → belum ada penilaian
        $this->actingAs($this->user('mahasiswa14@gmail.com'))->get(route('mahasiswa.assessments.index'))->assertOk()
            ->assertSee('Penilaian tersedia setelah registrasi tim diterima');
    }

    public function test_assessment_formula_and_recap(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $calculator = app(ScoreCalculator::class);
        $indicator = $calculator->indicatorsFor('proposal')->firstWhere('code', '1.1');

        // (Skor / 5) × Bobot × Faktor — indikator 1.1 bobot proposal 2, skor 4, faktor 1 → 1,6
        $this->assertEqualsWithDelta(1.6, $calculator->indicatorValue($indicator, 'proposal', 4), 0.001);

        $oral = $calculator->indicators()->firstWhere('code', '6.2');
        $this->assertTrue($oral->usesOralFactor());
        // 6.2 (Lisan): bobot sidang_pembimbing 2, tingkat 5 (nilai 95), faktor 0,5 → 0,95
        $this->assertEqualsWithDelta(0.95, $calculator->indicatorValue($oral, 'sidang_pembimbing', 5, 0.5), 0.001);

        $result = $calculator->forTeam($team);
        $this->assertFalse($result['complete']);
        $this->assertNotContains('proposal', $result['missing']);
        $this->assertContains('peer_review', $result['missing']);

        // Hanya Ekspor iGadis (kapan saja, termasuk saat belum lengkap); tanpa Ekspor penuh, Indeks, dan jumlah tim lengkap
        $admin = User::query()->where('role', 'admin')->first();
        $this->actingAs($admin)->get(route('admin.recap.export'))->assertOk()->assertDownload();
        $this->actingAs($admin)->get(route('admin.recap.export', ['mode' => 'igadis']))->assertOk()->assertDownload();
        $this->actingAs($admin)->get(route('admin.recap.index'))->assertOk()->assertSee('Ekspor iGadis')->assertSee('Nama Tim')->assertSee($team->name)
            ->assertDontSee('Ekspor penuh')->assertDontSee('tim lengkap')->assertDontSee('>Indeks<', false)->assertDontSee('Belum:')
            ->assertSeeInOrder(['Sidang Capstone (Penguji)', 'Peer Review', 'Pameran']);

        // Format template iGadis (sheet "Indikator Draft -> Igadis"): identitas A–F digabung 4 baris; kolom bentuk penilaian ×
        // CLO berbobot dengan judul bentuk penilaian · CLO · CLO iGadis · bobot; data mulai baris 5; NA = rumus total
        $path = app(RecapExporter::class)->toIgadis(collect([['team' => $team] + $result]));
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);
        $this->assertSame(['COURSEID', 'SUBJECTCODE', 'CLASS', 'STUDENTID', 'OLDSTUDENTID', 'FULLNAME'],
            array_map(fn ($c) => $sheet->getCell("{$c}1")->getValue(), ['A', 'B', 'C', 'D', 'E', 'F']));
        $this->assertContains('A1:A4', $sheet->getMergeCells());
        $this->assertContains('G1:H1', $sheet->getMergeCells());            // Proposal: CLO1 & CLO2
        $this->assertEquals(['Proposal', 'CLO1', 'PLO01-CLO10', 6], [$sheet->getCell('G1')->getValue(), $sheet->getCell('G2')->getValue(), $sheet->getCell('G3')->getValue(), $sheet->getCell('G4')->getValue()]);
        $this->assertEquals(['CLO2', 'PLO02-CLO05', 7], [$sheet->getCell('H2')->getValue(), $sheet->getCell('H3')->getValue(), $sheet->getCell('H4')->getValue()]);
        $last = $sheet->getHighestColumn();
        $this->assertEquals(['NA', 100], [$sheet->getCell("{$last}1")->getValue(), $sheet->getCell("{$last}4")->getValue()]);
        $student = $result['rows']->first()['student'];
        $this->assertSame((string) $student->nim, (string) $sheet->getCell('D5')->getValue());
        $this->assertSame($student->name, $sheet->getCell('F5')->getValue());
        $this->assertNull($sheet->getCell('A5')->getValue());
        $this->assertIsNumeric($sheet->getCell('G5')->getValue());      // proposal sudah final
        $columns = app(RecapExporter::class)->igadisColumns();
        $peerCol = Coordinate::stringFromColumnIndex(7 + collect($columns)->search(fn ($c) => $c['component'] === 'peer_review'));
        $this->assertSame('PLO03-CLO04', $sheet->getCell("{$peerCol}3")->getValue());
        $this->assertNull($sheet->getCell("{$peerCol}5")->getValue());  // peer review belum lengkap → kosong
        $this->assertStringStartsWith('=(G5*0.06+', (string) $sheet->getCell("{$last}5")->getValue());
    }

    public function test_lecturer_scores_checked_indicators_then_submits_final(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $lecturer = $team->supervisor->lecturer;
        $team->period->assessmentWindows()->where('component', 'proposal')->update(['opens_at' => now()->subDay(), 'due_at' => now()->addDay()]);
        // Mulai dari kosong (DemoSeeder sudah memberi nilai final proposal tim ini)
        $team->assessments()->where('component', 'proposal')->delete();
        $indicators = app(ScoreCalculator::class)->indicatorsFor('proposal');
        $clo1 = $indicators->where('clo_id', $indicators->first()->clo_id)->values();
        $route = fn (string $name) => route($name, [$team, 'proposal']);
        // Interval per baris: scores[indicator_id][score|oral_level]
        $rows = fn (iterable $ids, $score, $oral = null) => ['scores' => collect($ids)->mapWithKeys(fn ($id) => [$id => ['score' => $score, 'oral_level' => $oral]])->all()];

        // Tabel: CLO · Indikator · Poin Penilaian · Rubrikasi (baris [1]…[N]) · Bobot · Interval + isi baris terpilih
        $this->actingAs($lecturer)->get($route('dosen.assessments.edit'))->assertOk()
            ->assertSee('indikator sudah dinilai')->assertDontSee('Isi baris terpilih')->assertDontSee('Hapus pilihan')->assertSee('data-select-group', false)->assertDontSee('data-group-interval', false)->assertSee('Sudah dinilai')->assertSee('Belum dinilai')
            ->assertSee('Rubrikasi')->assertSee('Dokumen')->assertSee('Lisan')->assertSee('data-kind="oral"', false)->assertSee('5 (95)')
            ->assertSee('CLO '.$clo1->first()->code)->assertSee('Maks. '.$clo1->first()->maxInterval())
            ->assertSee('Menguasai penuh (1,00)')->assertSee('5 - 1,00')->assertDontSee('Contoh Pemenuhan Tingkat 5')->assertSee(trim($clo1->first()->rubric->level_5));

        // Wajib mengisi interval; indikator lisan wajib pemahaman lisan; interval tidak boleh melebihi interval maksimum
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), [])->assertSessionHasErrors('scores');
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), $rows($clo1->pluck('id'), 4))->assertSessionHasErrors('scores.'.$clo1->first()->id.'.oral_level');
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), $rows([$clo1->first()->id], 9, 5))->assertSessionHasErrors('scores.'.$clo1->first()->id.'.score');

        // Satu CLO sekaligus (beberapa indikator), lalu satu indikator diubah sendiri
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), $rows($clo1->pluck('id'), 4, 5))->assertSessionHasNoErrors();
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), $rows([$clo1->last()->id], 2, 3))->assertSessionHasNoErrors();
        $assessment = $team->assessments()->where('component', 'proposal')->where('assessor_id', $lecturer->id)->first();
        $this->assertSame(4, $assessment->scores()->where('indicator_id', $clo1->first()->id)->value('score'));
        $this->assertSame(2, $assessment->scores()->where('indicator_id', $clo1->last()->id)->value('score'));
        $this->assertEquals(0.75, $assessment->scores()->where('indicator_id', $clo1->last()->id)->value('factor'));

        // Hapus pilihan: skor indikator yang dicentang dikosongkan, lalu dinilai lagi
        $this->actingAs($lecturer)->delete($route('dosen.assessments.scores.destroy'), ['indicator_ids' => [$clo1->last()->id]])->assertSessionHasNoErrors();
        $this->assertNull($assessment->scores()->where('indicator_id', $clo1->last()->id)->first());
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), $rows([$clo1->last()->id], 2, 3))->assertSessionHasNoErrors();

        // Sebagian indikator (Simpan Draft) → draft = "Belum dinilai"; tombol Simpan Final + status simpan otomatis; tidak ada "Sebagian dinilai"
        $this->actingAs($lecturer)->get($route('dosen.assessments.edit'))->assertOk()
            ->assertSee($clo1->count().'</span> dari <span class="tabular">'.$indicators->count().'</span> indikator sudah dinilai', false)
            ->assertSee('Submit Final')->assertSee('tersimpan otomatis sebagai draft')->assertDontSee('Simpan Draft')->assertSee('Belum dinilai')->assertDontSee('Sebagian dinilai');
        $this->assertSame('draft', $assessment->fresh()->status);
        $this->actingAs($lecturer)->get(route('dosen.assessments.index'))->assertDontSee('Sebagian dinilai');
        $this->actingAs($lecturer)->get(route('dosen.dashboard'))->assertOk()->assertDontSee('Sebagian dinilai');

        // Draft belum terlihat mahasiswa & masih belum dinilai di ringkasan; masih kena reminder (belum final)
        $student = $team->activeUsers()->first();
        $proposalStage = fn () => app(ScoreCalculator::class)->componentSummary($team->fresh())->firstWhere('component', 'proposal');
        $this->assertSame('belum', $proposalStage()['status']);
        $this->assertTrue(app(PendingWork::class)->incompleteAssessments($team->period)
            ->contains(fn ($r) => $r['team']->id === $team->id && $r['component'] === 'proposal' && ! $r['done']));

        // Simpan Final ditolak selama ada indikator yang belum dinilai (skor yang dikirim ikut dibatalkan)
        $rest = $indicators->whereNotIn('id', $clo1->pluck('id'))->pluck('id')->all();
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), ['mode' => 'final'] + $rows(array_slice($rest, 0, 1), 5, 5))
            ->assertSessionHasErrors('scores');
        $this->assertSame($clo1->count(), $assessment->scores()->count());
        $this->assertSame('draft', $assessment->fresh()->status);

        // Semua indikator dinilai lewat Simpan Draft → tetap draft (belum dinilai) sampai Simpan Final
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), ['mode' => 'draft'] + $rows($rest, 5, 5))->assertSessionHasNoErrors();
        $this->assertSame('draft', $assessment->fresh()->status);
        $this->assertNull($assessment->fresh()->submitted_at);

        // Simpan Final (tanpa centang = hanya memfinalkan) → sudah dinilai, terlihat mahasiswa, tidak kena reminder lagi
        $this->actingAs($lecturer)->put($route('dosen.assessments.scores'), ['mode' => 'final'])->assertSessionHasNoErrors();
        $this->assertSame('final', $assessment->fresh()->status);
        $this->assertNotNull($assessment->fresh()->submitted_at);
        $this->assertSame('final', $proposalStage()['status']);
        $this->actingAs($student)->get(route('mahasiswa.assessments.index'))->assertOk()->assertSee('Sudah dinilai');
        $this->assertFalse(app(PendingWork::class)->incompleteAssessments($team->period)
            ->contains(fn ($r) => $r['team']->id === $team->id && $r['component'] === 'proposal' && $r['lecturer']->id === $lecturer->id && ! $r['done']));
        $this->actingAs($lecturer)->get(route('dosen.assessments.index'))->assertSee('Sudah dinilai');
        $this->actingAs($lecturer)->put($route('dosen.assessments.update'), ['feedback' => 'Baik'])->assertSessionHasNoErrors();
        $this->assertSame(['Baik', 'final'], [$assessment->fresh()->feedback, $assessment->fresh()->status]);

        // Menghapus skor → kembali draft (belum dinilai)
        $this->actingAs($lecturer)->delete($route('dosen.assessments.scores.destroy'), ['indicator_ids' => [$clo1->first()->id]])->assertSessionHasNoErrors();
        $this->assertSame('draft', $assessment->fresh()->status);
    }

    public function test_lecturer_only_assesses_own_component(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        // dsn3 adalah penguji Tim Arunika → tidak boleh menilai proposal (komponen pembimbing)
        $this->actingAs($this->user('dosen3@gmail.com'))->get(route('dosen.assessments.edit', [$team, 'proposal']))->assertForbidden();
        $this->actingAs($this->user('dosen5@gmail.com'))->get(route('dosen.assessments.edit', [$team, 'proposal']))->assertForbidden();
    }

    public function test_peer_review_flow(): void
    {
        $student = $this->user('mahasiswa@gmail.com');

        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $scores = array_fill_keys(array_keys(config('capstone.peer_aspects')), 75);
        $mates = $team->activeUsers()->whereKeyNot($student->id)->pluck('users.id');

        // Terbuka selama periode berlangsung: tanpa menunggu Laporan Akhir maupun jadwal milestone
        $this->assertFalse($team->documents()->where('document_type', 'laporan_akhir')->exists());
        $this->actingAs($student)->get(route('mahasiswa.peer.index'))->assertOk()->assertDontSee('disabled title=', false);

        // Setiap rekan dinilai terpisah (6 aspek per rekan)
        $this->actingAs($student)->post(route('mahasiswa.peer.store'), ['reviewee_id' => $mates[0], 'scores' => $scores])->assertSessionHasNoErrors();
        $this->assertSame(6, PeerReview::query()->where('reviewer_id', $student->id)->count());

        // Bukan rekan satu tim → ditolak
        $this->actingAs($student)->post(route('mahasiswa.peer.store'), ['reviewee_id' => $this->user('mahasiswa4@gmail.com')->id, 'scores' => $scores])->assertSessionHasErrors('reviewee_id');

        foreach ($mates as $id) {
            $this->actingAs($student)->post(route('mahasiswa.peer.store'), ['reviewee_id' => $id, 'scores' => $scores])->assertSessionHasNoErrors();
        }
        // Overwrite, bukan menambah baris
        $this->assertSame(12, PeerReview::query()->where('reviewer_id', $student->id)->count());

        // Boleh dikirim ulang berkali-kali; nilai terbaru yang dipakai
        $this->actingAs($student)->post(route('mahasiswa.peer.store'), ['reviewee_id' => $mates[0], 'scores' => array_fill_keys(array_keys($scores), 50)])->assertSessionHasNoErrors();
        $this->assertSame(12, PeerReview::query()->where('reviewer_id', $student->id)->count());
        $this->assertSame([50], PeerReview::query()->where('reviewer_id', $student->id)->where('reviewee_id', $mates[0])->distinct()->pluck('score')->all());

        // Menu Hasil Penilaian mahasiswa sudah dihapus (nilai dilihat di sistem eksternal)
        $this->actingAs($student)->get('/mahasiswa/nilai')->assertNotFound();
    }
}
