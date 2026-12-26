<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentComponent;
use App\Models\AssessmentScore;
use App\Models\Clo;
use App\Models\Indicator;
use App\Models\ScoreAdjustment;
use App\Models\ScoreRule;
use App\Models\Team;
use App\Models\User;
use App\Support\PeriodContext;
use Illuminate\Support\Collection;

/**
 * F14 / F18 / F29 — perhitungan nilai (sheet "Indikator Draft -> Igadis").
 *   nilai indikator = (Nilai level ÷ 100) × Bobot(bentuk penilaian) × Faktor Pemahaman
 *     Nilai level = nilai tingkat Rubrik Dokumen (5 = 95, 4 = 80, 3 = 70, 2 = 50, 1 = 40, 0 = 0); rumus per bentuk
 *     penilaian dapat diganti admin ke (Interval ÷ Interval maksimum) atau (Interval ÷ angka tetap).
 *     Faktor Pemahaman: dari Rubrik Lisan (per tim) untuk skema yang diatur admin (ScoreRule), selain itu faktor bawaan.
 *   nilai iGadis    = Σ nilai indikator satu bentuk penilaian × CLO ÷ bobot kolomnya × 100 (rata-rata berbobot, 0–100)
 *   nilai CLO       = Σ nilai indikator milik CLO tersebut (poin dari total 100)
 *   nilai akhir     = Σ nilai CLO; bila ada Penyesuaian Nilai pembimbing (dan nilai lengkap) → nilai disesuaikan
 * CLO yang bersumber dari peer review bersifat individual (Alur §6.6).
 * Bentuk penilaian yang dinilai pembimbing & penguji sekaligus: nilai keduanya wajib final, poinnya dirata-rata.
 */
class ScoreCalculator
{
    /** Data master turunan (indikator, CLO, rumus, kolom) yang diingat; dikosongkan bila periode konteks berganti. */
    private array $memo = [];

    private int|false|null $memoPeriod = false;

    /**
     * Relasi yang dibaca forTeam() dan RawScoreSheet: eager-load sekali untuk seluruh daftar tim (Team::with(EAGER))
     * agar halaman rekap tidak menjalankan ±6 query per tim.
     */
    public const EAGER = ['activeUsers', 'assessments.scores', 'lecturers', 'scoreAdjustments', 'peerReviews'];

    /**
     * Nilai turunan data master diingat selama instance ini dipakai untuk periode konteks yang sama (rekap ratusan tim
     * memanggil indicatorsFor / formulaOf / maxInterval untuk setiap skor). Periode konteks berganti → dihitung ulang.
     */
    private function memo(string $key, \Closure $compute): mixed
    {
        $period = PeriodContext::id();
        if ($this->memoPeriod !== $period) {
            $this->memo = [];
            $this->memoPeriod = $period;
        }
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $compute();
        }

        return $this->memo[$key];
    }

    /** Interval maksimum per objek indikator (rubriknya sudah dimuat pada objek itu, jadi hasilnya tetap). */
    private ?\WeakMap $maxIntervals = null;

    /**
     * Rumus bentuk penilaian (AssessmentComponent::formulaOf) diingat selama isi config-nya sama; bila admin mengubah
     * rumus (config dimuat ulang), dihitung ulang.
     */
    private function formula(string $component): array
    {
        $raw = config("capstone.components.{$component}.formula");
        $cached = $this->memo['formula'][$component] ?? null;
        if ($cached === null || $cached[0] !== $raw || $this->memoPeriod !== PeriodContext::id()) {
            $cached = [$raw, AssessmentComponent::formulaOf($component)];
            if ($this->memoPeriod === PeriodContext::id()) {
                $this->memo['formula'][$component] = $cached;
            }
        }

        return $cached[1];
    }

    public function clos(): Collection
    {
        return $this->memo('clos', fn () => Clo::query()->with('componentWeights')->orderBy('code')->get());
    }

    public function indicators(): Collection
    {
        return $this->memo('indicators', fn () => Indicator::query()->with('componentWeights', 'clo', 'rubric')->orderBy('code')->get());
    }

    public function indicatorById(int $id): ?Indicator
    {
        return $this->memo('indicatorById', fn () => $this->indicators()->keyBy('id'))->get($id);
    }

    public function cloCode(int $cloId): ?string
    {
        return $this->memo('cloCode', fn () => $this->clos()->pluck('code', 'id'))->get($cloId);
    }

    /** Indikator yang memiliki bobot pada bentuk penilaian tertentu. */
    public function indicatorsFor(string $component): Collection
    {
        return $this->memo("for.{$component}", fn () => $this->indicators()->filter(fn (Indicator $i) => $i->weightFor($component) > 0)->values());
    }

    /** Bentuk penilaian yang dinilai dosen (bukan peer review) dan memiliki bobot. */
    public function lecturerComponents(): array
    {
        return $this->memo('lecturerComponents', fn () => collect(AssessmentComponent::lecturerConfig())
            ->keys()
            ->filter(fn ($key) => $this->indicatorsFor($key)->isNotEmpty())
            ->values()
            ->all());
    }

    public function indicatorValue(Indicator $indicator, string $component, int $score, float $factor = 1.0): float
    {
        $parts = $this->indicatorParts($indicator, $component, $score, $factor);

        return $parts['base'] * $parts['factor'];
    }

    /**
     * Rincian nilai indikator: ratio = nilai dokumen 0–1 (Nilai level ÷ 100, atau Interval ÷ pembagi),
     * base = nilai sebelum Faktor Pemahaman (ratio × Bobot × pengali), factor = Faktor Pemahaman yang dipakai
     * (1 bila rumus bentuk penilaian ini tanpa faktor). Nilai = base × factor.
     *
     * @return array{ratio: float, base: float, factor: float}
     */
    public function indicatorParts(Indicator $indicator, string $component, int $score, float $factor = 1.0): array
    {
        // Rumus bentuk penilaian ini (diatur admin per periode di halaman Indikator)
        $f = $this->formula($component);
        $this->maxIntervals ??= new \WeakMap;
        $max = $this->maxIntervals[$indicator] ??= $indicator->maxInterval();
        $level = min($score, $max);
        $ratio = match ($f['divisor']) {
            'level' => AssessmentComponent::levelValue($level) / 100,
            'max' => $level / $max,
            default => $level / $f['fixed'],
        };
        $weight = $f['weight'] ? $indicator->weightFor($component) : 1;
        $understanding = $f['oral'] ? ($indicator->usesOralFactor() ? $factor : ScoreRule::defaultFactor()) : 1;

        return ['ratio' => $ratio, 'base' => $ratio * $weight * $f['multiplier'], 'factor' => (float) $understanding];
    }

    /**
     * Hasil penilaian dosen per bentuk penilaian untuk satu tim: status (final / draft / belum) dan poin
     * yang diperoleh dari bobot maksimal komponen — memakai rumus yang sama dengan forTeam().
     *
     * @return Collection<int, array{component: string, label: string, role: string, status: string, points: float, max: float}>
     */
    public function componentSummary(Team $team): Collection
    {
        $team->loadMissing('assessments.scores');

        return collect($this->lecturerComponents())->map(function (string $component) use ($team) {
            $finals = $this->finalsFor($team, $component);
            $complete = ! $finals->contains(null);

            return [
                'component' => $component,
                'label' => config("capstone.components.{$component}.label"),
                'role' => config("capstone.components.{$component}.role"),
                'roles' => AssessmentComponent::rolesOf($component),
                // Draft dosen belum dihitung sebagai dinilai: hanya Simpan Final (status final) yang "sudah dinilai".
                'status' => $complete ? 'final' : 'belum',
                'points' => round($complete ? $finals->avg(fn (Assessment $a) => $this->assessmentPoints($a)) : 0, 2),
                'max' => $this->maxPoints($component),
            ];
        });
    }

    /**
     * Nilai per mahasiswa dalam satu tim. Bila semua komponen lengkap dan pembimbing mengisi Penyesuaian Nilai untuk
     * mahasiswa itu: total = nilai disesuaikan, system_total = nilai sistem, scale = disesuaikan ÷ sistem (pengali kolom
     * iGadis agar jumlahnya sama dengan nilai disesuaikan).
     *
     * @return array{rows: Collection, missing: list<string>, complete: bool}
     */
    public function forTeam(Team $team): array
    {
        $team->loadMissing(self::EAGER);
        $lecturer = $this->lecturerPoints($team);
        $missing = $lecturer['missing'];
        $hasPeerReview = $this->indicatorsFor('peer_review')->isNotEmpty();
        $averages = $team->activeUsers->mapWithKeys(fn (User $student) => [$student->id => $this->peerAverage($team, $student)]);
        if ($hasPeerReview && $averages->contains(null)) {
            $missing[] = 'peer_review';
        }
        $complete = $missing === [];

        $rows = $team->activeUsers->map(function (User $student) use ($team, $lecturer, $averages, $complete) {
            $average = $averages[$student->id];
            $row = $this->studentRow($student, $this->addPeerPoints($lecturer, $average)) + ['peer_complete' => $average !== null];
            $adjustment = $team->scoreAdjustments->firstWhere('student_id', $student->id);

            return $this->applyAdjustment($row, $adjustment, $complete);
        });

        return ['rows' => $rows, 'missing' => $missing, 'complete' => $complete];
    }

    /**
     * Poin dari penilaian dosen (berlaku untuk seluruh anggota tim). Dinilai beberapa penilai → poinnya dirata-rata.
     *
     * points = per CLO; cells = per bentuk penilaian per CLO (kolom ekspor iGadis); missing: belum final.
     *
     * @return array{points: array<int, float>, cells: array<string, array<int, float>>, missing: list<string>}
     */
    private function lecturerPoints(Team $team): array
    {
        $points = [];
        $cells = [];
        $missing = [];
        foreach ($this->lecturerComponents() as $component) {
            $finals = $this->finalsFor($team, $component);
            if ($finals->contains(null)) {
                $missing[] = $component;

                continue;
            }
            foreach ($finals as $assessment) {
                foreach ($assessment->scores as $score) {
                    $indicator = $this->indicatorById($score->indicator_id);
                    if (! $indicator) {
                        continue;
                    }
                    $value = $this->indicatorValue($indicator, $component, $score->score, $score->factor) / $finals->count();
                    $points[$indicator->clo_id] = ($points[$indicator->clo_id] ?? 0) + $value;
                    $cells[$component][$indicator->clo_id] = ($cells[$component][$indicator->clo_id] ?? 0) + $value;
                }
            }
        }

        return ['points' => $points, 'cells' => $cells, 'missing' => $missing];
    }

    /** Tambahkan poin peer review satu mahasiswa ke poin timnya; $average null = peer review belum lengkap. */
    private function addPeerPoints(array $lecturer, ?float $average): array
    {
        ['points' => $points, 'cells' => $cells] = $lecturer;
        foreach ($average === null ? [] : $this->indicatorsFor('peer_review') as $indicator) {
            $value = ($average / 100) * $indicator->weightFor('peer_review'); // nilai peer 0 / 50 / 65 / 75 / 90
            $points[$indicator->clo_id] = ($points[$indicator->clo_id] ?? 0) + $value;
            $cells['peer_review'][$indicator->clo_id] = ($cells['peer_review'][$indicator->clo_id] ?? 0) + $value;
        }

        return ['points' => $points, 'cells' => $cells];
    }

    /** Baris nilai satu mahasiswa menurut sistem (sebelum Penyesuaian Nilai). */
    private function studentRow(User $student, array $result): array
    {
        $points = $result['points'];
        $perClo = $this->clos()->mapWithKeys(fn (Clo $clo) => [$clo->code => [
            'points' => round($points[$clo->id] ?? 0, 2),
            'percent' => $clo->weight > 0 ? round(($points[$clo->id] ?? 0) / $clo->weight * 100, 2) : 0,
        ]]);

        return [
            'student' => $student,
            'clos' => $perClo,
            // Poin per bentuk penilaian per kode CLO (hanya bentuk penilaian yang sudah lengkap / peer review lengkap)
            'cells' => collect($result['cells'])->map(fn (array $byClo) => collect($byClo)->mapWithKeys(
                fn (float $value, int $cloId) => [$this->cloCode($cloId) => round($value, 4)]
            )->all())->all(),
            'system_total' => round($perClo->sum('points'), 2),
        ];
    }

    /** Terapkan Penyesuaian Nilai pembimbing; hanya berlaku bila nilai sistem tim sudah lengkap. */
    private function applyAdjustment(array $row, ?ScoreAdjustment $adjustment, bool $complete): array
    {
        $system = $row['system_total'];
        $adjusted = $complete && $adjustment ? round($adjustment->score, 2) : null;
        $total = $adjusted ?? $system;

        return $row + [
            'adjusted' => $adjusted,
            'adjustment' => $adjustment,
            'total' => $total,
            'grade' => $this->grade($total),
            'scale' => $adjusted !== null && $system > 0 ? $adjusted / $system : 1.0,
        ];
    }

    /**
     * Rata-rata nilai peer review yang diterima mahasiswa dari rekan setimnya (0–90), atau null bila belum semua rekan
     * mengisi semua aspek.
     */
    public function peerAverage(Team $team, User $student): ?float
    {
        $team->loadMissing(['activeUsers', 'peerReviews']);
        $expected = ($team->activeUsers->count() - 1) * count(config('capstone.peer_aspects'));
        $received = $team->peerReviews->where('reviewee_id', $student->id);

        return $expected > 0 && $received->count() >= $expected ? (float) $received->avg('score') : null;
    }

    /**
     * Penilaian final per penilai bentuk penilaian (null bila penilai tersebut belum final).
     *
     * @return Collection<int, ?Assessment>
     */
    public function finalsFor(Team $team, string $component): Collection
    {
        $finals = $team->assessments->where('component', $component)->where('status', 'final');
        $roles = AssessmentComponent::rolesOf($component);

        // Satu penilai: penilaian final mana pun untuk bentuk ini (data lama mungkin tanpa kecocokan peran).
        return count($roles) <= 1
            ? collect([$finals->first()])
            : collect($roles)->map(fn ($role) => $finals->firstWhere('assessor_role', $role))->values();
    }

    /** Total poin satu penilaian dosen (Σ nilai indikator), dari maksimal maxPoints(). */
    public function assessmentPoints(Assessment $assessment): float
    {
        $component = $assessment->component;
        $indicators = $this->indicatorsFor($component)->keyBy('id');

        return (float) $assessment->scores->sum(function (AssessmentScore $score) use ($component, $indicators) {
            $indicator = $indicators->get($score->indicator_id);

            return $indicator ? $this->indicatorValue($indicator, $component, $score->score, (float) $score->factor) : 0;
        });
    }

    /** Poin maksimal satu bentuk penilaian (total bobot indikatornya). */
    public function maxPoints(string $component): float
    {
        return round($this->indicatorsFor($component)->sum(fn (Indicator $i) => $i->weightFor($component)), 2);
    }

    public function grade(float $total): string
    {
        return $this->gradeInfo($total)['grade'];
    }

    /**
     * Indeks nilai dari nilai akhir (NSM 0–100): A bila NSM > 85, AB bila 75 < NSM ≤ 85, dst. (config capstone.grade_scale).
     *
     * @return array{grade: string, point: float, label: string}
     */
    public function gradeInfo(float $total): array
    {
        $scale = config('capstone.grade_scale');
        $step = collect($scale)->first(fn (array $s) => $s['above'] === null || $total > $s['above']) ?? end($scale);

        return ['grade' => $step['grade'], 'point' => (float) $step['point'], 'label' => $step['label']];
    }

    /** Ringkasan bobot master data untuk validasi F13 (total 100). */
    public function weightSummary(): array
    {
        $components = array_keys(config('capstone.components'));
        $cloTotal = $this->clos()->sum('weight');
        $byComponent = [];
        foreach ($components as $component) {
            $byComponent[$component] = [
                'clo' => round($this->clos()->sum(fn (Clo $c) => $c->weightFor($component)), 2),
                'indicator' => round($this->indicators()->sum(fn (Indicator $i) => $i->weightFor($component)), 2),
            ];
        }

        return ['clo_total' => round($cloTotal, 2), 'components' => $byComponent];
    }
}
