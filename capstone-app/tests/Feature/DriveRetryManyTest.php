<?php

namespace Tests\Feature;

use App\Jobs\SyncDocumentVersion;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Period;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Log Sinkronisasi Drive: centang dokumen lalu "Unggah ulang"; hanya yang gagal / menunggu yang dikirim lagi. */
class DriveRetryManyTest extends TestCase
{
    use RefreshDatabase;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        config(['capstone.drive.enabled' => true]);
        Queue::fake();
        $this->period = Period::active();
        $this->actingAs(User::query()->where('role', 'admin')->first())->withSession([Period::WORKSPACE_KEY => $this->period->id]);
    }

    private function version(string $status, ?Document $document = null): DocumentVersion
    {
        $document ??= Document::query()->whereHas('team', fn ($t) => $t->where('period_id', $this->period->id))->firstOrFail();

        return $document->versions()->create([
            'revision_no' => (int) $document->versions()->max('revision_no') + 1, 'original_name' => 'a.pdf', 'stored_name' => "{$status}.pdf",
            'mime' => 'application/pdf', 'size' => 10, 'local_path' => "documents/{$status}/a.pdf", 'checksum' => 'x',
            'idempotency_key' => (string) Str::uuid(), 'sync_action' => 'create', 'uploaded_by' => $document->owner_id,
        ])->forceFill(['sync_status' => $status, 'sync_attempts' => 3, 'sync_error' => $status === 'gagal' ? 'Putus' : null]);
    }

    public function test_only_failed_and_waiting_versions_are_uploaded_again(): void
    {
        $versions = collect(['gagal', 'menunggu', 'berhasil', 'proses', 'dilewati'])->mapWithKeys(fn ($s) => [$s => tap($this->version($s))->save()]);

        $this->post(route('admin.documents.retry-many'), ['version_ids' => $versions->pluck('id')->all()])
            ->assertSessionHasNoErrors()->assertSessionHas('status', '2 dokumen dijadwalkan untuk diunggah ulang.');

        Queue::assertPushed(SyncDocumentVersion::class, 2);
        $failed = $versions['gagal']->fresh();
        $this->assertSame(['menunggu', 0, null], [$failed->sync_status, (int) $failed->sync_attempts, $failed->sync_error]);
        foreach (['berhasil', 'proses', 'dilewati'] as $status) {
            $this->assertSame([$status, 3], [$versions[$status]->fresh()->sync_status, (int) $versions[$status]->fresh()->sync_attempts]);
        }
    }

    public function test_nothing_is_sent_without_an_eligible_version_in_the_open_period(): void
    {
        $done = tap($this->version('berhasil'))->save();
        $this->post(route('admin.documents.retry-many'), ['version_ids' => [$done->id]])->assertSessionHasErrors('sync');
        $this->post(route('admin.documents.retry-many'), [])->assertSessionHasErrors('version_ids');

        // Dokumen periode lain diabaikan walau berstatus gagal
        $other = $this->period->replicate()->fill(['name' => 'Periode lain']);
        $other->save();
        $failed = tap($this->version('gagal'))->save();
        $failed->document->team->forceFill(['period_id' => $other->id])->saveQuietly();
        $this->post(route('admin.documents.retry-many'), ['version_ids' => [$failed->id]])->assertSessionHasErrors('sync');
        Queue::assertNothingPushed();
    }

    public function test_log_shows_checkboxes_and_marks_retryable_rows(): void
    {
        $failed = tap($this->version('gagal'))->save();
        $done = tap($this->version('berhasil'))->save();
        $page = $this->get(route('admin.logs.index', ['tab' => 'drive']))->assertOk()->assertSee('Unggah ulang')->assertSee('data-select-all', false);
        $this->assertMatchesRegularExpression('/value="'.$failed->id.'" data-select-row\s+data-retryable/', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('/value="'.$done->id.'" data-select-row\s+data-retryable/', $page->getContent());
    }
}
