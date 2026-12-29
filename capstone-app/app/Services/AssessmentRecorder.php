<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\Indicator;
use App\Models\OralRubricLevel;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F47 / F58 — menyimpan penilaian dosen (satu penilaian = tim × bentuk penilaian × penilai) beserta skor tiap indikator.
 * Draft = belum dinilai; final hanya bila semua indikator sudah dinilai.
 */
class AssessmentRecorder
{
    public function find(Team $team, string $component, User $assessor): ?Assessment
    {
        return Assessment::query()->with('scores')->where('team_id', $team->id)->where('component', $component)
            ->where('assessor_id', $assessor->id)->first();
    }

    /** Penilaian dosen ini, dibuat sebagai draft bila belum ada. $channel = qr | web. */
    public function findOrCreate(Team $team, string $component, User $assessor, string $role, string $channel): Assessment
    {
        return Assessment::query()->firstOrCreate(
            ['team_id' => $team->id, 'component' => $component, 'assessor_id' => $assessor->id],
            ['assessor_role' => $role, 'status' => 'draft', 'channel' => $channel]
        );
    }

    /**
     * Ubah isian formulir scores[indicator_id][score|oral_level] menjadi baris skor. Interval kosong → null (skor
     * dikosongkan); isian yang tidak valid atau belum lengkap masuk ke errors dan tidak ikut disimpan.
     *
     * @param  Collection<int, Indicator>  $indicators  indikator bentuk penilaian, dengan kunci id
     * @return array{rows: array<int, ?array{score: int, oral_level: ?int, factor: float|int}>, errors: array<string, string>}
     */
    public function parseScores(array $input, string $component, Collection $indicators): array
    {
        $factors = OralRubricLevel::query()->pluck('factor', 'level');
        $rows = [];
        $errors = [];
        foreach ($input as $id => $row) {
            $indicator = $indicators->get((int) $id);
            if (! $indicator || ! is_array($row)) {
                continue;
            }
            $score = $row['score'] ?? null;
            if ($score === null || $score === '') {
                $rows[$indicator->id] = null;

                continue;
            }
            $max = $indicator->maxInterval();
            if (! ctype_digit((string) $score) || (int) $score > $max) {
                $errors["scores.{$indicator->id}.score"] = "Interval {$indicator->code} harus 0–{$max}.";

                continue;
            }
            // Pemahaman lisan wajib untuk indikator lisan yang dinilai (interval 0 = tidak mengumpulkan, tanpa lisan).
            $needsOral = $indicator->usesOralFactor($component) && (int) $score > 0;
            $oral = (int) ($row['oral_level'] ?? 0);
            if ($needsOral && ! $factors->has($oral)) {
                $errors["scores.{$indicator->id}.oral_level"] = "Pilih pemahaman lisan untuk {$indicator->code}.";

                continue;
            }
            $rows[$indicator->id] = [
                'score' => (int) $score,
                'oral_level' => $needsOral ? $oral : null,
                'factor' => $needsOral ? (float) $factors[$oral] : 1,
            ];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Simpan baris skor hasil parseScores(). $final = Submit Final: ditolak (seluruhnya batal) bila masih ada indikator
     * yang belum dinilai. Selain itu penilaian kembali menjadi draft.
     *
     * @param  Collection<int, Indicator>  $indicators
     */
    public function saveScores(Assessment $assessment, array $rows, Collection $indicators, bool $final): void
    {
        DB::transaction(function () use ($assessment, $rows, $indicators, $final) {
            foreach ($rows as $indicatorId => $values) {
                $values === null
                    ? $assessment->scores()->where('indicator_id', $indicatorId)->delete()
                    : $assessment->scores()->updateOrCreate(['indicator_id' => $indicatorId], $values);
            }
            if ($final) {
                $this->ensureComplete($assessment, $indicators);
            }
            $this->markStatus($assessment, $final);
        });
    }

    /** Kosongkan skor indikator terpilih; penilaian kembali menjadi draft. @return int jumlah skor yang dihapus */
    public function clearScores(Assessment $assessment, array $indicatorIds): int
    {
        return DB::transaction(function () use ($assessment, $indicatorIds) {
            $deleted = $assessment->scores()->whereIn('indicator_id', $indicatorIds)->delete();
            if ($deleted) {
                $this->markStatus($assessment, false);
            }

            return $deleted;
        });
    }

    private function ensureComplete(Assessment $assessment, Collection $indicators): void
    {
        $scored = $assessment->scores()->pluck('indicator_id');
        $missing = $indicators->reject(fn (Indicator $i) => $scored->contains($i->id))->count();
        if ($missing > 0) {
            throw ValidationException::withMessages(['scores' => "Submit Final hanya bisa dilakukan setelah semua indikator dinilai. Masih ada {$missing} indikator yang belum dinilai."]);
        }
    }

    private function markStatus(Assessment $assessment, bool $final): void
    {
        $assessment->update($final
            ? ['status' => 'final', 'submitted_at' => now()]
            : ['status' => 'draft', 'submitted_at' => null]);
    }
}
