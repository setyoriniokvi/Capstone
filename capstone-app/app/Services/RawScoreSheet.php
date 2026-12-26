<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentComponent;
use App\Models\Clo;
use App\Models\Indicator;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Raw Data Penilaian — rincian nilai sebelum direkap, per CLO atau per indikator. Rumusnya milik ScoreCalculator;
 * kelas ini hanya menyusun rinciannya. Hanya penilaian final yang dihitung.
 */
class RawScoreSheet
{
    public function __construct(private readonly ScoreCalculator $calculator) {}

    /**
     * Kolom Raw Data Penilaian: setiap bentuk penilaian (urut konfigurasi, termasuk peer review) dengan CLO yang punya
     * indikator berbobot pada bentuk itu.
     *
     * oral[kode CLO] = ada indikator CLO itu yang memakai Faktor Lisan pada bentuk ini (kolom Lisan hanya tampil bila ya).
     *
     * @return Collection<string, array{label: string, peer: bool, clos: list<string>, igadis: array<string, ?string>, oral: array<string, bool>}>
     */
    public function columns(): Collection
    {
        return collect(config('capstone.components'))->map(function (array $meta, string $component) {
            $indicators = $this->calculator->indicatorsFor($component);
            $clos = $this->calculator->clos()->whereIn('id', $indicators->pluck('clo_id')->unique());

            return [
                'label' => $meta['label'],
                'peer' => AssessmentComponent::isPeerKey($component),
                'clos' => $clos->pluck('code')->values()->all(),
                // Kode CLO iGadis (PLOxx-CLOyy) per kode CLO capstone
                'igadis' => $clos->pluck('igadis_code', 'code')->all(),
                'oral' => $clos->mapWithKeys(fn (Clo $clo) => [$clo->code => $indicators
                    ->contains(fn (Indicator $i) => $i->clo_id === $clo->id && $i->usesOralFactor($component))])->all(),
            ];
        })->filter(fn (array $c) => $c['clos'] !== []);
    }

    /**
     * Raw Data Penilaian satu tim, per mahasiswa. Bentuk penilaian dosen (hanya penilaian final; beberapa penilai dirata-rata):
     *   per CLO  base (Σ nilai indikator sebelum Faktor Pemahaman), lisan (faktor efektif = total ÷ base), total (Σ nilai indikator)
     *   total    Σ total CLO
     * Peer review (per mahasiswa, bila lengkap): per CLO average (rata-rata nilai 0–90) dan total = (rata-rata ÷ 100) × bobot; total Σ.
     *
     * @return Collection<int, array{student: User, components: array<string, array{ready: bool, clos: array, total: float}>}>
     */
    public function byClo(Team $team): Collection
    {
        $team->loadMissing(['activeUsers', 'assessments.scores']);
        [$peerComponents, $lecturerComponents] = $this->columns()->partition(fn (array $column) => $column['peer']);
        $teamComponents = $lecturerComponents->map(fn (array $column, string $component) => $this->lecturerCells($team, $component))->all();

        return $team->activeUsers->map(function (User $student) use ($team, $teamComponents, $peerComponents) {
            $average = $peerComponents->isEmpty() ? null : $this->calculator->peerAverage($team, $student);

            return [
                'student' => $student,
                'components' => $teamComponents + $peerComponents->map(fn (array $column, string $component) => $this->peerCells($component, $average))->all(),
            ];
        });
    }

    /** @return array{ready: bool, clos: array<string, array{base: float, total: float, lisan: ?float}>, total: float} */
    private function lecturerCells(Team $team, string $component): array
    {
        $finals = $this->calculator->finalsFor($team, $component);
        if ($finals->contains(null)) {
            return ['ready' => false, 'clos' => [], 'total' => 0.0];
        }
        $clos = [];
        foreach ($finals as $assessment) {
            foreach ($assessment->scores as $score) {
                $indicator = $this->calculator->indicatorById($score->indicator_id);
                if (! $indicator || $indicator->weightFor($component) <= 0) {
                    continue;
                }
                $parts = $this->calculator->indicatorParts($indicator, $component, $score->score, (float) $score->factor);
                $code = $this->calculator->cloCode($indicator->clo_id);
                $clos[$code]['base'] = ($clos[$code]['base'] ?? 0) + $parts['base'] / $finals->count();
                $clos[$code]['total'] = ($clos[$code]['total'] ?? 0) + $parts['base'] * $parts['factor'] / $finals->count();
            }
        }
        foreach ($clos as $code => $cell) {
            $clos[$code]['lisan'] = $cell['base'] > 0 ? $cell['total'] / $cell['base'] : null;
        }

        return ['ready' => true, 'clos' => $clos, 'total' => array_sum(array_column($clos, 'total'))];
    }

    /** @return array{ready: bool, clos: array<string, array{average: float, total: float}>, total: float} */
    private function peerCells(string $component, ?float $average): array
    {
        $clos = [];
        foreach ($average === null ? [] : $this->calculator->indicatorsFor($component) as $indicator) {
            $code = $this->calculator->cloCode($indicator->clo_id);
            $clos[$code]['average'] = $average;
            $clos[$code]['total'] = ($clos[$code]['total'] ?? 0) + ($average / 100) * $indicator->weightFor($component);
        }

        return ['ready' => $average !== null, 'clos' => $clos, 'total' => array_sum(array_column($clos, 'total'))];
    }

    /**
     * Raw Data per indikator untuk satu bentuk penilaian (kolom = indikator berbobot pada bentuk itu, urut kode).
     * Per mahasiswa per indikator: doc = nilai dokumen 0–100 (nilai level; peer review: rata-rata nilai 0–90),
     * level = tingkat rubrik (null bila beberapa penilai / peer review), oral = Faktor Pemahaman (null bila tanpa lisan),
     * value = nilai indikator (= doc ÷ 100 × bobot × lisan). ready = false bila belum final (peer review: belum
     * lengkap untuk mahasiswa ini). Penilaian dosen berlaku per tim, sehingga sama untuk seluruh anggota.
     *
     * @return Collection<int, array{student: User, ready: bool, cells: array<int, array{doc: float, level: ?int, oral: ?float, value: float}>, total: float}>
     */
    public function byIndicator(Team $team, string $component): Collection
    {
        $team->loadMissing(['activeUsers', 'assessments.scores']);
        $row = fn (User $student, ?array $cells) => [
            'student' => $student,
            'ready' => $cells !== null,
            'cells' => $cells ?? [],
            'total' => array_sum(array_column($cells ?? [], 'value')),
        ];

        if (AssessmentComponent::isPeerKey($component)) {
            return $team->activeUsers->map(fn (User $student) => $row($student, $this->peerIndicatorCells($component, $this->calculator->peerAverage($team, $student))));
        }
        $cells = $this->lecturerIndicatorCells($team, $component);

        return $team->activeUsers->map(fn (User $student) => $row($student, $cells));
    }

    /** @return array<int, array{doc: float, level: null, oral: null, value: float}>|null null = peer review belum lengkap */
    private function peerIndicatorCells(string $component, ?float $average): ?array
    {
        return $average === null ? null : $this->calculator->indicatorsFor($component)->mapWithKeys(fn (Indicator $indicator) => [$indicator->id => [
            'doc' => $average, 'level' => null, 'oral' => null, 'value' => ($average / 100) * $indicator->weightFor($component),
        ]])->all();
    }

    /** @return array<int, array{doc: float, level: ?int, oral: ?float, value: float}>|null null = penilaian belum final */
    private function lecturerIndicatorCells(Team $team, string $component): ?array
    {
        $finals = $this->calculator->finalsFor($team, $component);
        if ($finals->contains(null)) {
            return null;
        }
        $cells = [];
        foreach ($this->calculator->indicatorsFor($component) as $indicator) {
            $parts = $finals->map(function (Assessment $assessment) use ($indicator, $component) {
                $score = $assessment->scores->firstWhere('indicator_id', $indicator->id);

                return $score ? ['level' => (int) $score->score] + $this->calculator->indicatorParts($indicator, $component, $score->score, (float) $score->factor) : null;
            })->filter();
            if ($parts->isEmpty()) {
                continue;
            }
            $cells[$indicator->id] = [
                'doc' => (float) $parts->avg(fn (array $p) => $p['ratio'] * 100),
                'level' => $parts->count() === 1 ? $parts->first()['level'] : null,
                'oral' => $indicator->usesOralFactor($component) ? (float) $parts->avg('factor') : null,
                'value' => (float) $parts->avg(fn (array $p) => $p['base'] * $p['factor']),
            ];
        }

        return $cells;
    }
}
