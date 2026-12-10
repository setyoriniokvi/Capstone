<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\MasterDataController;
use App\Models\Clo;
use App\Models\Document;
use App\Models\Indicator;
use App\Models\Logbook;
use App\Models\Milestone;
use App\Models\Period;
use App\Models\PeriodIntegration;
use App\Models\Team;
use App\Models\User;
use App\Services\Drive\DriveGateway;
use App\Services\Drive\DriveOAuth;
use App\Services\Reminders\FonnteClient;
use App\Support\PeriodContext;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Revisi hasil meeting: batas ukuran file per milestone, kartu dokumen & info centang di form penilaian dosen, menu
 * Konfigurasi (WhatsApp & Google Drive per periode), menu Log + Master Data (CRUD, hapus dengan ketik "Hapus <nama>"),
 * impor CLO / indikator / rubrik dokumen, dan kotak "Bekukan kolom".
 */
class MeetingRevisionTest extends TestCase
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
        $this->admin = User::query()->where('role', 'admin')->first();
        $this->period = Period::active();
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession([Period::WORKSPACE_KEY => $this->period->id]);
    }

    public function test_milestone_max_size_is_set_by_admin_and_enforced_on_upload(): void
    {
        $milestone = $this->period->documentMilestone('proposal');
        $this->assertSame(10, $milestone->maxSizeMb()); // milestone lama: 10 MB

        $this->asAdmin()->get(route('admin.periods.edit', $this->period))->assertOk()
            ->assertSee('Ukuran maksimal file')->assertSee('name="max_size_mb"', false)->assertSee('50 MB');
        $payload = ['category' => 'dokumen', 'name' => $milestone->name, 'document_type' => 'proposal', 'allowed_types' => ['pdf'],
            'starts_at' => $milestone->starts_at->format('Y-m-d H:i'), 'due_at' => $milestone->due_at->format('Y-m-d H:i')];
        $this->asAdmin()->put(route('admin.milestones.update', $milestone), $payload + ['max_size_mb' => 7])->assertSessionHasErrors('max_size_mb');
        $this->asAdmin()->put(route('admin.milestones.update', $milestone), $payload + ['max_size_mb' => 5])->assertSessionHasNoErrors();
        $this->assertSame(5, $milestone->fresh()->maxSizeMb());

        // Mahasiswa: maks. 5 MB
        $student = User::query()->where('email', 'mahasiswa2@gmail.com')->firstOrFail();
        $milestone->update(['starts_at' => now()->subDay(), 'due_at' => now()->addWeek()]);
        $this->actingAs($student)->get(route('mahasiswa.documents.index'))->assertSee('maks. 5 MB');
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), [
            'file' => UploadedFile::fake()->create('proposal.pdf', 6 * 1024, 'application/pdf'), 'idempotency_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors(['file' => 'Ukuran file maksimal 5 MB.']);
    }

    public function test_assessment_form_shows_team_documents_and_multi_check_hint(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $supervisor = $team->supervisor->lecturer;
        $page = $this->actingAs($supervisor)->get(route('dosen.assessments.edit', [$team, 'proposal']))->assertOk()
            ->assertSee('Dokumen Tim')->assertSee('Baris yang dicentang akan mengikuti nilai baris tercentang paling atas.')
            ->assertSee('Jangan tampilkan lagi');
        $document = Document::query()->where('team_id', $team->id)->where('document_type', 'proposal')->where('state', 'aktif')->first();
        if ($document) {
            $page->assertSee(route('documents.download', $document->versions()->first()), false)->assertSee('Revisi '.$document->versions()->first()->revision_no);
        } else {
            $page->assertSee('Tim belum mengumpulkan dokumen ini.');
        }
    }

    public function test_configuration_menu_stores_encrypted_credentials_per_period(): void
    {
        config(['capstone.fonnte.token' => null, 'capstone.drive.oauth.client_id' => null, 'capstone.drive.oauth.client_secret' => null]);
        $this->asAdmin()->get(route('admin.config.index'))->assertOk()
            ->assertSee('WhatsApp (Fonnte)')->assertSee('Folder Google Drive Database')->assertDontSee('Client Secret');
        // Client ID / Client Secret Google Drive ada di kartu Koneksi Google Drive (Sinkronisasi Dokumen)
        $this->asAdmin()->get(route('admin.documents.index'))->assertOk()
            ->assertSee('Koneksi Google Drive')->assertSee('Client Secret')->assertSee('Redirect URI');

        $this->asAdmin()->put(route('admin.config.whatsapp'), ['fonnte_token' => 'rahasia-token-1234', 'wa_sender' => '0812 3456 7890'])->assertSessionHasNoErrors();
        $this->asAdmin()->put(route('admin.drive.credentials'), ['drive_auth' => 'oauth', 'drive_client_id' => 'cid.apps.googleusercontent.com', 'drive_client_secret' => 'secret-abcd'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.documents.index'));

        $raw = DB::table('period_integrations')->where('period_id', $this->period->id)->first();
        $this->assertNotSame('rahasia-token-1234', $raw->fonnte_token); // terenkripsi
        $this->assertSame('081234567890', $raw->wa_sender);
        // Field berisi nilai saat ini dalam input password (disensor titik, tombol mata untuk melihat)
        $this->asAdmin()->get(route('admin.config.index'))->assertSee('value="rahasia-token-1234"', false)->assertDontSee('Tersimpan:');
        $this->asAdmin()->get(route('admin.documents.index'))->assertSee('value="secret-abcd"', false)->assertDontSee('Tersimpan:');

        PeriodContext::using($this->period, function () {
            $this->assertTrue(app(FonnteClient::class)->configured());
            $this->assertTrue(app(DriveOAuth::class)->configured());
            Http::fake(['api.fonnte.com/send' => Http::response(['status' => true])]);
            app(FonnteClient::class)->send('081200000000', 'uji');
            Http::assertSent(fn ($request) => $request->header('Authorization')[0] === 'rahasia-token-1234');
        });

        // Field dikosongkan = periode tanpa token (tidak ada cadangan .env)
        $this->asAdmin()->put(route('admin.config.whatsapp'), ['fonnte_token' => '', 'wa_sender' => ''])->assertSessionHasNoErrors();
        $this->assertNull(PeriodIntegration::query()->where('period_id', $this->period->id)->first()->fonnte_token);
        config(['capstone.fonnte.token' => 'token-env']);
        PeriodIntegration::forget($this->period->id);
        PeriodContext::using($this->period, fn () => $this->assertFalse(app(FonnteClient::class)->configured()));
    }

    public function test_drive_mode_is_chosen_per_period_with_service_account_json(): void
    {
        PeriodContext::using($this->period, fn () => $this->assertSame('oauth', PeriodIntegration::driveAuth())); // bawaan

        // File yang bukan kunci service account ditolak
        $bad = UploadedFile::fake()->createWithContent('kunci.json', '{"type":"authorized_user"}');
        $this->asAdmin()->put(route('admin.drive.credentials'), ['drive_auth' => 'service_account', 'drive_service_account' => $bad])
            ->assertSessionHasErrors('drive_service_account');

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $json = json_encode(['type' => 'service_account', 'client_email' => 'capstone@proyek.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']);
        $file = UploadedFile::fake()->createWithContent('kunci.json', $json);
        $this->asAdmin()->put(route('admin.drive.credentials'), ['drive_auth' => 'service_account', 'drive_service_account' => $file])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.documents.index'));

        $raw = DB::table('period_integrations')->where('period_id', $this->period->id)->first();
        $this->assertSame('service_account', $raw->drive_auth);
        $this->assertStringNotContainsString('PRIVATE KEY', $raw->drive_service_account); // terenkripsi
        $this->asAdmin()->get(route('admin.documents.index'))->assertSee('Mode service account')->assertSee('capstone@proyek.iam.gserviceaccount.com');

        // Klien Drive memakai service account periode itu (JWT bearer), bukan akun OAuth
        PeriodIntegration::forget($this->period->id);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'sa-token']),
            'www.googleapis.com/drive/v3/files*' => Http::response(['id' => 'folder-1']),
        ]);
        PeriodContext::using($this->period, fn () => $this->assertSame('folder-1', app(DriveGateway::class)->createFolder('Uji', null)));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'drive/v3/files') && $request->header('Authorization')[0] === 'Bearer sa-token');

        // Simpan lagi tanpa file baru: file lama tetap dipakai; kembali ke OAuth tetap bisa
        $this->asAdmin()->put(route('admin.drive.credentials'), ['drive_auth' => 'oauth'])->assertSessionHasNoErrors();
        $raw = DB::table('period_integrations')->where('period_id', $this->period->id)->first();
        $this->assertSame('oauth', $raw->drive_auth);
        $this->assertNotNull($raw->drive_service_account);
    }

    public function test_drive_folders_are_shared_between_configuration_and_period_settings(): void
    {
        $milestone = $this->period->milestones()->where('kind', 'dokumen')->firstOrFail();
        $folder = 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQrStUv';
        $this->asAdmin()->put(route('admin.config.folders'), ['drive_folders' => [$milestone->id => $folder]])->assertSessionHasNoErrors();
        $this->assertSame('1AbCdEfGhIjKlMnOpQrStUv', $milestone->fresh()->drive_folder_id);
        $this->asAdmin()->get(route('admin.periods.edit', $this->period))->assertSee($folder);
        $this->asAdmin()->put(route('admin.config.folders'), ['drive_folders' => [$milestone->id => 'bukan tautan']])->assertSessionHasErrors("drive_folders.{$milestone->id}");
    }

    public function test_master_data_tabs_and_typed_delete(): void
    {
        foreach (array_keys(MasterDataController::TABS) as $tab) {
            $this->asAdmin()->get(route('admin.master-data.index', ['tab' => $tab]))->assertOk()->assertSee('Master Data');
        }
        $this->asAdmin()->get(route('admin.master-data.index', ['tab' => 'penilaian']))->assertSee('Hanya dilihat');

        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $this->asAdmin()->delete(route('admin.master-data.teams.destroy', $team), ['confirm_text' => 'hapus tim arunika'])->assertSessionHasErrors('confirm_text');
        $this->assertModelExists($team);
        $this->asAdmin()->delete(route('admin.master-data.teams.destroy', $team), ['confirm_text' => 'Hapus '.$team->name])->assertSessionHasNoErrors();
        $this->assertModelMissing($team);
        $this->assertSame(0, Logbook::query()->where('team_id', $team->id)->count());
    }

    public function test_master_data_deletes_student_account_with_its_data(): void
    {
        $student = User::query()->where('email', 'mahasiswa2@gmail.com')->firstOrFail();
        $this->asAdmin()->delete(route('admin.master-data.students.destroy', $student), ['confirm_text' => 'Hapus '.$student->name])->assertSessionHasNoErrors();
        $this->assertModelMissing($student);
        $this->assertFalse(DB::table('team_members')->where('user_id', $student->id)->exists());
    }

    public function test_lecturer_in_another_period_is_only_detached(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $lecturer = $team->supervisor->lecturer;
        $otherId = DB::table('periods')->insertGetId(['name' => 'Periode Lain', 'academic_year' => '2027/2028', 'semester' => 'Ganjil',
            'starts_on' => now()->toDateString(), 'ends_on' => now()->addMonths(4)->toDateString(), 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('period_users')->insert(['period_id' => $otherId, 'user_id' => $lecturer->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->asAdmin()->delete(route('admin.master-data.lecturers.destroy', $lecturer), ['confirm_text' => 'Hapus '.$lecturer->name])->assertSessionHasNoErrors();
        $this->assertModelExists($lecturer);
        $this->assertFalse(DB::table('period_users')->where('period_id', $this->period->id)->where('user_id', $lecturer->id)->exists());
        $this->assertTrue(DB::table('period_users')->where('period_id', $otherId)->where('user_id', $lecturer->id)->exists());
        $this->assertFalse(DB::table('team_lecturers')->where('team_id', $team->id)->where('lecturer_id', $lecturer->id)->exists());
    }

    public function test_master_data_logbook_crud(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $next = (int) $team->logbooks()->max('session_no') + 1;
        $this->asAdmin()->post(route('admin.master-data.logbooks.store'), [
            'team_id' => $team->id, 'session_date' => now()->toDateString(), 'activity' => 'Bimbingan dari admin', 'status' => 'disetujui',
        ])->assertSessionHasNoErrors();
        $log = Logbook::query()->where('team_id', $team->id)->where('session_no', $next)->firstOrFail();
        $this->assertSame('disetujui', $log->status);
        $this->asAdmin()->put(route('admin.master-data.logbooks.update', $log), [
            'session_date' => now()->toDateString(), 'activity' => 'Diubah', 'status' => 'menunggu',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Diubah', $log->fresh()->activity);
        $this->asAdmin()->delete(route('admin.master-data.logbooks.destroy', $log), ['confirm_text' => "Hapus Log sesi {$next} {$team->name}"])->assertSessionHasNoErrors();
        $this->assertModelMissing($log);
    }

    public function test_reused_forms_return_to_master_data(): void
    {
        $student = User::query()->where('email', 'mahasiswa2@gmail.com')->firstOrFail();
        $from = route('admin.master-data.index', ['tab' => 'mahasiswa', 'q' => 'x']);
        $this->asAdmin()->from($from)->put(route('admin.students.update', $student), [
            '_return' => 'master-data', 'nim' => $student->nim, 'name' => $student->name, 'email' => $student->email, 'phone' => '081234567890',
            'sks_passed' => 120, 'origin_region' => 'Kota Bandung',
        ])->assertSessionHasNoErrors()->assertRedirect($from);
    }

    public function test_import_clo_indicator_and_rubric(): void
    {
        $components = array_keys(PeriodContext::using($this->period, fn () => config('capstone.components')));
        $this->asAdmin()->get(route('admin.imports.template', 'clo'))->assertOk();
        $this->asAdmin()->get(route('admin.clos.index'))->assertSee('Impor Excel / CSV')->assertSee('bobot_'.$components[0]);

        $upload = function (string $type, string $csv) {
            $this->asAdmin()->post(route('admin.imports.preview', $type), ['file' => UploadedFile::fake()->createWithContent("{$type}.csv", $csv)])
                ->assertRedirect(route('admin.imports.show', $type));

            return $this->asAdmin()->get(route('admin.imports.show', $type))->assertOk();
        };
        $commit = fn (string $type) => $this->asAdmin()->post(route('admin.imports.commit', $type), ['token' => Cache::get("import:{$this->admin->id}:{$type}")['token']])->assertSessionHasNoErrors();

        // CLO: kode baru ditambah, bobot per bentuk penilaian
        $header = 'kode_clo,kode_clo_igadis,komponen_penilaian,skema_penilaian,bobot_'.$components[0];
        $upload('clo', "{$header}\nCLO9,PLO02-CLO09,CLO impor,Dokumen,12.5\n,,tanpa kode,,\n")->assertSee('Kolom kode_clo wajib diisi.');
        $commit('clo');
        $clo = PeriodContext::using($this->period, fn () => Clo::query()->where('code', 'CLO9')->with('componentWeights')->firstOrFail());
        $this->assertSame(12.5, (float) $clo->weight);
        $this->assertSame($components[0], $clo->componentWeights->first()->component);

        // Indikator: CLO harus ada, skema label / kunci
        $upload('indikator', "kode_clo,kode_indikator,indikator,bukti,jenis_dokumen,skema,bobot_{$components[0]}\nCLO9,IMP1,Indikator impor,Bukti,Proposal,Dokumen + Lisan,5\nXXX,IMP2,Salah,,,Dokumen,\n")
            ->assertSee('CLO XXX belum ada di Resume CLO.');
        $commit('indikator');
        $indicator = PeriodContext::using($this->period, fn () => Indicator::query()->where('code', 'IMP1')->firstOrFail());
        $this->assertSame(['dokumen_lisan', ['proposal']], [$indicator->scheme, $indicator->document_types]);

        // Rubrik: semua level wajib; indikator yang sudah berubrik diperbarui
        $upload('rubrik', "kode_indikator,poin_penilaian,level_5,level_4,level_3,level_2,level_1,level_0\nIMP1,Poin,a,b,c,d,e,f\n")->assertSee('Baru');
        $commit('rubrik');
        $this->assertSame('a', $indicator->rubric()->first()->level_5);
        $upload('rubrik', "kode_indikator,poin_penilaian,level_5,level_4,level_3,level_2,level_1,level_0\nIMP1,Poin,A2,b,c,d,e,f\n")->assertSee('Perbarui');
        $commit('rubrik');
        $this->assertSame('A2', $indicator->rubric()->first()->level_5);
    }

    public function test_freeze_columns_checkbox_on_wide_tables(): void
    {
        foreach (['admin.students.index', 'admin.lecturers.index', 'admin.indicators.index', 'admin.rubrics.index', 'admin.raw-scores.index', 'admin.lecturer-topics.index'] as $route) {
            $this->asAdmin()->get(route($route))->assertOk()->assertSee('Bekukan kolom')->assertSee('data-freeze=', false);
        }
    }
}
