<?php

namespace App\Http\Controllers\Lecturer;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\AssessmentComponent;
use App\Models\AssessmentWindow;
use App\Models\OralRubricLevel;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Services\AssessmentRecorder;
use App\Services\RecapExporter;
use App\Services\Reminders\PendingWork;
use App\Services\ScoreCalculator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * F47 / F58 / F59 / F60 — penilaian berbasis rubrik oleh pembimbing & penguji. Formulir berupa tabel rubrik (master data
 * penilaian admin, seperti Rubrik Dokumen): dosen mencentang indikator — satu per satu, beberapa, atau satu CLO sekaligus —
 * lalu memilih skor (dan pemahaman lisan) dan "Simpan Draft" atau "Simpan Final" (scores), atau "Hapus pilihan"
 * (destroyScores) untuk mengosongkan skornya. Draft = belum dinilai (belum masuk rekap, tidak terlihat mahasiswa, tetap
 * kena reminder). Simpan Final hanya bila semua indikator sudah dinilai → status "final": sudah dinilai, masuk rekap &
 * terlihat mahasiswa. Mengubah / menghapus skor lewat Simpan Draft atau Hapus pilihan mengembalikannya ke draft.
 * Feedback lewat update(). Penyimpanan skor ada di AssessmentRecorder.
 */
class AssessmentController extends Controller
{
    public function __construct(
        private readonly ScoreCalculator $calculator,
        private readonly AssessmentRecorder $recorder,
    ) {}

    public function index(Request $request, PendingWork $work, RecapExporter $exporter): View
    {
        $period = Period::active();
        $rows = $period ? $work->incompleteAssessments($period, $request->user()->id) : collect();
        // Info tim di tiap baris: anggota & jenis topik final
        EloquentCollection::make($rows->pluck('team')->unique('id')->values())->load(['members.user', 'finalTopic']);

        // Tab = bentuk penilaian yang menjadi wewenang dosen (urutan bentuk penilaian); ?komponen= memilih tab, bawaan tab pertama.
        // Hanya bentuk penilaian yang dinilai peran dosen ini (pembimbing saja → tanpa penilaian penguji, dan sebaliknya).
        $roles = $request->user()->lecturerRoles();
        $components = collect(array_keys(config('capstone.components')))->intersect($rows->pluck('component'))
            ->filter(fn ($c) => array_intersect(AssessmentComponent::rolesOf($c), $roles) !== [])->values();
        $active = $components->contains($request->query('komponen')) ? $request->query('komponen') : $components->first();
        $activeRows = $rows->where('component', $active);

        return view('dosen.assessments.index', [
            'scores' => $active ? $this->finalScores($request->user(), $active, $activeRows->pluck('team.id')) : collect(),
            'components' => $components,
            'active' => $active,
            // Sisa tim yang belum lengkap dinilai per bentuk penilaian (angka di tab)
            'pendingCounts' => $rows->where('done', false)->countBy('component'),
            // Tim pada tab aktif: belum lengkap dulu, lalu urut nama
            'rows' => $activeRows->sortBy(fn ($r) => [$r['done'], mb_strtolower($r['team']->name)])->values(),
            'window' => $period && $active ? $period->assessmentWindows()->where('component', $active)->first() : null,
            // Popup Ekspor iGadis: kelas mahasiswa tim diterima periode aktif
            'igadisClasses' => $exporter->classes($period),
        ]);
    }

    /**
     * Kolom Nilai: nilai penilaian final dosen ini per tim pada skala 0–100 (Σ nilai indikator ÷ total bobot bentuk
     * penilaian × 100), sama dengan tampilan mahasiswa dan kolom Rekap Penilaian / iGadis.
     *
     * @return Collection<int, float> id tim => nilai
     */
    private function finalScores(User $assessor, string $component, Collection $teamIds): Collection
    {
        $max = $this->calculator->maxPoints($component);

        return Assessment::query()->with('scores')->where('component', $component)->where('assessor_id', $assessor->id)
            ->where('status', 'final')->whereIn('team_id', $teamIds)->get()
            ->mapWithKeys(fn (Assessment $a) => [$a->team_id => $max > 0
                ? round(round($this->calculator->assessmentPoints($a), 2) / $max * 100, 2) : 0.0]);
    }

    public function edit(Request $request, Team $team, string $component): View
    {
        $role = $this->authorizeComponent($request, $team, $component);
        $assessment = $this->recorder->find($team, $component, $request->user());

        return view('dosen.assessments.form', [
            'team' => $team->load('members.user', 'finalTopic'),
            'componentKey' => $component,
            'label' => config("capstone.components.{$component}.label"),
            'role' => $role,
            'indicators' => $this->calculator->indicatorsFor($component)->load('rubric'),
            'oralLevels' => OralRubricLevel::query()->orderBy('level')->get(),
            'assessment' => $assessment,
            'scores' => $assessment?->scores->keyBy('indicator_id') ?? collect(),
            'window' => $this->window($team, $component),
            'viaQr' => $request->input('via') === 'qr',
            'calculator' => $this->calculator,
        ]);
    }

    /**
     * Simpan Draft / Simpan Final dari tabel penilaian: interval (0 … interval maksimum indikator = banyaknya poin
     * rubrik) dan, untuk indikator berskema lisan, level pemahaman lisan per baris — scores[indicator_id][score|oral_level].
     * Interval kosong = skor indikator itu dikosongkan. Simpan Final ditolak bila masih ada indikator yang belum dinilai.
     * Simpan otomatis dari browser (autosave) ditangani autosave().
     */
    public function scores(Request $request, Team $team, string $component): RedirectResponse|JsonResponse
    {
        $role = $this->authorizeComponent($request, $team, $component);
        $indicators = $this->calculator->indicatorsFor($component)->keyBy('id');
        ['rows' => $rows, 'errors' => $errors] = $this->recorder->parseScores((array) $request->input('scores', []), $component, $indicators);
        if ($request->boolean('autosave')) {
            return $this->autosave($request, $team, $component, $role, $rows, $indicators);
        }

        $final = $request->input('mode') === 'final';
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        if (! $final && $rows === []) {
            throw ValidationException::withMessages(['scores' => 'Isi interval minimal satu indikator.']);
        }
        // Satu transaksi: Simpan Final yang ditolak tidak meninggalkan draft baru
        DB::transaction(fn () => $this->recorder->saveScores(
            $this->recorder->findOrCreate($team, $component, $request->user(), $role, $this->channel($request)), $rows, $indicators, $final));

        $filled = array_filter($rows);
        ActivityLog::record($final ? 'finalize_assessment' : 'score_indicators', $team, ['component' => $component,
            'scores' => collect($filled)->mapWithKeys(fn ($v, $id) => [$indicators[$id]->code => $v['score']])->all()]);

        return back()->with('status', ($filled ? count($filled).' indikator tersimpan. ' : '').($final
            ? 'Penilaian disimpan final: sudah dinilai dan terlihat oleh mahasiswa.'
            : 'Disimpan sebagai draft: belum dinilai sampai Submit Final.'));
    }

    /**
     * Simpan otomatis setiap kali interval / lisan diubah: selalu draft. Baris yang belum lengkap (mis. interval sudah
     * dipilih tetapi pemahaman lisan belum) dilewati tanpa galat; jawaban berupa JSON.
     */
    private function autosave(Request $request, Team $team, string $component, string $role, array $rows, Collection $indicators): JsonResponse
    {
        $existing = $this->recorder->find($team, $component, $request->user());
        if (! $existing && array_filter($rows) === []) {
            // Belum ada penilaian dan belum ada interval terisi: tidak perlu membuat draft kosong
            return response()->json(['status' => 'none', 'scored' => [], 'total' => $indicators->count(), 'saved_at' => null]);
        }
        $wasFinal = $existing?->status === 'final';
        $assessment = $existing ?? $this->recorder->findOrCreate($team, $component, $request->user(), $role, $this->channel($request));
        $this->recorder->saveScores($assessment, $rows, $indicators, false);

        return response()->json([
            'status' => $assessment->status,
            'was_final' => $wasFinal,
            'scored' => $assessment->scores()->pluck('indicator_id'),
            'total' => $indicators->count(),
            'saved_at' => now()->format('H:i'),
        ]);
    }

    /** Hapus pilihan: kosongkan skor indikator yang dicentang; penilaian kembali menjadi draft (belum dinilai). */
    public function destroyScores(Request $request, Team $team, string $component): RedirectResponse
    {
        $this->authorizeComponent($request, $team, $component);
        $indicators = $this->calculator->indicatorsFor($component);
        $data = $request->validate([
            'indicator_ids' => ['required', 'array', 'min:1'],
            'indicator_ids.*' => ['integer', 'distinct', Rule::in($indicators->pluck('id')->all())],
        ], ['indicator_ids.required' => 'Centang indikator yang skornya akan dihapus.']);

        $assessment = $this->recorder->find($team, $component, $request->user());
        $deleted = $assessment ? $this->recorder->clearScores($assessment, $data['indicator_ids']) : 0;
        ActivityLog::record('unscore_indicators', $team, ['component' => $component, 'indicators' => $indicators->whereIn('id', $data['indicator_ids'])->pluck('code')->all()]);

        return back()->with('status', $deleted ? "Skor {$deleted} indikator dihapus." : 'Indikator yang dipilih belum memiliki skor.');
    }

    /** Simpan feedback untuk tim (opsional); status penilaian tidak berubah. */
    public function update(Request $request, Team $team, string $component): RedirectResponse
    {
        $role = $this->authorizeComponent($request, $team, $component);
        $data = $request->validate(['feedback' => ['nullable', 'string', 'max:5000']]);

        $this->recorder->findOrCreate($team, $component, $request->user(), $role, $this->channel($request))
            ->update(['feedback' => $data['feedback'] ?? null]);
        ActivityLog::record('feedback_assessment', $team, ['component' => $component]);

        return back()->with('status', 'Feedback disimpan.');
    }

    /** Penilaian dibuka dari QR tim atau dari menu. */
    private function channel(Request $request): string
    {
        return $request->input('via') === 'qr' ? 'qr' : 'web';
    }

    private function window(Team $team, string $component): ?AssessmentWindow
    {
        return AssessmentWindow::query()->where('period_id', $team->period_id)->where('component', $component)->first();
    }

    /** F59 — dosen hanya menilai tim & tahap yang menjadi kewenangannya. */
    private function authorizeComponent(Request $request, Team $team, string $component): string
    {
        abort_unless(array_key_exists($component, config('capstone.components')) && $component !== 'peer_review', 404);
        $role = $team->lecturerRole($request->user());
        abort_unless($role && in_array($role, AssessmentComponent::rolesOf($component), true), 403, 'Komponen ini bukan kewenangan Anda untuk tim tersebut.');

        // Jadwal penilaian hanya pengingat: setelah tenggat tetap dapat dinilai; sebelum dibuka belum dapat diisi.
        if (! $request->isMethod('get')) {
            $window = $this->window($team, $component);
            if ($window && ! $window->isOpen()) {
                throw ValidationException::withMessages(['window' => 'Jendela penilaian '.$window->label().' belum dibuka.']);
            }
        }

        // Minimal log bimbingan tidak mengunci penilaian sidang; syarat itu hanya untuk pengumpulan Laporan Akhir &
        // Materi Presentasi (Milestone::LOGBOOK_GATED_TYPES).

        return $role;
    }
}
