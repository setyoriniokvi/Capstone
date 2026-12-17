<?php

namespace Tests\Feature;

use App\Models\AssessmentComponent;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\OralRubricLevel;
use App\Models\PeerAspect;
use App\Models\Period;
use App\Models\PeriodIntegration;
use App\Models\Team;
use App\Models\User;
use App\Services\Drive\DriveGateway;
use App\Services\Drive\DriveOAuth;
use App\Services\ScoreCalculator;
use App\Support\PeriodContext;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Masukan pengguna: nilai Hasil Penilaian skala 100 di detail tim, koneksi Google Drive kedaluwarsa (halaman 503 yang
 * jelas + peringatan di Konfigurasi), hapus bentuk penilaian salinan di Periode baru, impor Rubrik Lisan & Peer Review.
 */
class FeedbackFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
        $this->admin = User::query()->where('role', 'admin')->firstOrFail();
        $this->period = Period::active();
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession([Period::WORKSPACE_KEY => $this->period->id]);
    }

    public function test_team_detail_shows_assessment_result_out_of_100(): void
    {
        $calculator = app(ScoreCalculator::class);
        // Tim demo yang punya penilaian final + pembimbingnya
        [$team, $row] = PeriodContext::using($this->period, function () use ($calculator) {
            foreach (Team::query()->where('status', 'diterima')->get() as $team) {
                $final = $calculator->componentSummary($team)->firstWhere('status', 'final');
                if ($final) {
                    return [$team, $final];
                }
            }
            $this->fail('Data demo tidak punya penilaian final.');
        });
        $supervisor = User::query()->findOrFail($team->lecturers()->where('role', 'pembimbing')->value('lecturer_id'));
        $score = number_format(round($row['points'] / $row['max'] * 100, 2), 2, ',', '.');

        $html = $this->actingAs($supervisor)->get(route('dosen.teams.supervised', ['tim' => $team->id]))->assertOk()->getContent();
        $this->assertStringContainsString($score.'</span> / <span class="tabular">100</span>', $html);
        // Poin bobot mentah tidak lagi tampil sebagai pembagi
        $this->assertStringNotContainsString('</span> / <span class="tabular">'.number_format($row['max'], 2, ',', '.').'</span>', $html);
    }

    public function test_expired_drive_connection_is_flagged_and_document_page_explains_503(): void
    {
        Storage::fake('local');
        Cache::flush();
        config(['capstone.drive.auth' => 'oauth']);
        PeriodIntegration::store($this->period->id, ['drive_client_id' => 'cid', 'drive_client_secret' => 'secret'], $this->admin->id);
        $oauth = app(DriveOAuth::class);
        PeriodContext::using($this->period, fn () => (fn () => $this->write(['refresh_token' => 'lama', 'email' => 'admin@gmail.com', 'connected_at' => now()->subDays(8)->toIso8601String()]))->call($oauth));
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        PeriodContext::using($this->period, function () use ($oauth) {
            $this->assertNull($oauth->status()['expired_at']);
            try {
                $oauth->accessToken();
                $this->fail('Token yang ditolak Google harus gagal.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('kedaluwarsa', $e->getMessage());
            }
            $this->assertNotNull($oauth->status()['expired_at']);
        });
        $this->asAdmin()->get(route('admin.config.index'))->assertOk()->assertSee('Koneksi kedaluwarsa sejak')->assertSee('Hubungkan ulang');

        // Dokumen yang sudah di Drive: gagal diambil → 503 dengan alasan yang jelas (bukan "Service Unavailable")
        $this->app->instance(DriveGateway::class, \Mockery::mock(DriveGateway::class, fn ($m) => $m->shouldReceive('download')->andThrow(new RuntimeException('Drive gagal'))));
        $version = DocumentVersion::query()->firstOrFail();
        Document::query()->whereKey($version->document_id)->update(['drive_file_id' => 'file-drive', 'current_version_id' => $version->id, 'state' => 'aktif']);
        // Storage palsu: file lokal versi ini tidak ada → diambil dari Drive

        $this->asAdmin()->get(route('documents.download', $version))->assertStatus(503)
            ->assertSee('koneksi Google Drive aplikasi terputus')->assertDontSee('Service Unavailable');
    }

    public function test_copied_assessment_component_can_be_removed_from_new_period(): void
    {
        $removed = AssessmentComponent::inPeriod(null)->get()->reject->isPeerReview()->first();
        $this->asAdmin()->get(route('admin.periods.create'))->assertOk()
            ->assertSee('name="removed_components[]" value="'.$removed->key.'"', false)->assertSee('toggleCopied', false);

        $this->asAdmin()->post(route('admin.periods.store'), [
            'name' => 'Capstone Genap', 'academic_year' => '2026/2027', 'semester' => 'genap', 'prodi_name' => 'S1 Sistem Informasi',
            'starts_on' => '2027-02-01', 'ends_on' => '2027-06-30', 'min_approved_logbooks' => 8,
            'rule' => ['min_sks' => 110, 'min_members' => 3, 'max_members' => 5],
            'removed_components' => [$removed->key],
            'windows' => [$removed->key => ['opens_at' => '2027-03-02T08:00', 'due_at' => '2027-03-10T23:59']],
        ])->assertSessionHasNoErrors();

        $new = Period::query()->where('name', 'Capstone Genap')->firstOrFail();
        $this->assertFalse(AssessmentComponent::inPeriod($new)->where('key', $removed->key)->exists());
        $this->assertFalse($new->assessmentWindows()->where('component', $removed->key)->exists());
        // Komponen lain tetap tersalin; data master bawaan & periode lain tidak berubah
        $this->assertTrue(AssessmentComponent::inPeriod($new)->exists());
        $this->assertTrue(AssessmentComponent::inPeriod(null)->where('key', $removed->key)->exists());
        $this->assertTrue(AssessmentComponent::inPeriod($this->period)->where('key', $removed->key)->exists());
    }

    public function test_import_oral_and_peer_rubrics_with_preview(): void
    {
        $upload = function (string $type, string $csv) {
            $this->asAdmin()->post(route('admin.imports.preview', $type), ['file' => UploadedFile::fake()->createWithContent("{$type}.csv", $csv)])
                ->assertRedirect(route('admin.imports.show', $type));

            return $this->asAdmin()->get(route('admin.imports.show', $type))->assertOk();
        };
        $commit = fn (string $type, string $route) => $this->asAdmin()->post(route('admin.imports.commit', $type), ['token' => Cache::get("import:{$this->admin->id}:{$type}")['token']])
            ->assertSessionHasNoErrors()->assertRedirect(route($route));

        $this->asAdmin()->get(route('admin.oral.index'))->assertOk()->assertSee('Impor Excel / CSV')->assertSee(route('admin.imports.template', 'lisan'));
        $this->asAdmin()->get(route('admin.peer-rubric.index'))->assertOk()->assertSee('Impor Excel / CSV')->assertSee(route('admin.imports.template', 'peer'));
        $this->asAdmin()->get(route('admin.imports.template', 'lisan'))->assertOk()->assertDownload('template-impor-lisan.csv');

        // Rubrik lisan: level yang ada diperbarui, level salah / faktor di luar rentang / duplikat ditolak
        $existing = PeriodContext::using($this->period, fn () => OralRubricLevel::query()->orderByDesc('level')->firstOrFail());
        $upload('lisan', "level,faktor,sebutan,perilaku\n{$existing->level},\"0,9\",Paham sekali,Menjelaskan semuanya\n7,1,Salah,x\n2,0.1,Faktor salah,x\n{$existing->level},1,Ganda,x\n")
            ->assertSee('Perbarui')->assertSee('level harus angka 1 sampai 5.')->assertSee('faktor harus angka 0,25–1,00.')->assertSee('muncul lebih dari sekali');
        $commit('lisan', 'admin.oral.index');
        $level = PeriodContext::using($this->period, fn () => OralRubricLevel::query()->where('level', $existing->level)->sole());
        $this->assertSame([0.9, 'Paham sekali', 'Menjelaskan semuanya'], [$level->factor, $level->label, $level->behavior]);

        // Rubrik peer review: nama sama (beda huruf besar/kecil) diperbarui, nama baru ditambah, kolom level wajib
        $aspect = PeriodContext::using($this->period, fn () => PeerAspect::query()->orderBy('sort_order')->firstOrFail());
        $count = PeriodContext::using($this->period, fn () => PeerAspect::query()->count());
        $name = mb_strtoupper($aspect->name);
        $upload('peer', "aspek,definisi,level_1,level_2,level_3,level_4,level_5\n\"{$name}\",Definisi baru,a,b,c,d,e\nInisiatif,Mau memulai pekerjaan,a,b,c,d,e\nTanpa level,Definisi,a,,c,d,e\n")
            ->assertSee('Perbarui')->assertSee('Baru')->assertSee('Kolom level_2 wajib diisi.');
        $commit('peer', 'admin.peer-rubric.index');
        PeriodContext::using($this->period, function () use ($aspect, $count) {
            $this->assertSame(['Definisi baru', 'e'], [$aspect->fresh()->definition, $aspect->fresh()->level_5]);
            $this->assertSame($count + 1, PeerAspect::query()->count());
            $this->assertSame('inisiatif', PeerAspect::query()->where('name', 'Inisiatif')->value('key'));
        });
    }
}
