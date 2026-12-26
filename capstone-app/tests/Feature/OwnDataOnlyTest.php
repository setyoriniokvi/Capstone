<?php

namespace Tests\Feature;

use App\Models\DocumentVersion;
use App\Models\Logbook;
use App\Models\Milestone;
use App\Models\Period;
use App\Models\Team;
use App\Models\Topic;
use App\Models\TopicApplication;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\DemoTestCase;

/** Dosen dan mahasiswa tidak dapat membuka atau mengubah data tim lain lewat id di alamat. */
class OwnDataOnlyTest extends DemoTestCase
{
    private function assertDenied(string $method, string $url, array $data = []): void
    {
        $status = $this->call($method, $url, $data)->status();
        $this->assertContains($status, [403, 404], "{$method} {$url} menjawab {$status}.");
    }

    public function test_lecturer_cannot_touch_teams_or_topics_of_other_lecturers(): void
    {
        $team = Team::query()->acceptedIn(Period::active())->has('supervisor')->has('examiner')->has('logbooks')->firstOrFail();
        $topic = Topic::query()->where('source', 'dosen')->where('period_id', $team->period_id)->firstOrFail();
        $involved = [$team->supervisor->lecturer_id, $team->examiner->lecturer_id, $topic->lecturer_id, ...$topic->proposers->modelKeys()];
        $this->actingAs(User::query()->lecturers()->inPeriod(Period::active(), active: true)->whereKeyNot($involved)->firstOrFail());

        $logbook = $team->logbooks()->firstOrFail();
        $this->assertDenied('POST', route('dosen.logbooks.review', $logbook), ['decision' => 'approve']);
        $this->assertDenied('PUT', route('dosen.adjustments.update', [$team, $team->leader_id]), ['score' => 100]);
        $this->assertDenied('GET', route('dosen.assessments.edit', [$team, 'proposal']));
        $this->assertDenied('PUT', route('dosen.assessments.update', [$team, 'proposal']));
        $this->assertDenied('PUT', route('dosen.assessments.scores', [$team, 'proposal']));
        $this->assertDenied('DELETE', route('dosen.assessments.scores.destroy', [$team, 'proposal']));
        $this->assertDenied('GET', route('dosen.topics.edit', $topic));
        $this->assertDenied('PUT', route('dosen.topics.update', $topic));
        $this->assertDenied('DELETE', route('dosen.topics.destroy', $topic));
        $this->assertDenied('GET', route('dosen.applications.show', $topic));
        if ($application = TopicApplication::query()->where('topic_id', $topic->id)->first()) {
            $this->assertDenied('POST', route('dosen.applications.decide', $application), ['decision' => 'approve']);
        }
        if ($version = DocumentVersion::query()->whereHas('document', fn ($q) => $q->where('team_id', $team->id))->first()) {
            $this->assertDenied('GET', route('documents.download', $version));
        }
        $this->assertDenied('GET', route('attachments.download', [$team, $team->members()->value('id'), 'khs']));

        // Persetujuan sekaligus mengabaikan log tim lain
        $logbook->update(['status' => 'menunggu']);
        $this->post(route('dosen.logbooks.approve-many'), ['logbooks' => [$logbook->id]]);
        $this->assertSame('menunggu', $logbook->fresh()->status);
    }

    public function test_student_cannot_touch_data_of_another_team(): void
    {
        [$mine, $theirs] = Team::query()->acceptedIn(Period::active())->has('logbooks')->take(2)->get();
        $this->actingAs($mine->leader);

        $logbook = $theirs->logbooks()->firstOrFail();
        $this->assertDenied('PUT', route('mahasiswa.logbooks.update', $logbook), ['session_date' => '2026-10-01', 'activity' => 'x']);
        $this->assertDenied('DELETE', route('mahasiswa.logbooks.destroy', $logbook));
        $this->assertDenied('GET', route('attachments.download', [$theirs, $theirs->members()->value('id'), 'khs']));
        if ($version = DocumentVersion::query()->whereHas('document', fn ($q) => $q->where('team_id', $theirs->id))->first()) {
            $this->assertDenied('GET', route('documents.download', $version));
        }
        if ($application = TopicApplication::query()->where('team_id', '!=', $mine->id)->first()) {
            $this->assertDenied('DELETE', route('mahasiswa.bank.withdraw', $application));
        }
        $this->assertModelExists(Logbook::query()->findOrFail($logbook->id));

        // Milestone periode lain tidak menerima dokumen
        $other = Period::active()->replicate();
        $other->fill(['name' => 'Periode lain', 'is_active' => false])->save();
        $milestone = Milestone::query()->where('period_id', $mine->period_id)->where('kind', 'dokumen')->firstOrFail()->replicate();
        $milestone->forceFill(['period_id' => $other->id])->save();
        $this->assertDenied('POST', route('mahasiswa.documents.store', $milestone), ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]);
    }
}
