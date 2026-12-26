<?php

namespace Tests\Feature;

use App\Models\Logbook;
use App\Models\Team;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\DemoTestCase;

/** Log bimbingan dan syarat minimalnya. */
class LogbookTest extends DemoTestCase
{
    public function test_supervisor_approves_selected_logbooks_at_once(): void
    {
        $lecturer = $this->user('dosen@gmail.com');
        $team = Team::query()->whereHas('supervisor', fn ($q) => $q->where('lecturer_id', $lecturer->id))->firstOrFail();
        $student = $team->activeUsers()->first();
        $logs = collect([31, 32, 33])->map(fn ($no) => Logbook::query()->create([
            'team_id' => $team->id, 'created_by' => $student->id, 'session_no' => $no, 'session_date' => now()->subDays(40 - $no),
            'activity' => "Bimbingan {$no}", 'status' => 'menunggu',
        ]));
        // Log tim lain (bukan bimbingan dosen ini) ikut dikirim → dilewati
        $foreign = Logbook::query()->where('status', 'menunggu')->whereDoesntHave('team.supervisor', fn ($q) => $q->where('lecturer_id', $lecturer->id))->first();

        $this->actingAs($lecturer)->get(route('dosen.logbooks.index'))->assertOk()->assertSee('Setujui pilihan')->assertSee('Pilih semua log yang tampil');
        $this->actingAs($lecturer)->post(route('dosen.logbooks.approve-many'), [])->assertSessionHasErrors('logbooks');

        $ids = $logs->take(2)->pluck('id')->push($foreign?->id)->filter()->values()->all();
        $this->actingAs($lecturer)->post(route('dosen.logbooks.approve-many'), ['logbooks' => $ids])->assertSessionHasNoErrors()
            ->assertSessionHas('status', '2 log bimbingan disetujui.');

        $this->assertSame(['disetujui', 'disetujui', 'menunggu'], $logs->map(fn ($l) => $l->fresh()->status)->all());
        if ($foreign) {
            $this->assertSame('menunggu', $foreign->fresh()->status);
        }
        // Satu notifikasi per tim untuk seluruh log yang disetujui
        $this->assertSame(1, $student->notifications()->get()->filter(fn ($n) => $n->data['title'] === 'Log sesi 31, 32 disetujui')->count());
    }

    public function test_logbook_gate_and_review(): void
    {
        $team = Team::query()->where('name', 'Tim Lintang')->first();
        $student = $this->user('mahasiswa4@gmail.com');
        $lecturer = $this->user('dosen3@gmail.com');

        // Notes opsional: tautan menjadi link yang dapat diklik, teks lain tetap di-escape
        $this->actingAs($student)->post(route('mahasiswa.logbooks.store'), [
            'session_date' => now()->toDateString(), 'activity' => 'Validasi kebutuhan',
            'notes' => 'Slide: https://drive.google.com/file/d/abc. <b>tebal</b>',
        ])->assertSessionHasNoErrors();
        $log = Logbook::query()->where('team_id', $team->id)->latest('id')->first();
        $this->assertSame(4, $log->session_no);
        $this->assertSame('Slide: https://drive.google.com/file/d/abc. <b>tebal</b>', $log->notes);
        $link = '<a href="https://drive.google.com/file/d/abc" target="_blank" rel="noopener noreferrer" class="link break-all">https://drive.google.com/file/d/abc</a>.';

        // Log baru tampil di kartu Pengajuan Log Bimbingan pembimbing, beserta notes-nya
        $this->actingAs($lecturer)->get(route('dosen.logbooks.index'))->assertOk()
            ->assertSee('Pengajuan Log Bimbingan')->assertSee('Validasi kebutuhan')
            ->assertSee($link, false)->assertSee('&lt;b&gt;tebal&lt;/b&gt;', false);

        $this->actingAs($lecturer)->get(route('dosen.logbooks.index', ['tab' => 'log']))->assertOk()
            ->assertSee('Jumlah Tim Bimbingan')->assertSee('Validasi kebutuhan')->assertSee('Tanggal bimbingan')->assertSee($link, false);
        $this->actingAs($student)->get(route('mahasiswa.logbooks.index'))->assertOk()->assertSee('Notes')->assertSee($link, false);

        // Dosen lain tidak boleh meninjau (F46)
        $this->actingAs($this->user('dosen@gmail.com'))->post(route('dosen.logbooks.review', $log), ['decision' => 'approve'])->assertForbidden();

        // Tolak boleh tanpa feedback
        $this->actingAs($lecturer)->post(route('dosen.logbooks.review', $log), ['decision' => 'reject'])->assertSessionHasNoErrors();
        $this->assertSame('revisi', $log->fresh()->status);

        $this->actingAs($student)->put(route('mahasiswa.logbooks.update', $log), [
            'session_date' => now()->toDateString(), 'activity' => 'Validasi kebutuhan beserta daftar kebutuhan tervalidasi',
        ])->assertSessionHasNoErrors();
        $this->assertSame('menunggu', $log->fresh()->status);
        $this->assertGreaterThanOrEqual(3, $log->histories()->count(), 'Histori revisi tersimpan (PRD 6.6)');

        // Minimal log bimbingan tidak mengunci penilaian sidang (hanya pengumpulan Laporan Akhir & Materi Presentasi)
        $window = $team->period->assessmentWindows()->where('component', 'sidang_pembimbing')->first();
        $window->update(['opens_at' => now()->subDay(), 'due_at' => now()->addDay()]);
        $this->actingAs($lecturer)->put(route('dosen.assessments.update', [$team, 'sidang_pembimbing']), ['feedback' => 'Catatan'])
            ->assertSessionDoesntHaveErrors('gate');
    }

    public function test_final_report_requires_minimum_approved_logbooks(): void
    {
        // Tim Lintang baru 2 log disetujui (< 8)
        $student = $this->user('mahasiswa4@gmail.com');
        $team = Team::query()->where('name', 'Tim Lintang')->first();
        $report = $team->period->documentMilestone('laporan_akhir');
        $report->update(['starts_at' => now()->subDay()]);
        $upload = fn () => $this->actingAs($student)->post(route('mahasiswa.documents.store', $report), ['file' => UploadedFile::fake()->create('laporan.pdf', 200, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()]);

        if ($team->documentUploadBlocker()) {
            $this->markTestSkipped('Tim demo Tim Lintang belum boleh mengunggah dokumen apa pun.');
        }
        $upload()->assertSessionHasErrors(['file' => 'Minimal 8 log bimbingan harus disetujui sebelum mengumpulkan '.$report->name.'.']);
        $this->actingAs($student)->get(route('mahasiswa.documents.index'))->assertSee('Terkunci - minimal 8 log bimbingan disetujui (2/8).');

        // Setelah 8 log disetujui → boleh mengumpulkan
        $logs = Logbook::query()->where('team_id', $team->id)->pluck('id');
        foreach (range($logs->count() + 1, 8) as $no) {
            Logbook::query()->create(['team_id' => $team->id, 'created_by' => $student->id, 'session_no' => $no, 'session_date' => now()->subDays(10 - $no), 'activity' => "Bimbingan {$no}", 'status' => 'disetujui']);
        }
        Logbook::query()->where('team_id', $team->id)->update(['status' => 'disetujui']);
        $upload()->assertSessionHasNoErrors();
    }
}
