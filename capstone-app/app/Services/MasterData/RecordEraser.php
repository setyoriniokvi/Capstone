<?php

namespace App\Services\MasterData;

use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\LecturerProfile;
use App\Models\LoadQuota;
use App\Models\Logbook;
use App\Models\PeerReview;
use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\ScoreAdjustment;
use App\Models\StudentDriveFolder;
use App\Models\Team;
use App\Models\TeamLecturer;
use App\Models\TeamMember;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Master Data — hapus data beserta seluruh data terkaitnya (setelah admin mengetik "Hapus <nama>").
 *  - Mahasiswa / dosen yang hanya terdaftar di periode ini: akunnya dihapus; data terkait ikut terhapus lewat cascade
 *    database (keanggotaan tim, dokumen yang diunggahnya, log bimbingan, peer review, penilaian, topik, plotting, kuota…).
 *  - Mahasiswa / dosen yang juga terdaftar di periode lain: akunnya tetap ada (data periode lain aman); seluruh datanya
 *    di periode ini dihapus lalu dilepas dari periode ini.
 * Berkas lokal (dokumen, KHS, domisili) yang ikut terhapus dibersihkan dari disk.
 */
class RecordEraser
{
    /** @return string 'account' (akun dihapus) atau 'period' (dilepas dari periode ini) */
    public function eraseUser(User $user, Period $period): string
    {
        $elsewhere = DB::table('period_users')->where('user_id', $user->id)->where('period_id', '!=', $period->id)->exists();
        $teamIds = Team::query()->where('period_id', $period->id)->pluck('id');

        if (! $elsewhere) {
            $files = $this->userFiles($user, null);
            DB::transaction(function () use ($user, $period) {
                ActivityLog::record('master_delete_user', $period, ['user_id' => $user->id, 'name' => $user->name, 'role' => $user->role]);
                $user->delete();
            });
            Storage::disk(DocumentVersion::DISK)->delete($files);

            return 'account';
        }

        $files = $this->userFiles($user, $teamIds->all());
        DB::transaction(function () use ($user, $period, $teamIds) {
            $teams = fn ($q) => $q->whereIn('team_id', $teamIds);
            // Model Eloquent satu per satu agar tercatat di Log Perubahan Data
            $delete = fn ($query) => $query->get()->each->delete();

            $delete(TeamMember::query()->where('user_id', $user->id)->tap($teams));
            Team::query()->whereIn('id', $teamIds)->where('leader_id', $user->id)->update(['leader_id' => null]);
            $delete(PeerReview::query()->tap($teams)->where(fn ($q) => $q->where('reviewer_id', $user->id)->orWhere('reviewee_id', $user->id)));
            $delete(Document::query()->tap($teams)->where('owner_id', $user->id));
            $delete(Logbook::query()->tap($teams)->where('created_by', $user->id));
            $delete(ScoreAdjustment::query()->tap($teams)->where('student_id', $user->id));
            $delete(Assessment::query()->tap($teams)->where('assessor_id', $user->id));
            $delete(TeamLecturer::query()->tap($teams)->where('lecturer_id', $user->id));
            $topicIds = Topic::query()->where('period_id', $period->id)->pluck('id');
            $delete(Topic::query()->where('period_id', $period->id)->where('lecturer_id', $user->id));
            DB::table('topic_proposers')->whereIn('topic_id', $topicIds)->where('lecturer_id', $user->id)->delete();
            $delete(LoadQuota::query()->where('period_id', $period->id)->where('lecturer_id', $user->id));
            $delete(LecturerProfile::query()->where('period_id', $period->id)->where('user_id', $user->id));
            ReminderDispatch::query()->where('period_id', $period->id)->where('lecturer_id', $user->id)->delete();
            StudentDriveFolder::query()->where('period_id', $period->id)->where('user_id', $user->id)->delete();
            DB::table('period_users')->where('period_id', $period->id)->where('user_id', $user->id)->delete();
            ActivityLog::record('master_detach_user', $period, ['user_id' => $user->id, 'name' => $user->name, 'role' => $user->role]);
        });
        Storage::disk(DocumentVersion::DISK)->delete($files);

        return 'period';
    }

    /** Hapus tim beserta seluruh datanya (anggota, topik mandiri, dokumen, log bimbingan, nilai, peer review). */
    public function eraseTeam(Team $team): void
    {
        $files = DocumentVersion::query()->whereHas('document', fn ($d) => $d->where('team_id', $team->id))->pluck('local_path')
            ->merge(TeamMember::query()->where('team_id', $team->id)->pluck('khs_path'))
            ->merge(TeamMember::query()->where('team_id', $team->id)->pluck('domicile_path'))
            ->filter()->values()->all();
        DB::transaction(function () use ($team) {
            ActivityLog::record('admin_delete_team', $team, ['name' => $team->name]);
            Topic::query()->where('team_id', $team->id)->where('source', 'mandiri')->get()->each->delete();
            $team->delete();
        });
        Storage::disk(DocumentVersion::DISK)->delete($files);
        Storage::disk('local')->deleteDirectory("registrations/{$team->id}");
    }

    /**
     * Berkas lokal yang ikut terhapus: revisi dokumen miliknya (dan revisi yang diunggahnya bila akunnya dihapus) serta
     * lampiran KHS / domisili. $teamIds null = semua periode.
     *
     * @return list<string>
     */
    private function userFiles(User $user, ?array $teamIds): array
    {
        $inTeams = fn ($q) => $teamIds === null ? $q : $q->whereIn('team_id', $teamIds);

        return DocumentVersion::query()
            ->where(fn ($q) => $q->whereHas('document', fn ($d) => $inTeams($d)->where('owner_id', $user->id))
                // Akun dihapus: revisi yang diunggahnya di dokumen anggota lain ikut terhapus (cascade uploaded_by)
                ->when($teamIds === null, fn ($q) => $q->orWhere('uploaded_by', $user->id)))
            ->pluck('local_path')
            ->merge($inTeams(TeamMember::query()->where('user_id', $user->id))->pluck('khs_path'))
            ->merge($inTeams(TeamMember::query()->where('user_id', $user->id))->pluck('domicile_path'))
            ->filter()->unique()->values()->all();
    }
}
