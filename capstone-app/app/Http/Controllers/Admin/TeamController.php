<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\RedirectsToTeamDetail;
use App\Http\Controllers\Controller;
use App\Http\Validation\TeamInput;
use App\Models\ActivityLog;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Notifications\SystemNotice;
use App\Services\QrService;
use App\Services\ScreeningService;
use App\Services\TeamRegistration;
use App\Support\MasterDataReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * F4 / F6 — data tim, screening otomatis, approval registrasi, dan CRUD manual tim (tambah, ubah, hapus) oleh admin.
 * Detail tim dan formulir berupa modal di halaman daftar; ?tim={id} membuka detail tim tersebut (tautan dari halaman lain
 * & setelah aksi di dalam modal).
 */
class TeamController extends Controller
{
    use RedirectsToTeamDetail;

    /**
     * Daftar registrasi (tanpa draf — tim yang belum diajukan): kartu "Menunggu approval" lalu "Riwayat" keputusan
     * (diterima/ditolak, terbaru dulu, 3 per halaman). Cari & filter syarat screening (di browser) hanya untuk Menunggu approval.
     */
    public function index(Request $request, TeamRegistration $registration): View
    {
        $period = Period::workspace();
        $base = fn () => Team::query()
            ->when($period, fn ($q) => $q->where('period_id', $period->id))
            ->with(['members' => fn ($m) => $m->orderByDesc('is_leader'), 'members.user']);

        // Cari & filter syarat tabel menunggu dilakukan di browser (semua tim menunggu dimuat sekaligus).
        $pending = $base()->where('status', 'menunggu')->orderBy('submitted_at')->get();

        // Tim yang diminta lewat ?tim= tetapi tidak tampil di halaman/filter ini tetap dibuka detailnya.
        $openTeam = $request->integer('tim');
        $extraTeam = $openTeam && ! $pending->contains('id', $openTeam)
            ? $base()->find($openTeam) : null;

        return view('admin.teams.index', [
            'pending' => $pending,
            'period' => $period,
            'openTeam' => $openTeam,
            'extraTeam' => $extraTeam,
            'students' => $period ? $registration->availableStudents($period) : collect(),
        ] + $registration->options($period));
    }

    /** Tautan lama ke halaman detail tim: kini membuka modal detail di daftar Registrasi Tim. */
    public function show(Team $team): RedirectResponse
    {
        return redirect()->route('admin.teams.index', ['tim' => $team->id]);
    }

    /** Tambah tim manual oleh admin: semua isian wajib; masuk status menunggu validasi seperti tim hasil impor. */
    public function store(Request $request, ScreeningService $screening, TeamRegistration $registration): RedirectResponse
    {
        $period = Period::workspace() ?? abort(409, 'Buka dashboard periode terlebih dahulu.');
        $data = TeamInput::validate($request, $period, $registration->selectableStudentIds($period));

        $team = DB::transaction(function () use ($period, $data, $registration) {
            $team = Team::create([
                'period_id' => $period->id,
                'name' => $data['name'],
                'leader_id' => $data['members'][0],
                'status' => 'menunggu',
                'submitted_at' => now(),
            ]);
            $registration->syncMembers($team, $data['members']);

            return $team;
        });
        $screening->apply($team);
        ActivityLog::record('admin_create_team', $team);

        return MasterDataReturn::or($request, redirect()->route('admin.teams.index', ['tim' => $team->id]))->with('status', Team::withPrefix($team->name).' ditambahkan dan menunggu validasi.');
    }

    /**
     * Ubah tim yang sudah ada (nama, ketua, anggota) — termasuk tim yang sudah diterima; status registrasi tidak berubah.
     * Mahasiswa tidak dapat mengubah timnya sendiri. Tim ditolak sudah dibubarkan sehingga tidak dapat diubah.
     */
    public function update(Request $request, Team $team, ScreeningService $screening, TeamRegistration $registration): RedirectResponse
    {
        if ($team->status === 'ditolak') {
            return back()->withErrors(['team' => 'Tim yang ditolak sudah dibubarkan dan tidak dapat diubah.']);
        }
        $data = TeamInput::validate($request, $team->period, $registration->selectableStudentIds($team->period, $team), $team);

        DB::transaction(function () use ($team, $data, $registration) {
            $team->update(['name' => $data['name'], 'leader_id' => $data['members'][0]]);
            $registration->syncMembers($team, $data['members']);
        });
        $screening->apply($team->fresh());
        ActivityLog::record('admin_update_team', $team);

        return MasterDataReturn::or($request, $this->returnToTeam($team))->with('status', Team::withPrefix($team->name).' diperbarui.');
    }

    /** Hapus tim beserta seluruh datanya (anggota, topik, dokumen, log bimbingan, nilai); akun mahasiswa tetap ada. */
    public function destroy(Team $team): RedirectResponse
    {
        $name = $team->name;
        DB::transaction(function () use ($team) {
            ActivityLog::record('admin_delete_team', $team, ['name' => $team->name]);
            $team->delete();
        });
        Storage::disk('local')->deleteDirectory("registrations/{$team->id}");

        return $this->returnToTeam(null)->with('status', Team::withPrefix($name).' dihapus.');
    }

    public function decide(Request $request, Team $team, QrService $qr, TeamRegistration $registration): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($team->status !== 'menunggu') {
            return back()->withErrors(['team' => 'Hanya registrasi berstatus menunggu yang dapat diputuskan.']);
        }

        $approve = $data['decision'] === 'approve';
        $mail = $this->applyDecision($team, $approve, $data['notes'] ?? null, $request->user(), $qr, $registration);

        return redirect()->route('admin.teams.index')->with('status', "Registrasi {$team->name} ".($approve ? 'diterima.' : 'ditolak.').' '.$this->mailSummary($mail));
    }

    /** Terima sekaligus tim yang dicentang di tabel "Menunggu Approval"; tim yang sudah diputuskan dilewati. */
    public function approveMany(Request $request, QrService $qr, TeamRegistration $registration): RedirectResponse
    {
        return $this->decideMany($request, true, $qr, $registration);
    }

    /** Tolak sekaligus tim yang dicentang; catatan (opsional) dikirim ke anggota setiap tim. */
    public function rejectMany(Request $request, QrService $qr, TeamRegistration $registration): RedirectResponse
    {
        return $this->decideMany($request, false, $qr, $registration);
    }

    private function decideMany(Request $request, bool $approve, QrService $qr, TeamRegistration $registration): RedirectResponse
    {
        $data = $request->validate([
            'teams' => ['required', 'array', 'min:1'],
            'teams.*' => ['integer', 'distinct'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['teams.required' => 'Pilih minimal satu tim.']);

        $teams = Team::query()->where('period_id', Period::workspace()?->id)->whereIn('id', $data['teams'])->where('status', 'menunggu')->orderBy('name')->get();
        if ($teams->isEmpty()) {
            return back()->withErrors(['team' => 'Tidak ada tim terpilih yang menunggu keputusan.']);
        }

        $mail = ['sent' => 0, 'failed' => 0];
        foreach ($teams as $team) {
            $result = $this->applyDecision($team, $approve, $approve ? null : ($data['notes'] ?? null), $request->user(), $qr, $registration);
            $mail['sent'] += $result['sent'];
            $mail['failed'] += $result['failed'];
        }

        return redirect()->route('admin.teams.index')->with('status', $teams->count().' registrasi tim '.($approve ? 'diterima' : 'ditolak').'. '.$this->mailSummary($mail));
    }

    /**
     * F6 — simpan keputusan, notifikasi dalam aplikasi, dan email keputusan ke setiap anggota (F21; anggota yang akunnya
     * dibuat ketua mendapat tautan atur password). Ditolak: tim dibubarkan setelah pemberitahuan terkirim; yang tersisa
     * hanya log pendaftar untuk admin.
     *
     * @return array{sent: int, failed: int}
     */
    private function applyDecision(Team $team, bool $approve, ?string $notes, User $admin, QrService $qr, TeamRegistration $registration): array
    {
        $team->update([
            'status' => $approve ? 'diterima' : 'ditolak',
            'review_notes' => $notes,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ]);

        if ($approve) {
            $qr->ensureToken($team); // F30
        }
        ActivityLog::record($approve ? 'approve_team' : 'reject_team', $team, ['notes' => $notes]);
        SystemNotice::sendTo(
            $team->activeUsers,
            $approve ? 'Registrasi tim diterima' : 'Registrasi tim ditolak',
            $approve ? "{$team->name} resmi terdaftar. Lanjutkan dengan pengajuan topik mandiri dan/atau topik dosen." : 'Alasan: '.($notes ?: 'tidak ada catatan dari admin.').' Silakan lakukan registrasi ulang.',
            route('mahasiswa.team.show')
        );
        $mail = $registration->notifyDecision($team, $approve, $notes);
        if (! $approve) {
            $registration->dissolve($team);
        }

        return $mail;
    }

    private function mailSummary(array $mail): string
    {
        return "Email terkirim ke {$mail['sent']} anggota."
            .($mail['failed'] ? " {$mail['failed']} email gagal dikirim - periksa pengaturan email (SMTP)." : '');
    }

    /** Kirim ulang tautan atur password untuk anggota tim diterima yang akunnya belum aktif (tautan kedaluwarsa/hilang). */
    public function resendActivation(Team $team, TeamRegistration $registration): RedirectResponse
    {
        abort_unless($team->status === 'diterima', 409);
        $mail = $registration->resendActivation($team);

        return $this->returnToTeam($team)
            ->with('status', $mail['sent'] + $mail['failed'] ? 'Tautan atur password: '.$this->mailSummary($mail) : 'Semua anggota sudah mengatur password.');
    }
}
