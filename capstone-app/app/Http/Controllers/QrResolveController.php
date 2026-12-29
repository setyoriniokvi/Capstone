<?php

namespace App\Http\Controllers;

use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Services\QrService;
use App\Support\PeriodContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * F31 / F32 / F58 / F59 / F61 — memindai QR tim.
 * Rute ini berada di balik middleware auth; dosen yang belum login diarahkan
 * ke halaman login lalu kembali ke sini (intended URL).
 */
class QrResolveController extends Controller
{
    public function __invoke(Request $request, string $token, QrService $qr): Response
    {
        $result = $qr->resolve($token);
        if ($result['status'] !== 'ok') {
            return $this->result($result, $result['status'] === 'unknown' ? 404 : 410);
        }

        $user = $request->user();
        $team = $result['team'];
        if ($user->isAdmin()) {
            return redirect()->route('admin.teams.show', $team);
        }
        if (! $user->isLecturer()) {
            return $this->message('forbidden', $team, 'QR Code ini hanya untuk penilaian oleh dosen pembimbing atau penguji.', 403);
        }

        $this->openPeriodOf($team, $user);
        if (! $team->lecturerRole($user)) {
            return $this->message('forbidden', $team, 'Anda bukan pembimbing atau penguji tim ini, sehingga tidak dapat menilai.', 403);
        }

        $components = $qr->activeComponentsFor($team, $user);

        return match ($components->count()) {
            0 => $this->message('no_stage', $team, 'Tidak ada tahap penilaian aktif yang menjadi kewenangan Anda untuk tim ini saat ini.', 409),
            1 => redirect()->route('dosen.assessments.edit', [$team, $components->first(), 'via' => 'qr']),
            default => $this->result(['status' => 'choose', 'team' => $team, 'message' => ''], 200, ['components' => $components]),
        };
    }

    /** Dosen di beberapa periode aktif: QR tim periode lain membuka periode tim tersebut. */
    private function openPeriodOf(Team $team, User $lecturer): void
    {
        if ($team->period_id === Period::active()?->id) {
            return;
        }
        if ($period = PeriodContext::periodsFor($lecturer)->firstWhere('id', $team->period_id)) {
            PeriodContext::choose($period);
        }
    }

    private function message(string $status, Team $team, string $message, int $code): Response
    {
        return $this->result(compact('status', 'team', 'message'), $code);
    }

    private function result(array $result, int $code, array $data = []): Response
    {
        return response()->view('shared.qr-result', ['result' => $result] + $data, $code);
    }
}
