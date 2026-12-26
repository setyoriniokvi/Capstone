<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Validation\TeamInput;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\Logbook;
use App\Models\Milestone;
use App\Models\Period;
use App\Models\Team;
use App\Models\TeamLecturer;
use App\Models\Topic;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\LecturerPlotting;
use App\Services\MasterData\MasterDataTables;
use App\Services\MasterData\RecordEraser;
use App\Services\ScreeningService;
use App\Services\TeamRegistration;
use App\Services\TopicService;
use App\Support\PerPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Master Data (menu di bawah Log): admin mengelola penuh data periode yang sedang dibuka. Tab:
 *   Mahasiswa · Dosen · Tim (anggota, pembimbing / penguji) · Topik (mandiri & dosen) · Log Bimbingan · Dokumen
 *   → tambah, ubah, hapus;
 *   Penilaian · Peer Review → hanya dilihat (penilaian dibuka di halaman detail penilaian, lihat saja).
 * Tambah / ubah mahasiswa, dosen, tim (nama & anggota), dan topik dosen memakai formulir & rute yang sudah ada
 * (_return=master-data, App\Support\MasterDataReturn). Hapus selalu ikut menghapus seluruh data terkait, didahului
 * peringatan dan admin wajib mengetik "Hapus <nama data>" (diperiksa juga di server).
 */
class MasterDataController extends Controller
{
    public const TABS = [
        'mahasiswa' => 'Mahasiswa', 'dosen' => 'Dosen', 'tim' => 'Tim', 'topik' => 'Topik', 'bimbingan' => 'Log Bimbingan',
        'dokumen' => 'Dokumen', 'penilaian' => 'Penilaian', 'peer' => 'Peer Review',
    ];

    public function index(Request $request, MasterDataTables $tables, TeamRegistration $registration, TopicService $topics): View
    {
        $period = $this->period('Buka dashboard periode terlebih dahulu.');
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'mahasiswa';
        $perPage = PerPage::from($request, 'per', 25);

        return view('admin.master-data.index', [
            'tab' => $tab,
            'tabs' => self::TABS,
            'rows' => $tables->paginate($tab, $period, trim((string) $request->query('q')), $perPage)->withQueryString(),
            'period' => $period,
            'perPage' => $perPage,
        ] + $this->formOptions($tab, $period, $registration, $topics));
    }

    /** Pilihan formulir tambah / ubah pada tab yang dibuka. */
    private function formOptions(string $tab, Period $period, TeamRegistration $registration, TopicService $topics): array
    {
        $acceptedTeams = fn () => Team::query()->acceptedIn($period)->orderBy('name')->get();

        return match ($tab) {
            'mahasiswa' => $registration->options($period),
            'tim' => [
                'students' => $registration->availableStudents($period),
                'teamSize' => config('capstone.team_size'),
                'lecturers' => User::query()->lecturers()->inPeriod($period)->orderBy('name')->get(),
            ],
            'topik' => $topics->lecturerTopicFormData($period) + ['teamsWithoutTopic' => $acceptedTeams()],
            'bimbingan', 'dokumen' => [
                'teams' => $acceptedTeams(),
                'milestones' => $period->milestones()->where('kind', 'dokumen')->get(),
            ],
            default => [],
        };
    }

    /* ---------------------------------------------------------------- Hapus (ketik "Hapus <nama>") */

    public function destroyStudent(Request $request, User $student, RecordEraser $eraser): RedirectResponse
    {
        abort_unless($student->role === 'mahasiswa', 404);

        return $this->eraseUser($request, $student, $eraser);
    }

    public function destroyLecturer(Request $request, User $lecturer, RecordEraser $eraser): RedirectResponse
    {
        abort_unless($lecturer->role === 'dosen', 404);

        return $this->eraseUser($request, $lecturer, $eraser);
    }

    private function eraseUser(Request $request, User $user, RecordEraser $eraser): RedirectResponse
    {
        $period = $this->period();
        abort_unless(DB::table('period_users')->where('period_id', $period->id)->where('user_id', $user->id)->exists(), 404);
        $this->confirmTyped($request, $user->name);
        $result = $eraser->eraseUser($user, $period);

        return back()->with('status', $result === 'account'
            ? "{$user->name} beserta seluruh datanya dihapus."
            : "{$user->name} beserta seluruh datanya di periode ini dihapus. Akunnya tetap ada karena terdaftar di periode lain.");
    }

    public function destroyTeam(Request $request, Team $team, RecordEraser $eraser): RedirectResponse
    {
        $this->ownTeam($team);
        $this->confirmTyped($request, $team->name);
        $eraser->eraseTeam($team);

        return back()->with('status', "{$team->name} beserta seluruh datanya dihapus.");
    }

    public function destroyTopic(Request $request, Topic $topic, TopicService $topics): RedirectResponse
    {
        abort_unless($topic->period_id === Period::workspace()?->id, 404);
        $this->confirmTyped($request, $topic->title);
        if ($topic->source === 'dosen') {
            $topics->deleteLecturerTopic($topic, $request->user());
        } else {
            DB::transaction(function () use ($topic) {
                Team::query()->where('final_topic_id', $topic->id)->update(['final_topic_id' => null]);
                ActivityLog::record('master_delete_topic', $topic, ['title' => $topic->title]);
                $topic->delete();
            });
        }

        return back()->with('status', "Topik “{$topic->title}” dihapus.");
    }

    public function destroyLogbook(Request $request, Logbook $logbook): RedirectResponse
    {
        $this->ownTeam($logbook->team);
        $this->confirmTyped($request, $logbook->displayName());
        ActivityLog::record('master_delete_logbook', $logbook, ['team' => $logbook->team->name, 'session' => $logbook->session_no]);
        $logbook->delete();

        return back()->with('status', $logbook->displayName().' dihapus.');
    }

    public function destroyDocument(Request $request, Document $document, DocumentService $documents): RedirectResponse
    {
        $this->ownTeam($document->team);
        $this->confirmTyped($request, $document->displayName());
        $documents->delete($document, $request->user(), true);

        return back()->with('status', $document->displayName().' dihapus.');
    }

    /* ---------------------------------------------------------------- Tim: pembimbing / penguji */

    /** Ubah tim lengkap dari Master Data: nama, ketua & anggota (aturan sama dengan Registrasi Tim), pembimbing, penguji. */
    public function saveTeam(Request $request, ScreeningService $screening, TeamRegistration $registration, LecturerPlotting $plotting, ?Team $team = null): RedirectResponse
    {
        $period = $this->period();
        if ($team) {
            $this->ownTeam($team);
        }
        $data = TeamInput::validate($request, $period, $registration->selectableStudentIds($period, $team), $team);
        $lecturers = $request->validate([
            'supervisor_id' => ['nullable', 'integer', User::lecturerRule($period->id)],
            'examiner_id' => ['nullable', 'integer', User::lecturerRule($period->id), 'different:supervisor_id'],
        ], ['examiner_id.different' => 'Pembimbing dan penguji harus dosen yang berbeda.']);

        $team = DB::transaction(function () use ($team, $period, $data, $registration) {
            $team ??= Team::create(['period_id' => $period->id, 'name' => $data['name'], 'leader_id' => $data['members'][0], 'status' => 'menunggu', 'submitted_at' => now()]);
            $team->update(['name' => $data['name'], 'leader_id' => $data['members'][0]]);
            $registration->syncMembers($team, $data['members']);

            return $team;
        });
        $screening->apply($team->fresh());

        $this->syncLecturer($team, 'pembimbing', $lecturers['supervisor_id'] ?? null, $plotting, $request->user());
        $this->syncLecturer($team, 'penguji', $lecturers['examiner_id'] ?? null, $plotting, $request->user());
        ActivityLog::record('master_save_team', $team);

        return back()->with('status', "{$team->name} disimpan.");
    }

    /** Samakan pembimbing / penguji tim dengan pilihan formulir (kosong = dilepas). */
    private function syncLecturer(Team $team, string $role, int|string|null $lecturerId, LecturerPlotting $plotting, User $admin): void
    {
        $current = TeamLecturer::query()->where('team_id', $team->id)->where('role', $role)->first();
        if (! $lecturerId) {
            $current?->delete();
        } elseif ((int) $current?->lecturer_id !== (int) $lecturerId) {
            $plotting->assign($team, $role, User::query()->findOrFail($lecturerId), $admin);
        }
    }

    /* ---------------------------------------------------------------- Topik mandiri */

    public function storeIndependentTopic(Request $request, TopicService $topics): RedirectResponse
    {
        $period = $this->period();
        $data = $this->validatedIndependent($request);
        $team = $this->chosenTeam($request, $period);
        $topic = $topics->saveIndependent($team, $data, $request->user());

        return back()->with('status', "Topik mandiri “{$topic->title}” disimpan dan menunggu approval.");
    }

    public function updateIndependentTopic(Request $request, Topic $topic): RedirectResponse
    {
        abort_unless($topic->source === 'mandiri' && $topic->period_id === Period::workspace()?->id, 404);
        $topic->update($this->validatedIndependent($request, false));
        ActivityLog::record('master_update_topic', $topic);

        return back()->with('status', "Topik “{$topic->title}” diperbarui.");
    }

    private function validatedIndependent(Request $request, bool $withTeam = true): array
    {
        return $request->validate(array_filter([
            'team_id' => $withTeam ? ['required', 'integer'] : null,
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'object' => ['nullable', 'string', 'max:255'],
            'object_detail' => ['nullable', 'string', 'max:2000'],
        ]), ['team_id.required' => 'Pilih tim.']);
    }

    /* ---------------------------------------------------------------- Log bimbingan */

    public function storeLogbook(Request $request): RedirectResponse
    {
        $period = $this->period();
        $team = $this->chosenTeam($request, $period);
        $data = $this->validatedLogbook($request) + $this->reviewer($request);
        $logbook = DB::transaction(fn () => $team->logbooks()->create($data + [
            'session_no' => (int) $team->logbooks()->max('session_no') + 1,
            'created_by' => $team->leader_id ?? $request->user()->id,
        ]));
        $logbook->snapshot('dibuat', $request->user());
        ActivityLog::record('master_create_logbook', $logbook);

        return back()->with('status', $logbook->displayName().' ditambahkan.');
    }

    public function updateLogbook(Request $request, Logbook $logbook): RedirectResponse
    {
        $this->ownTeam($logbook->team);
        $data = $this->validatedLogbook($request);
        // Membetulkan catatan tidak mengganti dosen yang menyetujui; penilai hanya berubah bila statusnya diubah
        $logbook->update($data + ($data['status'] === $logbook->status ? [] : $this->reviewer($request)));
        $logbook->snapshot('diubah', $request->user());
        ActivityLog::record('master_update_logbook', $logbook);

        return back()->with('status', $logbook->displayName().' diperbarui.');
    }

    private function validatedLogbook(Request $request): array
    {
        return $request->validate([
            'session_date' => ['required', 'date'],
            'activity' => ['required', 'string', 'max:3000'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'status' => ['required', Rule::in(array_keys(Logbook::STATUSES))],
            'feedback' => ['nullable', 'string', 'max:3000'],
        ], ['activity.required' => 'Isi catatan bimbingan.']);
    }

    /** Penilai log menurut status yang dikirim: belum ada saat menunggu, selain itu admin yang mengubahnya. */
    private function reviewer(Request $request): array
    {
        $waiting = $request->input('status') === 'menunggu';

        return ['reviewed_by' => $waiting ? null : $request->user()->id, 'reviewed_at' => $waiting ? null : now()];
    }

    /* ---------------------------------------------------------------- Dokumen */

    /** Unggah dokumen atas nama tim (tanpa batas jadwal milestone); tim yang sudah punya dokumen → revisi baru. */
    public function storeDocument(Request $request, DocumentService $documents): RedirectResponse
    {
        $period = $this->period();
        $team = $this->chosenTeam($request, $period);
        $milestone = Milestone::query()->where('period_id', $period->id)->where('kind', 'dokumen')->findOrFail($request->integer('milestone_id'));
        $request->validate([
            'file' => ['required', 'file', 'mimes:'.implode(',', $milestone->uploadMimes()), 'max:'.($milestone->maxSizeMb() * 1024)],
        ], [
            'file.mimes' => 'Format file harus '.$milestone->fileTypesLabel().'.',
            'file.max' => 'Ukuran file maksimal '.$milestone->maxSizeMb().' MB.',
        ]);
        $owner = $team->leader ?? $team->members()->with('user')->first()?->user;
        if (! $owner) {
            throw ValidationException::withMessages(['team_id' => 'Tim belum memiliki anggota.']);
        }
        $documents->upload($team, $milestone, $owner, $request->file('file'), (string) Str::uuid(), true);

        return back()->with('status', "{$milestone->name} {$team->name} diunggah.");
    }

    public function updateDocument(Request $request, Document $document): RedirectResponse
    {
        $this->ownTeam($document->team);
        $data = $request->validate([
            'review_status' => ['required', Rule::in(array_keys(Document::REVIEW_STATUSES))],
            'feedback' => ['nullable', 'string', 'max:3000'],
        ]);
        // Penulis feedback hanya berganti bila isi feedback-nya diubah
        $document->fill($data);
        if ($document->isDirty('feedback')) {
            $written = filled($document->feedback);
            $document->fill(['feedback_by' => $written ? $request->user()->id : null, 'feedback_at' => $written ? now() : null]);
        }
        $document->save();
        ActivityLog::record('master_update_document', $document);

        return back()->with('status', $document->displayName().' diperbarui.');
    }

    /* ---------------------------------------------------------------- Bantuan */

    /** Periode yang sedang dibuka admin. */
    private function period(string $message = ''): Period
    {
        return Period::workspace() ?? abort(409, $message);
    }

    private function ownTeam(?Team $team): void
    {
        abort_unless($team && $team->period_id === Period::workspace()?->id, 404);
    }

    /** Tim yang dipilih di formulir; harus milik periode yang dibuka. */
    private function chosenTeam(Request $request, Period $period): Team
    {
        return Team::query()->where('period_id', $period->id)->findOrFail($request->integer('team_id'));
    }

    /** Teks konfirmasi wajib persis "Hapus <nama data>". */
    private function confirmTyped(Request $request, string $name): void
    {
        if (trim((string) $request->input('confirm_text')) !== 'Hapus '.$name) {
            throw ValidationException::withMessages(['confirm_text' => 'Ketik "Hapus '.$name.'" persis untuk menghapus.']);
        }
    }
}
