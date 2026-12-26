<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use App\Services\Reminders\PendingWork;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Report & Reminder (tab Dosen / Mahasiswa), Log Reminder, Rekap Nilai, dan urutan menu Pemantauan admin. */
class MonitoringTablesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
        $this->admin = User::query()->where('role', 'admin')->first();
        $this->withSession([Period::WORKSPACE_KEY => Period::active()->id]);
    }

    public function test_monitoring_assessments_table_and_controls(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.monitoring.assessments'))->assertOk()
            // Kolom Status (Lengkap / Belum lengkap) kembali ditampilkan sebelum Reminder terakhir (revisi meeting)
            ->assertSeeInOrder(['<th>Dosen</th>', '<th>Tim Uji</th>', '<th>Tim Bimbing</th>', '<th>Komponen Penilaian</th>', '<th>Status</th>', '<th>Reminder terakhir</th>'], false)
            ->assertSee('lengkap')
            ->assertSee('Tim uji / bimbing')->assertSee('data-filter-own', false)->assertSee('<option value="pembimbing">Tim Bimbing</option>', false)
            ->assertSeeInOrder(['id="cari-dosen"', 'id="urut-monitoring-nilai"', 'id="peran"', 'id="status"'], false)
            ->assertSee('data-page-size="10"', false)->assertSee('<option value="0">Semua</option>', false)
            ->assertSee('tim)')->assertDontSee('<th>Kontak</th>', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/Belum dinilai|Sudah dinilai/', $html);
        // Tab Dosen bawaan: judul Report & Reminder, tab Mahasiswa, status bawaan "Belum dinilai", tombol kirim reminder
        $this->assertStringContainsString('Report &amp; Reminder', $html);
        $this->assertStringContainsString(route('admin.monitoring.assessments', ['tab' => 'mahasiswa']), $html);
        $this->assertStringContainsString('<option value="belum" selected>Belum dinilai</option>', $html);
        $this->assertStringContainsString('Kirim reminder ke dosen terpilih', $html);
    }

    public function test_student_tab_lists_missing_documents_and_peer_reviews_without_reminder(): void
    {
        $period = Period::active();
        $team = Team::query()->where('period_id', $period->id)->where('status', 'diterima')->firstOrFail();
        $milestone = $period->milestones()->where('kind', 'dokumen')->firstOrFail();
        // Milestone sudah dibuka & lewat deadline, tim belum mengumpulkan
        $milestone->update(['starts_at' => now()->subWeeks(2), 'due_at' => now()->subDay()]);
        Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->update(['state' => 'dihapus']);
        $student = $team->members()->where('invite_status', 'diterima')->firstOrFail()->user;

        $html = $this->actingAs($this->admin)->get(route('admin.monitoring.assessments', ['tab' => 'mahasiswa']))->assertOk()
            ->assertSee('aria-current="page"', false)
            ->assertSeeInOrder(['<th>Mahasiswa</th>', '<th>Tim</th>', '<th>Dokumen belum dikumpulkan</th>', '<th>Peer review</th>', '<th>Status</th>'], false)
            ->assertSeeInOrder(['id="cari-mahasiswa"', 'id="urut-report-mahasiswa"', 'id="kekurangan"', 'id="status-mahasiswa"'], false)
            ->assertSee($student->name)->assertSee($milestone->name)->assertSee('lewat deadline')->assertSee('rekan dinilai')
            ->assertDontSee('Kirim reminder ke dosen terpilih')->assertDontSee('name="lecturer_ids[]"', false)
            ->getContent();
        $this->assertStringContainsString('data-filter-kekurangan="dokumen', $html);

        $rows = app(PendingWork::class)->incompleteStudentWork($period);
        $row = $rows->first(fn ($r) => $r['student']->is($student));
        $this->assertTrue($row['documents']->contains('id', $milestone->id));
        $this->assertFalse($row['complete']);
    }

    public function test_reminder_history_moved_to_log(): void
    {
        $this->actingAs($this->admin)->get(route('admin.reminders.index'))->assertOk()
            ->assertDontSee('<h2 class="panel-title">Riwayat pengiriman', false)->assertSee(route('admin.logs.index', ['tab' => 'reminder']), false);
        $this->actingAs($this->admin)->get(route('admin.logs.index', ['tab' => 'reminder']))->assertOk()
            ->assertSee('Log Reminder')->assertSee('Riwayat pengiriman reminder')->assertSee('name="tab" value="reminder"', false);
    }

    public function test_document_sync_uses_search_sort_status_dropdown_and_page_size(): void
    {
        $this->actingAs($this->admin)->get(route('admin.logs.index', ['tab' => 'drive', 'per_page' => 25, 'q' => 'Arunika', 'status' => 'menunggu']))->assertOk()
            ->assertSeeInOrder(['name="q"', 'id="urut-dokumen"', 'name="status"'], false)
            ->assertSee('<option value="menunggu" selected', false)
            ->assertSee('id="per-halaman-dokumen"', false)->assertSee('<option value="25" selected', false)
            ->assertDontSee('btn btn-sm btn-primary">Semua', false);
    }

    public function test_recap_columns_include_class_and_component_clo(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.recap.index'))->assertOk()
            ->assertSeeInOrder(['>NIM<', '>Nama<', '>Kelas<', '>Nama Tim<', 'Proposal', '>NA<', '>CLO1<', 'PLO01-CLO10'], false)
            ->assertSee('id="cari-rekap"', false)->assertSee('id="urut-rekap"', false)->assertSee('id="per-halaman-rekap"', false)
            ->getContent();
        $this->assertStringContainsString('colspan=', $html);
    }

    public function test_reminder_menu_sits_above_document_sync(): void
    {
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSeeInOrder(['Tim Mahasiswa', 'Report &amp; Reminder', 'Reminder Otomatis', 'Raw Data Penilaian', 'Rekap Penilaian'], false);
    }
}
