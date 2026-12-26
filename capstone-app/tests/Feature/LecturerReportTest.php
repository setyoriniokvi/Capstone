<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Menu "Report" dosen: pengumpulan dokumen tim bimbingan & tim uji. */
class LecturerReportTest extends TestCase
{
    use RefreshDatabase;

    private Period $period;

    private Team $arunika;

    private Team $lintang;

    /** Pembimbing Tim Lintang sekaligus penguji Tim Arunika (DemoSeeder) */
    private User $lecturer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->period = Period::active();
        $this->arunika = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $this->lintang = Team::query()->where('name', 'Tim Lintang')->firstOrFail();
        $this->lecturer = $this->lintang->lecturers()->where('role', 'pembimbing')->firstOrFail()->lecturer;

        // Hanya proposal yang sudah dibuka: Arunika sudah mengumpulkan, Lintang belum (lewat deadline)
        $this->period->milestones()->where('kind', 'dokumen')->update(['starts_at' => now()->addMonth(), 'due_at' => now()->addMonths(2)]);
        $proposal = $this->period->documentMilestone('proposal');
        $proposal->update(['starts_at' => now()->subWeek(), 'due_at' => now()->subDay()]);
        Document::query()->where('team_id', $this->lintang->id)->delete();
        Document::query()->where('team_id', $this->arunika->id)->where('milestone_id', '!=', $proposal->id)->delete();
    }

    public function test_report_lists_supervised_and_examined_teams_with_document_status(): void
    {
        $html = $this->actingAs($this->lecturer)->get(route('dosen.report'))->assertOk()
            ->assertSeeInOrder(['<th>Nama tim</th>', '<th>Anggota</th>', '<th>Dokumen</th>', '<th>Jumlah bimbingan</th>', '<th>Peer review</th>'], false)
            ->assertSee('<option value="belum" selected>Belum mengumpulkan dokumen</option>', false)
            ->assertSee('Lewat deadline')->assertSee('Lihat detail')->assertSee('Topik dan Objek Final')->getContent();
        $this->assertMatchesRegularExpression('/data-team="'.$this->lintang->id.'"[^>]*data-filter-status="belum"/', $html);
        $this->assertMatchesRegularExpression('/data-team="'.$this->arunika->id.'"[^>]*data-filter-status="sudah"/', $html);
    }

    public function test_menu_sits_above_supporting_files_and_other_teams_are_hidden(): void
    {
        $this->actingAs($this->lecturer)->get(route('dosen.dashboard'))->assertOk()
            ->assertSeeInOrder([route('dosen.report'), route('files.index')], false);

        // Pembimbing Tim Arunika tidak melihat Tim Lintang; mahasiswa tidak bisa membuka report
        $other = $this->arunika->lecturers()->where('role', 'pembimbing')->firstOrFail()->lecturer;
        $this->actingAs($other)->get(route('dosen.report'))->assertOk()->assertSee('Tim Arunika')->assertDontSee('Tim Lintang');
        $this->actingAs($this->arunika->leader)->get(route('dosen.report'))->assertForbidden();
    }
}
