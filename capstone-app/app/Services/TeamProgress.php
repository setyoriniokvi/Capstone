<?php

namespace App\Services;

use App\Models\Team;
use Illuminate\Support\Collection;

/**
 * Data kartu "Lihat detail" tim (views/shared/_team-progress), dipakai dosen (Tim Bimbingan, Tim Uji, Report) dan admin
 * (Monitoring progres): relasi yang perlu dimuat, hasil penilaian per bentuk penilaian, dan ringkasan peer review.
 */
class TeamProgress
{
    public function __construct(private readonly ScoreCalculator $calculator) {}

    /** Relasi yang dibaca kartu detail; dipakai di Team::with(...) agar tidak ada query per tim. */
    public static function relations(): array
    {
        return [
            'finalTopic',
            'members' => fn ($q) => $q->where('invite_status', 'diterima')->orderByDesc('is_leader'),
            'members.user',
            'documents' => fn ($q) => $q->where('state', 'aktif'),
            'documents.latestVersion',
            'assessments.scores',
            'peerReviews:id,team_id,reviewer_id,reviewee_id,aspect,score',
        ];
    }

    /** Lengkapi tiap tim dengan assessment_summary & peer_summary. */
    public function attachSummaries(Collection $teams): void
    {
        $teams->each(function (Team $team) {
            $team->setAttribute('assessment_summary', $this->calculator->componentSummary($team));
            $team->setAttribute('peer_summary', $this->peerSummary($team));
        });
    }

    /**
     * Anggota dianggap sudah mengisi peer review bila semua aspek untuk semua rekan setimnya terisi.
     *
     * @return array{done: int, total: int, filled: Collection<int, int>} filled = id anggota yang sudah mengisi
     */
    private function peerSummary(Team $team): array
    {
        $expected = max(0, $team->members->count() - 1) * count(config('capstone.peer_aspects'));
        $filled = $team->peerReviews->groupBy('reviewer_id')
            ->filter(fn (Collection $rows) => $expected > 0 && $rows->count() >= $expected)->keys();

        return ['done' => $filled->count(), 'total' => $team->members->count(), 'filled' => $filled];
    }
}
