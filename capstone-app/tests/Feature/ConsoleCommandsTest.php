<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Milestone;
use App\Models\Period;
use App\Models\Team;
use App\Notifications\SystemNotice;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\DemoTestCase;

/** Perintah terjadwal & pemeliharaan (routes/console.php). */
class ConsoleCommandsTest extends DemoTestCase
{
    /** Satu milestone dokumen yang deadline-nya besok; milestone lain di luar jangkauan. */
    private function milestoneDueTomorrow(): Milestone
    {
        $period = Period::active();
        $period->milestones()->update(['due_at' => now()->addMonth()]);
        $milestone = $period->milestones()->where('kind', 'dokumen')->firstOrFail();
        $milestone->update(['due_at' => now()->addDay()]);

        return $milestone;
    }

    private function documentFor(Team $team, Milestone $milestone): Document
    {
        $owner = $team->activeUsers()->first();
        Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->delete();

        return Document::create([
            'team_id' => $team->id, 'milestone_id' => $milestone->id, 'owner_id' => $owner->id, 'owner_email' => $owner->email,
            'document_type' => $milestone->document_type, 'state' => 'aktif',
        ]);
    }

    public function test_deadline_notice_reaches_unfinished_students_once(): void
    {
        $milestone = $this->milestoneDueTomorrow();
        $teams = Team::query()->acceptedIn(Period::active())->with('activeUsers')->get();
        Document::query()->where('milestone_id', $milestone->id)->delete();
        $done = $teams->first();
        $this->documentFor($done, $milestone);
        $waiting = $teams->skip(1)->flatMap->activeUsers;
        $this->assertNotEmpty($waiting);

        Notification::fake();
        $this->artisan('capstone:notify-deadlines')->expectsOutput($waiting->count().' notifikasi deadline dikirim.')->assertSuccessful();
        Notification::assertSentTo($waiting, SystemNotice::class);
        Notification::assertNotSentTo($done->activeUsers, SystemNotice::class);

        $this->artisan('capstone:notify-deadlines')->expectsOutput('0 notifikasi deadline dikirim.')->assertSuccessful();
    }

    public function test_prune_removes_only_local_files_already_on_drive(): void
    {
        $milestone = $this->milestoneDueTomorrow();
        $teams = Team::query()->acceptedIn(Period::active())->take(2)->get();
        $disk = Storage::disk(DocumentVersion::DISK);
        $paths = [];
        foreach (['berhasil', 'gagal'] as $i => $status) {
            $document = $this->documentFor($teams[$i], $milestone);
            $paths[$status] = "documents/uji/{$status}/r1/file.pdf";
            $disk->put($paths[$status], 'isi');
            $version = $document->versions()->create([
                'revision_no' => 1, 'original_name' => 'file.pdf', 'stored_name' => 'file.pdf', 'mime' => 'application/pdf', 'size' => 3,
                'local_path' => $paths[$status], 'checksum' => 'x', 'sync_action' => 'create', 'idempotency_key' => (string) Str::uuid(), 'uploaded_by' => $document->owner_id,
            ]);
            $version->forceFill(['sync_status' => $status])->save();
            $document->forceFill(['drive_file_id' => 'drive-'.$i, 'current_version_id' => $version->id])->save();
        }

        $this->artisan('capstone:prune-local-documents --dry-run')->expectsOutputToContain('Akan dihapus: 1 file')->assertSuccessful();
        $disk->assertExists($paths['berhasil']);

        $this->artisan('capstone:prune-local-documents')->expectsOutputToContain('Dihapus: 1 file')->assertSuccessful();
        $disk->assertMissing($paths['berhasil']);
        $disk->assertExists($paths['gagal']);
    }
}
