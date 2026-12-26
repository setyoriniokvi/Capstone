<?php

namespace App\Services\MasterData;

use App\Models\Assessment;
use App\Models\Document;
use App\Models\Logbook;
use App\Models\PeerReview;
use App\Models\Period;
use App\Models\Team;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Isi tabel tiap tab menu Master Data (satu periode) beserta pencariannya; satu method per tab. */
class MasterDataTables
{
    public function paginate(string $tab, Period $period, string $term, int $perPage): LengthAwarePaginator
    {
        if ($tab === 'peer') {
            return $this->peerReviews($period, $term, $perPage);
        }

        $query = match ($tab) {
            'mahasiswa' => $this->students($period, $term),
            'dosen' => $this->lecturers($period, $term),
            'tim' => $this->teams($period, $term),
            'topik' => $this->topics($period, $term),
            'bimbingan' => $this->logbooks($period, $term),
            'dokumen' => $this->documents($period, $term),
            'penilaian' => $this->assessments($period, $term),
            default => throw new InvalidArgumentException("Tab Master Data tidak dikenal: {$tab}"),
        };

        return $query->paginate($perPage);
    }

    private function students(Period $period, string $term): Builder
    {
        return User::query()->students()->inPeriod($period)->withPeriodStatus()
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $this->like($w, ['name', 'nim', 'email'], $term)))
            ->with(['memberships' => fn ($m) => $m->whereHas('team', fn ($t) => $t->where('period_id', $period->id))->with('team:id,name')])
            ->orderBy('nim');
    }

    private function lecturers(Period $period, string $term): Builder
    {
        return User::query()->lecturers()->inPeriod($period)->withPeriodStatus()->with('lecturerProfile')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $this->like($w, ['name', 'email'], $term)
                ->orWhereHas('lecturerProfile', fn ($p) => $p->where('lecturer_code', 'like', "%{$term}%"))))
            ->orderBy('name');
    }

    private function teams(Period $period, string $term): Builder
    {
        return Team::query()->where('period_id', $period->id)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")
                ->orWhereHas('users', fn ($u) => $u->where(fn ($n) => $this->like($n, ['name', 'nim'], $term)))))
            ->with(['members' => fn ($m) => $m->orderByDesc('is_leader'), 'members.user', 'supervisor.lecturer', 'examiner.lecturer'])
            ->orderBy('name');
    }

    private function topics(Period $period, string $term): Builder
    {
        $named = fn ($q) => $q->where('name', 'like', "%{$term}%");

        return Topic::query()->where('period_id', $period->id)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $this->like($w, ['title', 'object'], $term)
                ->orWhereHas('team', $named)->orWhereHas('lecturer', $named)))
            ->with(['team', 'lecturer', 'proposers'])->orderBy('source')->orderBy('title');
    }

    private function logbooks(Period $period, string $term): Builder
    {
        return $this->ofTeams(Logbook::query(), $period, $term)->with('team')
            ->orderBy(Team::query()->select('name')->whereColumn('teams.id', 'logbooks.team_id')->limit(1))->orderBy('session_no');
    }

    private function documents(Period $period, string $term): Builder
    {
        return $this->ofTeams(Document::query(), $period, $term)->with(['team', 'milestone', 'versions'])->latest('updated_at');
    }

    private function assessments(Period $period, string $term): Builder
    {
        return $this->ofTeams(Assessment::query(), $period, '')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->whereHas('team', fn ($t) => $t->where('name', 'like', "%{$term}%"))
                ->orWhereHas('assessor', fn ($a) => $a->where('name', 'like', "%{$term}%"))))
            ->with(['team', 'assessor'])->latest('updated_at');
    }

    /** Peer review dikelompokkan per penilai → yang dinilai (rata-rata skor semua aspek). */
    private function peerReviews(Period $period, string $term, int $perPage): LengthAwarePaginator
    {
        $rows = PeerReview::query()->whereHas('team', fn ($t) => $t->where('period_id', $period->id))
            ->with(['team', 'reviewer', 'reviewee'])->get()
            ->groupBy(fn (PeerReview $r) => $r->team_id.'-'.$r->reviewer_id.'-'.$r->reviewee_id)
            ->map(fn (Collection $group) => (object) [
                'team' => $group->first()->team, 'reviewer' => $group->first()->reviewer, 'reviewee' => $group->first()->reviewee,
                'aspects' => $group->count(), 'average' => round($group->avg('score'), 2), 'at' => $group->max('updated_at'),
            ])
            ->when($term !== '', fn ($c) => $c->filter(fn ($r) => Str::contains(mb_strtolower($r->team?->name.' '.$r->reviewer?->name.' '.$r->reviewee?->name), mb_strtolower($term))))
            ->sortBy(fn ($r) => [$r->team?->name, $r->reviewer?->name, $r->reviewee?->name])->values();
        $page = Paginator::resolveCurrentPage();

        return new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, ['path' => Paginator::resolveCurrentPath()]);
    }

    /** Data milik tim pada periode ini, dicari menurut nama tim. */
    private function ofTeams(Builder $query, Period $period, string $term): Builder
    {
        return $query->whereHas('team', fn ($t) => $t->where('period_id', $period->id)
            ->when($term !== '', fn ($t) => $t->where('name', 'like', "%{$term}%")));
    }

    /** Salah satu kolom memuat kata kunci. @param  list<string>  $columns */
    private function like(Builder $query, array $columns, string $term): Builder
    {
        foreach ($columns as $column) {
            $query->orWhere($column, 'like', "%{$term}%");
        }

        return $query;
    }
}
