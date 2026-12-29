<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Milestone;
use App\Models\PeerReview;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Notifications\SystemNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** F48 — notifikasi dalam aplikasi bagi mahasiswa untuk deadline dokumen & peer review yang mendekat. */
class DeadlineNotifier
{
    /** Semua periode aktif (tiap prodi berjalan paralel). @return int jumlah notifikasi terkirim */
    public function send(int $hours): int
    {
        $sent = 0;
        foreach (Period::query()->where('is_active', true)->get() as $period) {
            $milestones = $period->milestones()->whereIn('kind', ['dokumen', 'peer_review'])
                ->whereBetween('due_at', [now(), now()->addHours($hours)])->get();
            if ($milestones->isEmpty()) {
                continue;
            }

            $teams = Team::query()->acceptedIn($period)->with('activeUsers')->get();
            foreach ($milestones as $milestone) {
                $sent += $this->notify($milestone, $teams);
            }
        }

        return $sent;
    }

    /** @param  Collection<int, Team>  $teams */
    private function notify(Milestone $milestone, Collection $teams): int
    {
        $isDocument = $milestone->kind === 'dokumen';
        // Dokumen dikumpulkan per tim; peer review diisi per mahasiswa.
        $finished = $isDocument
            ? Document::query()->where('milestone_id', $milestone->id)->where('state', 'aktif')->pluck('team_id')->flip()
            : PeerReview::query()->whereIn('team_id', $teams->pluck('id'))->get(['team_id', 'reviewer_id'])
                ->map(fn (PeerReview $r) => $r->team_id.'-'.$r->reviewer_id)->flip();

        $sent = 0;
        foreach ($teams as $team) {
            foreach ($team->activeUsers as $student) {
                if (! $finished->has($isDocument ? $team->id : $team->id.'-'.$student->id) && $this->claim($milestone, $student)) {
                    SystemNotice::sendTo([$student], 'Deadline mendekat: '.$milestone->name,
                        'Batas waktu '.$milestone->due_at->translatedFormat('l, j F Y H:i').' WIB ('.$milestone->due_at->diffForHumans().').',
                        route($isDocument ? 'mahasiswa.documents.index' : 'mahasiswa.peer.index'));
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /** Satu kali per mahasiswa per milestone. */
    private function claim(Milestone $milestone, User $student): bool
    {
        return Cache::add("deadline-notice:{$milestone->id}:{$student->id}", true, now()->addDays(30));
    }
}
