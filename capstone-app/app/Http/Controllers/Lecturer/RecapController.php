<?php

namespace App\Http\Controllers\Lecturer;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Period;
use App\Models\Team;
use App\Services\RecapExporter;
use App\Services\ScoreCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * F18 — Ekspor nilai iGadis per kelas (semua dosen): tombol "Ekspor iGadis" di halaman Penilaian membuka popup pilih
 * kelas, lalu nilai seluruh mahasiswa kelas itu (tim diterima periode aktif) diunduh dalam format template iGadis.
 * Satu baris per mahasiswa kelas tersebut (anggota lain tim yang berbeda kelas tidak ikut).
 */
class RecapController extends Controller
{
    public function export(Request $request, ScoreCalculator $calculator, RecapExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        $class = $request->query('kelas');
        if (! $exporter->classes(Period::active())->contains($class)) {
            return redirect()->route('dosen.assessments.index')->withErrors(['export' => 'Pilih kelas yang akan diekspor.']);
        }
        ActivityLog::record('export_recap', null, ['mode' => 'igadis', 'kelas' => $class]);
        // Format template iGadis; nilai yang belum lengkap dikosongkan.
        $name = 'nilai-capstone-igadis-'.str($class)->slug().'-'.now()->format('Ymd-His').'.xlsx';

        return response()->download($exporter->toIgadis($this->results($class, $calculator)), $name)->deleteFileAfterSend();
    }

    /** Hasil per tim yang punya anggota di kelas ini; baris dibatasi ke mahasiswa kelas tersebut. */
    private function results(string $class, ScoreCalculator $calculator): Collection
    {
        $period = Period::active();
        if (! $period) {
            return collect();
        }

        return Team::query()->where('period_id', $period->id)->where('status', 'diterima')
            ->whereHas('members', fn ($q) => $q->where('invite_status', 'diterima')->whereHas('user', fn ($u) => $u->where('class_name', $class)))
            ->with(ScoreCalculator::EAGER)->orderBy('name')->get()
            ->map(function (Team $team) use ($calculator, $class) {
                $result = $calculator->forTeam($team);
                $result['rows'] = $result['rows']->filter(fn (array $row) => $row['student']->class_name === $class)->values();

                return ['team' => $team] + $result;
            });
    }
}
