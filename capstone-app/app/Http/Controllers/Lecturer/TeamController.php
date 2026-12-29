<?php

namespace App\Http\Controllers\Lecturer;

use App\Http\Controllers\Controller;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Services\TeamProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * F44 — daftar tim untuk pembimbing / penguji. Detail tim tampil sebagai overlay di halaman
 * "Tim Bimbingan" / "Tim Uji" (anggota, topik final, sesi bimbingan, submission, hasil penilaian).
 */
class TeamController extends Controller
{
    public function __construct(private readonly TeamProgress $progress) {}

    /** Semua tim yang dibimbing/diuji dosen pada periode aktif ("Lihat semua" dari dashboard). */
    public function index(Request $request): View
    {
        $period = Period::active();

        return view('dosen.teams', [
            'teams' => $period ? Team::handledBy($request->user(), $period) : collect(),
            'minLogbooks' => Period::minLogbooks($period),
        ]);
    }

    /**
     * Menu "Tim Bimbingan" (pembimbing) / "Tim Uji" (penguji): cari tim/anggota/topik + filter jenis topik.
     * ?tim={id} langsung membuka overlay detail tim tersebut (tautan notifikasi penugasan).
     */
    public function byRole(Request $request, string $role): View
    {
        $period = Period::active();
        $q = trim((string) $request->query('q'));
        $jenis = in_array($request->query('jenis'), ['mandiri', 'dosen'], true) ? $request->query('jenis') : null;

        $teams = $this->teamsWithProgress($request->user(), $period, [$role]);

        return view('dosen.teams-by-role', [
            'role' => $role,
            'title' => $role === 'pembimbing' ? 'Tim Bimbingan' : 'Tim Uji',
            'teams' => $teams,
            'q' => $q,
            'jenis' => $jenis,
            'openTeam' => (int) $request->query('tim'),
            'docMilestones' => $this->documentMilestones($period),
            'minLogbooks' => Period::minLogbooks($period),
        ]);
    }

    /**
     * Menu "Report": tim bimbingan & tim uji dosen beserta dokumen yang belum / sudah dikumpulkan (milestone Dokumen yang
     * sudah dibuka), jumlah bimbingan dan peer review. Status = belum bila masih ada dokumen yang belum dikumpulkan.
     */
    public function report(Request $request): View
    {
        $period = Period::active();
        $milestones = $this->documentMilestones($period);

        $rows = $this->teamsWithProgress($request->user(), $period, ['pembimbing', 'penguji'])->map(function (Team $team) use ($milestones, $request) {
            $collected = $team->documents->pluck('milestone_id');
            $roles = collect(['pembimbing', 'penguji'])->intersect($team->lecturers->where('lecturer_id', $request->user()->id)->pluck('role'))->values();
            [$submitted, $missing] = $milestones->filter(fn ($m) => $collected->contains($m->id) || $m->starts_at->isPast())
                ->partition(fn ($m) => $collected->contains($m->id));

            return [
                'team' => $team,
                'roles' => $roles,
                'missing' => $missing->values(),
                'submitted' => $submitted->values(),
                'status' => match (true) {
                    $missing->isNotEmpty() => 'belum',
                    $submitted->isNotEmpty() => 'sudah',
                    default => '',
                },
            ];
        });

        return view('dosen.report', ['rows' => $rows, 'docMilestones' => $milestones, 'minLogbooks' => Period::minLogbooks($period)]);
    }

    /**
     * Tim dosen menurut perannya, lengkap dengan data kartu "Lihat detail" (dosen/_team-detail).
     *
     * @param  list<string>  $roles
     * @return Collection<int, Team>
     */
    private function teamsWithProgress(User $lecturer, ?Period $period, array $roles): Collection
    {
        if (! $period) {
            return collect();
        }

        $teams = Team::query()->where('period_id', $period->id)
            ->whereHas('lecturers', fn ($q) => $q->where('lecturer_id', $lecturer->id)->whereIn('role', $roles))
            // Cari & filter jenis topik berjalan di browser (Alpine "listFilter"): semua tim dikirim, ?q / ?jenis hanya isian awal
            ->with(['lecturers', ...TeamProgress::relations()])
            ->withCount(['logbooks as approved_logbooks' => fn ($q) => $q->where('status', 'disetujui')])
            ->orderBy('name')->get();
        $this->progress->attachSummaries($teams);

        return $teams;
    }

    /** Milestone pengumpulan dokumen periode ini, urut deadline. */
    private function documentMilestones(?Period $period): Collection
    {
        return $period ? $period->milestones()->where('kind', 'dokumen')->get() : collect();
    }
}
