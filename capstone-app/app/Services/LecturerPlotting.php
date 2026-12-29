<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\LecturerProfile;
use App\Models\Team;
use App\Models\TeamLecturer;
use App\Models\User;
use App\Notifications\SystemNotice;

/** F10 — penetapan pembimbing / penguji tim oleh admin (menu Plotting dan Master Data → Tim). */
class LecturerPlotting
{
    /** Simpan plotting satu peran tim (menggantikan dosen sebelumnya), beri hak akses peran, catat log, dan beri notifikasi. */
    public function assign(Team $team, string $role, User $lecturer, User $admin): void
    {
        TeamLecturer::query()->updateOrCreate(
            ['team_id' => $team->id, 'role' => $role],
            ['lecturer_id' => $lecturer->id, 'source' => 'admin', 'assigned_by' => $admin->id]
        );
        LecturerProfile::grant($lecturer->id, $role);
        ActivityLog::record('plot_lecturer', $team, ['role' => $role, 'lecturer_id' => $lecturer->id]);

        $lecturerPage = $role === 'pembimbing' ? 'dosen.teams.supervised' : 'dosen.teams.examined';
        SystemNotice::sendTo([$lecturer], "Penugasan sebagai {$role}", $team->name, route($lecturerPage, ['tim' => $team->id]));
        SystemNotice::sendTo($team->activeUsers, "Dosen {$role} ditetapkan", $lecturer->name, route('mahasiswa.dashboard'));
    }
}
