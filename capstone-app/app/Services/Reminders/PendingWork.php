<?php

namespace App\Services\Reminders;

use App\Models\AssessmentComponent;
use App\Models\Logbook;
use App\Models\Period;
use App\Models\Team;
use App\Models\TopicApplication;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * F12, F49 — pekerjaan yang belum selesai pada satu periode: penilaian, approval log bimbingan & approval pelamar topik
 * (dosen), serta dokumen & peer review (mahasiswa). Hanya membaca data; pengirimannya diatur ReminderQueue.
 */
class PendingWork
{
    /**
     * Pekerjaan dosen yang belum selesai dan punya deadline, dikelompokkan per dosen (bahan reminder).
     *
     * @return Collection<int, array{type: string, ref: string, lecturer: User, title: string, deadline: ?CarbonInterface, items: list<string>, url: string}>
     */
    public function lecturerJobs(?Period $period, ?int $lecturerId = null): Collection
    {
        if (! $period) {
            return collect();
        }

        return $this->assessmentJobs($period, $lecturerId)
            ->concat($this->logbookJobs($period, $lecturerId))
            ->concat($this->applicantJobs($period, $lecturerId))
            ->values();
    }

    /**
     * Ringkasan seluruh penilaian yang belum diisi satu dosen, tanpa deadline (reminder manual saat jadwal pengisian
     * nilai belum diatur). Null bila semua sudah dinilai.
     */
    public function manualAssessmentJob(Period $period, User $lecturer): ?array
    {
        $rows = $this->incompleteAssessments($period, $lecturer->id)->where('done', false);
        if ($rows->isEmpty()) {
            return null;
        }

        return [
            'type' => 'penilaian',
            'ref' => "manual:{$period->id}:{$lecturer->id}",
            'lecturer' => $lecturer,
            'title' => 'Pengisian nilai',
            'deadline' => null,
            'items' => $rows->map(fn ($r) => "{$r['team']->name} · ".config("capstone.components.{$r['component']}.label"))->values()->all(),
            'url' => route('dosen.assessments.index'),
        ];
    }

    /** F12 — komponen nilai yang belum diisi per dosen, tanpa memandang jendela waktu. */
    public function incompleteAssessments(Period $period, ?int $lecturerId = null): Collection
    {
        $rows = collect();
        $components = collect(AssessmentComponent::lecturerConfig());

        $teams = Team::query()->acceptedIn($period)
            ->with(['lecturers.lecturer', 'assessments' => fn ($q) => $q->where('status', 'final')])
            ->get();

        foreach ($teams as $team) {
            // Bentuk penilaian dengan dua penilai menghasilkan satu baris untuk pembimbing dan satu untuk penguji.
            foreach ($components as $component => $meta) {
                foreach ($meta['roles'] as $role) {
                    $assignment = $team->lecturers->firstWhere('role', $role);
                    if (! $assignment || ($lecturerId && $assignment->lecturer_id !== $lecturerId)) {
                        continue;
                    }
                    $done = $team->assessments->contains(fn ($a) => $a->component === $component && $a->assessor_id === $assignment->lecturer_id);
                    $rows->push([
                        'lecturer' => $assignment->lecturer,
                        'team' => $team,
                        'component' => $component,
                        'role' => $role,
                        'done' => $done,
                    ]);
                }
            }
        }

        return $rows;
    }

    /**
     * Report & Reminder, tab Mahasiswa — satu baris per anggota tim yang diterima:
     *  - documents: milestone Dokumen yang sudah dibuka (starts_at lewat) tetapi belum dikumpulkan timnya (dokumen milik tim);
     *  - peer review: rekan setim yang sudah dinilai lengkap (semua aspek) / jumlah rekan. Peer review terbuka sepanjang periode.
     * Lengkap = tidak ada dokumen tertunda dan semua rekan sudah dinilai.
     *
     * @return Collection<int, array{student: User, team: Team, leader: bool, documents: Collection, peer_done: int, peer_total: int, complete: bool}>
     */
    public function incompleteStudentWork(Period $period, ?CarbonInterface $now = null): Collection
    {
        $now ??= now();
        $milestones = $period->milestones()->where('kind', 'dokumen')->where('starts_at', '<=', $now)->orderBy('due_at')->get();
        $aspects = count(config('capstone.peer_aspects'));

        $teams = Team::query()->acceptedIn($period)
            ->with(['members' => fn ($m) => $m->where('invite_status', 'diterima')->orderByDesc('is_leader'), 'members.user',
                'documents' => fn ($q) => $q->where('state', 'aktif')->select('id', 'team_id', 'milestone_id'),
                'peerReviews:id,team_id,reviewer_id,reviewee_id,aspect'])
            ->get();

        return $teams->flatMap(function (Team $team) use ($milestones, $aspects) {
            $missing = $milestones->reject(fn ($m) => $team->documents->contains('milestone_id', $m->id))->values();
            $mates = max(0, $team->members->count() - 1);

            return $team->members->filter(fn ($member) => $member->user)->map(function ($member) use ($team, $missing, $mates, $aspects) {
                $reviewed = $team->peerReviews->where('reviewer_id', $member->user_id)->groupBy('reviewee_id')
                    ->filter(fn ($rows) => $aspects > 0 && $rows->count() >= $aspects)->count();

                return [
                    'student' => $member->user,
                    'team' => $team,
                    'leader' => (bool) $member->is_leader,
                    'documents' => $missing,
                    'peer_done' => min($reviewed, $mates),
                    'peer_total' => $mates,
                    'complete' => $missing->isEmpty() && $reviewed >= $mates,
                ];
            });
        })->sortBy(fn ($r) => [$r['complete'], mb_strtolower($r['student']->name)])->values();
    }

    private function assessmentJobs(Period $period, ?int $lecturerId): Collection
    {
        $windows = $period->assessmentWindows()->get()->keyBy('component');

        return $this->incompleteAssessments($period, $lecturerId)
            ->where('done', false)
            ->filter(fn ($row) => $windows->has($row['component']))
            ->groupBy(fn ($row) => $row['component'].':'.$row['lecturer']->id)
            ->map(function (Collection $rows) use ($period, $windows) {
                $first = $rows->first();
                $label = config("capstone.components.{$first['component']}.label");

                return [
                    'type' => 'penilaian',
                    'component' => $first['component'],
                    'ref' => "penilaian:{$period->id}:{$first['component']}:{$first['lecturer']->id}",
                    'lecturer' => $first['lecturer'],
                    'title' => "Pengisian nilai {$label}",
                    'deadline' => $windows[$first['component']]->due_at,
                    'items' => $rows->map(fn ($r) => $r['team']->name)->values()->all(),
                    'url' => route('dosen.assessments.index', ['komponen' => $first['component']]),
                ];
            })->values();
    }

    private function logbookJobs(Period $period, ?int $lecturerId): Collection
    {
        $milestone = $period->milestones()->where('kind', 'bimbingan')->orderByDesc('due_at')->first();
        if (! $milestone) {
            return collect();
        }

        return Logbook::query()->where('status', 'menunggu')
            ->whereHas('team', fn ($q) => $q->where('period_id', $period->id))
            ->with('team.supervisor.lecturer')
            ->get()
            ->filter(fn (Logbook $l) => $l->team->supervisor && (! $lecturerId || $l->team->supervisor->lecturer_id === $lecturerId))
            ->groupBy(fn (Logbook $l) => $l->team->supervisor->lecturer_id)
            ->map(function (Collection $logs) use ($milestone) {
                $lecturer = $logs->first()->team->supervisor->lecturer;

                return [
                    'type' => 'approval_logbook',
                    'ref' => "approval_logbook:{$milestone->id}:{$lecturer->id}",
                    'lecturer' => $lecturer,
                    'title' => 'Approval log bimbingan',
                    'deadline' => $milestone->due_at,
                    'items' => $logs->groupBy('team_id')->map(fn ($g) => "{$g->first()->team->name} · {$g->count()} log menunggu")->values()->all(),
                    'url' => route('dosen.logbooks.index'),
                ];
            })->values();
    }

    private function applicantJobs(Period $period, ?int $lecturerId): Collection
    {
        $milestone = $period->milestones()->where('kind', 'apply_topik_dosen')->orderByDesc('due_at')->first();
        if (! $milestone) {
            return collect();
        }

        return TopicApplication::query()->where('status', 'menunggu')
            ->whereHas('topic', fn ($q) => $q->where('period_id', $period->id)->when($lecturerId, fn ($q) => $q->where('lecturer_id', $lecturerId)))
            ->with('topic.lecturer', 'team')
            ->get()
            ->groupBy(fn ($a) => $a->topic->lecturer_id)
            ->map(function (Collection $apps) use ($milestone) {
                $lecturer = $apps->first()->topic->lecturer;

                return [
                    'type' => 'approval_pelamar',
                    'ref' => "approval_pelamar:{$milestone->id}:{$lecturer->id}",
                    'lecturer' => $lecturer,
                    'title' => 'Approval tim pelamar topik',
                    'deadline' => $milestone->due_at,
                    'items' => $apps->map(fn ($a) => "{$a->team->name} → {$a->topic->title}")->values()->all(),
                    'url' => route('dosen.applications.index'),
                ];
            })->values();
    }
}
