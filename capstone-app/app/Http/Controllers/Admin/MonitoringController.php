<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\AssessmentComponent;
use App\Models\OralRubricLevel;
use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\Team;
use App\Models\Topic;
use App\Models\User;
use App\Services\Reminders\PendingWork;
use App\Services\Reminders\ReminderQueue;
use App\Services\Reminders\ReminderSender;
use App\Services\ScoreCalculator;
use App\Services\TeamProgress;
use App\Services\TeamRegistration;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** F11 progres tim & dosen; F12 Report & Reminder (tab Dosen: penilaian + kirim reminder; tab Mahasiswa: dokumen & peer review). */
class MonitoringController extends Controller
{
    public const TABS = ['dosen' => 'Dosen', 'mahasiswa' => 'Mahasiswa'];

    /**
     * Monitoring progres tim (registrasi diterima): nama tim, topik final + asalnya (dosen/mandiri), dosen pembimbing &
     * penguji, log bimbingan, dan "Detail tim" (anggota, dokumen per milestone). Cari nama tim / nama anggota / judul
     * topik final; filter peminatan anggota tim.
     */
    public function progress(Request $request, TeamRegistration $registration, TeamProgress $progress): View
    {
        $period = Period::workspace()?->load('milestones');
        $teams = $period ? $this->progressTeams($request, $period)->paginate(25)->withQueryString() : null;
        if ($teams) {
            $progress->attachSummaries($teams->getCollection());
        }

        return view('admin.monitoring.progress', $registration->options($period) + [
            'period' => $period,
            'teams' => $teams,
            'peminatan' => (string) $request->query('peminatan'),
            'openTeam' => $request->integer('tim'),
            'students' => $period ? $registration->availableStudents($period) : collect(),
            'docMilestones' => $period?->milestones->where('kind', 'dokumen')->values() ?? collect(),
            'minLogbooks' => Period::minLogbooks($period),
        ]);
    }

    /** Query tim untuk progress(): pencarian, filter peminatan, relasi kartu detail, jumlah log, dan urutan. */
    private function progressTeams(Request $request, Period $period): Builder
    {
        $specialization = (string) $request->query('peminatan');
        $term = '%'.$request->string('q').'%';
        $logbooks = fn (string $status) => fn ($q) => $q->where('status', $status);

        $query = Team::query()->acceptedIn($period)
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $term)
                ->orWhereHas('members.user', fn ($u) => $u->where('name', 'like', $term))
                ->orWhereHas('finalTopic', fn ($t) => $t->where('title', 'like', $term))))
            ->when($specialization !== '', fn ($q) => $q->whereHas('members', fn ($m) => $m->where('invite_status', 'diterima')
                ->whereHas('user', fn ($u) => $u->where('specialization', $specialization))))
            ->with(['supervisor.lecturer.lecturerProfile', 'examiner.lecturer.lecturerProfile', ...TeamProgress::relations()])
            ->withCount([
                'logbooks as logbook_total',
                'logbooks as logbook_approved' => $logbooks('disetujui'),
                'logbooks as logbook_pending' => $logbooks('menunggu'),
                'logbooks as logbook_revision' => $logbooks('revisi'),
            ]);
        // Data tetap: bawaan kolom paling kiri (Nama tim) naik; kategori = status topik (dosen / mandiri / belum ada)
        Sorting::apply($query, $request, [
            'nama' => 'name',
            'terbaru' => 'created_at',
            'kategori' => fn ($q, $dir) => $q->orderBy(Topic::query()->select('source')->whereColumn('topics.id', 'teams.final_topic_id')->limit(1), $dir),
        ], 'nama');

        return $query;
    }

    /**
     * Halaman penilaian satu bentuk penilaian satu tim untuk admin (tombol Detail di Hasil Penilaian, Monitoring progres):
     * tabel penilaian dosen yang sama, tetapi hanya untuk dilihat. Bentuk yang dinilai pembimbing & penguji punya pilihan
     * penilai (?penilai=pembimbing|penguji).
     */
    public function assessment(Request $request, Team $team, string $component, ScoreCalculator $calculator): View
    {
        abort_unless(array_key_exists($component, config('capstone.components')) && config("capstone.components.{$component}.role") !== 'mahasiswa', 404);
        $roles = AssessmentComponent::rolesOf($component);
        $role = in_array($request->query('penilai'), $roles, true) ? $request->query('penilai') : ($roles[0] ?? 'pembimbing');
        $assessments = Assessment::query()->with('scores', 'assessor')->where('team_id', $team->id)->where('component', $component)->get();
        // Satu penilai: penilaian mana pun untuk bentuk ini; dua penilai: menurut peran penilai
        $assessment = count($roles) <= 1
            ? $assessments->sortByDesc(fn ($a) => $a->status === 'final')->first()
            : $assessments->firstWhere('assessor_role', $role);
        $assigned = $team->lecturers()->where('role', $role)->with('lecturer')->first()?->lecturer;

        return view('dosen.assessments.form', [
            'team' => $team->load('members.user', 'finalTopic'),
            'componentKey' => $component,
            'label' => config("capstone.components.{$component}.label"),
            'role' => $role,
            'roles' => $roles,
            'assessorName' => $assessment?->assessor?->name ?? $assigned?->name,
            'indicators' => $calculator->indicatorsFor($component)->load('rubric'),
            'oralLevels' => OralRubricLevel::query()->orderBy('level')->get(),
            'assessment' => $assessment,
            'scores' => $assessment?->scores->keyBy('indicator_id') ?? collect(),
            'window' => null,
            'viaQr' => false,
            'calculator' => $calculator,
            'adminView' => true,
        ]);
    }

    /**
     * Report & Reminder. Tab Dosen: penilaian per dosen + kirim reminder ke dosen terpilih. Tab Mahasiswa: dokumen yang
     * belum dikumpulkan & peer review yang belum diisi per mahasiswa (hanya laporan, tanpa reminder).
     * Riwayat pengiriman reminder ada di menu Log (tab Log Reminder).
     */
    public function assessments(Request $request, PendingWork $work): View
    {
        $period = Period::workspace();
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'dosen';
        $data = ['period' => $period, 'tab' => $tab, 'tabs' => self::TABS];

        return view('admin.monitoring.assessments', $data + ($tab === 'mahasiswa'
            ? ['students' => $period ? $work->incompleteStudentWork($period) : collect()]
            : ['rows' => $this->lecturerRows($period ? $work->incompleteAssessments($period) : collect()), 'lastSent' => $this->lastManualReminders($period)]));
    }

    /**
     * Baris tabel tab Dosen, satu per dosen: yang belum lengkap dulu, lalu urut nama. Peran & Status disaring langsung
     * di browser (data-filter-*), jadi semua dosen dikirim.
     *
     * @param  Collection  $assessments  hasil PendingWork::incompleteAssessments
     */
    private function lecturerRows(Collection $assessments): Collection
    {
        $rows = $assessments->groupBy(fn (array $r) => $r['lecturer']->id)
            ->map(fn (Collection $items) => $this->lecturerRow($items))
            ->sortBy(fn (array $r) => [$r['complete'], $r['lecturer']->name])
            ->values();
        // Nomor WA tiap dosen (waNumber) dibaca dari profil periode: muat sekaligus, bukan satu query per dosen.
        (new EloquentCollection($rows->pluck('lecturer')->all()))->loadMissing('lecturerProfile');

        return $rows;
    }

    private function lecturerRow(Collection $items): array
    {
        $missing = $items->where('done', false);
        $teamsAs = fn (string $role) => $items->where('role', $role)->pluck('team')->unique('id')->sortBy('name')->values();

        return [
            'lecturer' => $items->first()['lecturer'],
            'teams' => $items->pluck('team')->unique('id')->values(),
            'examTeams' => $teamsAs('penguji'),
            'superviseTeams' => $teamsAs('pembimbing'),
            // Kolom Komponen Penilaian: tiap bentuk penilaian yang menjadi tugas dosen ini → sudah dinilai / jumlah tim
            'components' => $items->groupBy('component')->map(fn ($rows) => ['done' => $rows->where('done', true)->count(), 'total' => $rows->count()]),
            'missing' => $missing->groupBy('component')->map->count(),
            'roles' => $items->pluck('role')->unique()->values(),
            // Modal Detail: satu baris per tim × peran, berisi status tiap bentuk penilaian
            'assignments' => $items->groupBy(fn (array $r) => $r['team']->id.'-'.$r['role'])->map(fn (Collection $rows) => [
                'team' => $rows->first()['team'],
                'role' => $rows->first()['role'],
                'components' => $rows->map(fn (array $r) => ['component' => $r['component'], 'done' => $r['done']])->values(),
            ])->sortBy(fn (array $a) => [$a['role'] === 'penguji' ? 0 : 1, mb_strtolower($a['team']->name)])->values(),
            'complete' => $missing->isEmpty(),
        ];
    }

    /** Waktu reminder manual terakhir per dosen (id dosen => waktu). */
    private function lastManualReminders(?Period $period): Collection
    {
        return ReminderDispatch::query()->where('period_id', $period?->id)->where('trigger', 'manual')
            ->selectRaw('lecturer_id, max(created_at) as at')->groupBy('lecturer_id')->pluck('at', 'lecturer_id');
    }

    public function remind(Request $request, ReminderQueue $queue, ReminderSender $sender): RedirectResponse
    {
        $data = $request->validate([
            'lecturer_ids' => ['required', 'array', 'min:1'],
            'lecturer_ids.*' => [User::lecturerRule(active: false)],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['in:email,whatsapp'],
        ], [
            'lecturer_ids.required' => 'Pilih minimal satu dosen.',
            'channels.required' => 'Pilih minimal satu kanal pengiriman.',
        ]);

        $count = $queue->queueManual(User::query()->whereIn('id', $data['lecturer_ids'])->get(), $data['channels'], $request->user());
        if (! $count) {
            return back()->with('status', 'Tidak ada komponen nilai yang belum diisi untuk dosen terpilih.');
        }

        // REMINDER_SENDER=app: langsung dikirim (WhatsApp lewat Fonnte, email lewat SMTP)
        if ($sender->enabled()) {
            $result = $sender->sendQueued();

            return back()->with('status', "{$result['sent']} pengingat terkirim".($result['failed'] ? ", {$result['failed']} gagal" : '').'. Rincian di menu Log → Log Reminder.');
        }

        return back()->with('status', "{$count} pengingat masuk antrean pengiriman. Status kirim tercatat di menu Log → Log Reminder.");
    }
}
