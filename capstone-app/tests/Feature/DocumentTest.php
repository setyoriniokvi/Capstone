<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\DriveOperation;
use App\Models\Team;
use App\Models\User;
use App\Services\Drive\DriveGateway;
use App\Services\Drive\DriveOAuth;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\DemoTestCase;
use Tests\Fakes\FakeDrive;

/** Unggah dokumen dan sinkronisasi Google Drive. */
class DocumentTest extends DemoTestCase
{
    public function test_document_upload_is_idempotent_and_team_scoped(): void
    {
        $student = $this->user('mahasiswa2@gmail.com');
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $milestone = $team->period->documentMilestone('proposal');
        $teamDocument = fn () => Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->where('state', 'aktif')->sole();
        $before = $teamDocument()->versions()->count();
        $key = (string) Str::uuid();
        $file = UploadedFile::fake()->create('proposal.pdf', 200, 'application/pdf');

        // Pengumpulan per tim: unggahan anggota lain menjadi revisi dokumen tim yang sama
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => $file, 'idempotency_key' => $key])->assertSessionHasNoErrors();
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => $file, 'idempotency_key' => $key])->assertSessionHasNoErrors();
        $document = $teamDocument();
        $this->assertSame($before + 1, $document->versions()->count(), 'Kirim ulang dengan kunci sama tidak membuat duplikat (F41)');
        $this->assertSame($student->id, $document->latestVersion()->first()->uploaded_by);

        // Revisi
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('v2.pdf', 200, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()]);
        $this->assertSame($before + 2, $document->versions()->count());

        // Nama file otomatis "Namadokumen_Namatim.ext"; tiap revisi tersimpan terpisah walau namanya sama
        [$first, $second] = $document->versions()->latest('revision_no')->take(2)->get()->reverse()->values()->all();
        $expected = $milestone->name.'_'.$team->name.'.pdf';
        $this->assertSame([$expected, $expected], [$first->stored_name, $second->stored_name]);
        $this->assertNotSame($first->local_path, $second->local_path);
        $this->assertStringContainsString($expected, $this->actingAs($student)->get(route('documents.download', $second))->headers->get('Content-Disposition'));

        // F36 — sesama anggota tim boleh membuka dokumen tim; mahasiswa tim lain tidak
        $version = $document->latestVersion()->first();
        $this->actingAs($this->user('mahasiswa@gmail.com'))->get(route('documents.download', $version))->assertOk();
        $this->actingAs($this->user('mahasiswa4@gmail.com'))->get(route('documents.download', $version))->assertForbidden();
        $this->actingAs($this->user('dosen@gmail.com'))->get(route('documents.download', $version))->assertOk();
        $this->actingAs($this->user('dosen5@gmail.com'))->get(route('documents.download', $version))->assertForbidden();

        // Tipe file tidak valid ditolak
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('x.exe', 10), 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('file');

        // Tipe file mengikuti pengaturan admin per milestone
        $milestone->update(['allowed_types' => ['pdf']]);
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('slide.pptx', 10), 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors(['file' => 'Format file harus PDF.']);

        // Setelah deadline: unggah ulang ditolak (Overdue), tombol nonaktif; tidak ada lagi penanda "terlambat"
        $versions = $document->versions()->count();
        $milestone->update(['due_at' => now()->subMinute()]);
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('telat.pdf', 50, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors(['file' => 'Deadline '.$milestone->name.' sudah lewat (Overdue); dokumen tidak dapat diunggah lagi.']);
        $this->assertSame($versions, $document->versions()->count());
        // Sudah dikumpulkan → tanpa label Overdue, tetapi Unggah file ulang nonaktif
        $page = $this->actingAs($student)->get(route('mahasiswa.documents.index', ['rentang' => 'semua']))->assertOk()
            ->assertDontSee('terlambat');
        $overdue = fn (string $html) => substr_count($html, '>Overdue</span>');
        $before = $overdue($page->getContent());
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>\s*<svg[^>]*>.*?<\/svg>\s*Unggah file ulang/s', $page->getContent());
        // Belum dikumpulkan → label Overdue muncul untuk milestone ini
        $document->update(['state' => 'trash']);
        $this->assertSame($before + 1, $overdue($this->actingAs($student)->get(route('mahasiswa.documents.index', ['rentang' => 'semua']))->getContent()));
        $this->assertFalse(Schema::hasColumn('documents', 'is_late'));
    }

    public function test_every_document_milestone_matches_the_default_deadline_filter(): void
    {
        $period = Team::query()->where('name', 'Tim Arunika')->first()->period;
        $total = $period->milestones()->where('kind', 'dokumen')->count();
        $this->assertGreaterThan(1, $total);

        $html = $this->actingAs($this->user('mahasiswa2@gmail.com'))->get(route('mahasiswa.documents.index'))->assertOk()->getContent();

        // Pilihan bawaan "Semua" harus cocok dengan seluruh milestone, bukan hanya yang pertama
        $this->assertSame($total, preg_match_all('/data-filter-rentang="semua[^"]*"/', $html));
    }

    public function test_drive_sync_updates_same_file_and_records_failures(): void
    {
        config(['capstone.drive.enabled' => true]);
        $team = Team::query()->where('name', 'Tim Arunika')->first();
        $fake = new FakeDrive;
        $this->app->instance(DriveGateway::class, $fake);

        $student = $this->user('mahasiswa3@gmail.com');
        $milestone = $team->period->documentMilestone('proposal');

        // Folder Drive diisi per milestone dokumen di halaman periode: tautan folder maupun ID diterima
        $admin = $this->user('admin@gmail.com');
        $period = $team->period;
        $identity = ['name' => $period->name, 'academic_year' => $period->academic_year, 'semester' => $period->semester, 'prodi_name' => $period->prodi_name,
            'starts_on' => $period->starts_on->toDateString(), 'ends_on' => $period->ends_on->toDateString(), 'min_approved_logbooks' => $period->min_approved_logbooks];
        $rule = $period->registrationRule()->with('courses', 'specializations')->first();
        $identity['rule'] = ['min_sks' => $rule->min_sks, 'min_members' => $rule->min_members, 'max_members' => $rule->max_members,
            'require_distinct_region' => $rule->require_distinct_region ? '1' : '0', 'require_distinct_specialization' => $rule->require_distinct_specialization ? '1' : '0',
            'courses' => $rule->courses->map(fn ($c) => $c->code.' - '.$c->name)->implode(PHP_EOL), 'specializations' => $rule->specializations->pluck('name')->implode(PHP_EOL)];
        $this->actingAs($admin)->get(route('admin.periods.edit', $period))->assertOk()->assertSee('drive_folders['.$milestone->id.']', false);
        $this->actingAs($admin)->put(route('admin.periods.update', $period), $identity + ['drive_folders' => [$milestone->id => 'bukan tautan']])
            ->assertSessionHasErrors('drive_folders.'.$milestone->id);
        $this->actingAs($admin)->put(route('admin.periods.update', $period), $identity + ['drive_folders' => [$milestone->id => 'https://drive.google.com/drive/folders/proposalFolder01?usp=sharing']])
            ->assertSessionHasNoErrors();
        $this->assertSame('proposalFolder01', $milestone->fresh()->drive_folder_id);
        $milestone->refresh();

        // Mulai dari milestone tanpa pengumpulan agar dokumen tim baru dibuat
        Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->delete();
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('a.pdf', 50, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()]);
        $document = Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->sole();
        $this->assertSame('file-1', $document->drive_file_id);
        $this->assertSame('berhasil', $document->versions()->first()->sync_status);
        $this->assertSame(['create', 'share'], array_column($fake->calls, 0));

        // Revisi memperbarui file yang sama (F37)
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('b.pdf', 50, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()]);
        $this->assertSame('update', end($fake->calls)[0]);
        $this->assertSame('file-1', $document->fresh()->drive_file_id);
        $this->assertSame(2, $document->fresh()->current_revision);

        // Server hanya transit: setelah tersinkron, salinan lokal revisi 1 & 2 dihapus; file dibuka lewat aplikasi dari Drive.
        // Revisi lama tidak disimpan (Drive sudah tertimpa revisi terbaru).
        $synced = $document->versions()->get(); // terbaru dulu
        $synced->each(fn ($v) => Storage::disk('local')->assertMissing($v->local_path));
        $body = $this->actingAs($student)->get(route('documents.download', $synced->first()))->assertOk()->streamedContent();
        $this->assertSame('isi-drive-file-1', $body);
        $this->actingAs($student)->get(route('documents.download', $synced->last()))->assertNotFound();

        // Kegagalan: versi lama tetap tercatat sebagai versi terkini (F40)
        $fake->fail = true;
        try {
            $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('c.pdf', 50, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()]);
        } catch (RuntimeException) {
            // job sync berjalan sinkron di test; exception diteruskan untuk retry antrean
        }
        $document->refresh();
        $this->assertSame(2, $document->current_revision);
        $this->assertSame('gagal', DocumentVersion::query()->where('document_id', $document->id)->where('revision_no', 3)->value('sync_status'));
        // Sinkron gagal: file tetap di server dan tetap bisa dibuka (revisi terbaru); mahasiswa tidak melihat status sinkron.
        $failed = DocumentVersion::query()->where('document_id', $document->id)->where('revision_no', 3)->first();
        Storage::disk('local')->assertExists($failed->local_path);
        $this->actingAs($student)->get(route('documents.download', $failed))->assertOk();
        $this->actingAs($student)->get(route('mahasiswa.documents.index'))->assertDontSee('Sinkronisasi ke Google Drive')->assertDontSee('Coba lagi');
        $this->assertDatabaseHas('drive_operations', ['document_id' => $document->id, 'status' => 'gagal']);

        // Mahasiswa tidak dapat menghapus pengumpulan; tombolnya kini "Unggah file ulang"
        $this->assertFalse(Route::has('mahasiswa.documents.destroy'));
        $this->actingAs($student)->delete('/mahasiswa/dokumen/'.$document->id)->assertStatus(405);
        $fake->fail = false;
        $this->actingAs($student)->get(route('mahasiswa.documents.index'))->assertOk()
            ->assertSee('Unggah file ulang')->assertDontSee('data-confirm-label="Hapus"', false);
        $this->assertSame('aktif', $document->fresh()->state);

        // Hapus oleh admin (permanen); gagal Drive → dokumen tidak berubah (F38)
        $admin = User::query()->where('role', 'admin')->first();
        $fake->fail = true;
        $this->actingAs($admin)->delete(route('admin.documents.destroy', $document))->assertSessionHasErrors('document');
        $this->assertModelExists($document);
        $fake->fail = false;
        $this->actingAs($admin)->delete(route('admin.documents.destroy', $document))->assertSessionHasNoErrors();
        $this->assertModelMissing($document);
        $this->assertSame('delete', end($fake->calls)[0]);

        // Gagal berbagi akses ke pemilik (mis. email bukan akun Google) tidak menggagalkan sinkronisasi
        $fake->failShare = true;
        $this->actingAs($student)->post(route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('a.pdf', 50, 'application/pdf'), 'idempotency_key' => (string) Str::uuid()]);
        $shared = Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->where('state', 'aktif')->sole();
        $this->assertSame('berhasil', $shared->versions()->first()->sync_status);
        $this->assertTrue(DriveOperation::query()->where('document_id', $shared->id)->where('action', 'share')->where('status', 'gagal')->exists());
        $fake->failShare = false;
    }

    public function test_admin_connects_google_drive_with_oauth(): void
    {
        config(['capstone.drive.auth' => 'oauth']);
        $this->integrations(['drive_client_id' => 'cid', 'drive_client_secret' => 'secret']);
        Storage::fake('local');
        Cache::flush();
        $admin = User::query()->where('role', 'admin')->first();
        $idToken = 'x.'.rtrim(strtr(base64_encode(json_encode(['email' => 'pribadi@gmail.com'])), '+/', '-_'), '=').'.y';
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'akses-1', 'refresh_token' => 'refresh-1',
                'expires_in' => 3599, 'scope' => 'openid email https://www.googleapis.com/auth/drive', 'id_token' => $idToken]),
            'oauth2.googleapis.com/revoke' => Http::response([]),
        ]);

        // Belum terhubung → tombol Hubungkan; mengarah ke halaman persetujuan Google dengan state
        $this->actingAs($admin)->get(route('admin.config.index'))->assertOk()->assertSee('Hubungkan akun Google')->assertSee(route('admin.drive.callback'));
        $redirect = $this->actingAs($admin)->get(route('admin.drive.connect'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame(['cid', 'offline', 'consent'], [$query['client_id'], $query['access_type'], $query['prompt']]);

        // state salah ditolak; state benar → token tersimpan terenkripsi, email akun tampil
        $this->actingAs($admin)->withSession(['gdrive_oauth_state' => 'abc'])->get(route('admin.drive.callback', ['state' => 'salah', 'code' => 'k']))
            ->assertSessionHasErrors('drive');
        $this->actingAs($admin)->withSession(['gdrive_oauth_state' => 'abc'])->get(route('admin.drive.callback', ['state' => 'abc', 'code' => 'k']))
            ->assertRedirect(route('admin.config.index'))->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('refresh-1', Storage::disk('local')->get('google-drive-oauth.json'));
        $oauth = app(DriveOAuth::class);
        $this->assertSame('pribadi@gmail.com', $oauth->status()['email']);
        $this->assertSame('akses-1', $oauth->accessToken());
        $this->actingAs($admin)->get(route('admin.config.index'))->assertSee('pribadi@gmail.com')->assertSee('Hubungkan ulang');

        // Putuskan → token dihapus
        $this->actingAs($admin)->delete(route('admin.drive.disconnect'))->assertRedirect(route('admin.config.index'));
        $this->assertNull($oauth->status());
    }
}
