<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Logbook;
use App\Models\Milestone;
use App\Models\Period;
use App\Models\Team;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\DemoTestCase;

/** Tambah / ubah / hapus lewat menu Mahasiswa, Master Data, dan Pengaturan Periode. */
class MasterDataCrudTest extends DemoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->user('admin@gmail.com'));
    }

    private function team(string $name): Team
    {
        return Team::query()->where('name', $name)->firstOrFail();
    }

    private function newStudent(string $key): User
    {
        $this->post(route('admin.students.store'), [
            'nim' => "10322300{$key}", 'name' => "Mahasiswa {$key}", 'email' => "Baru{$key}@Student.test", 'phone' => '081234567890',
            'sks_passed' => 120, 'origin_region' => 'Kota Bandung', 'password' => 'rahasia1',
        ])->assertSessionHasNoErrors();

        return $this->user("baru{$key}@student.test");
    }

    public function test_admin_adds_and_deactivates_a_student(): void
    {
        $student = $this->newStudent('0901');
        $this->assertTrue($student->isStudent() && $student->activeInPeriod());
        $this->get(route('admin.students.index', ['q' => '103223000901']))->assertOk()->assertSee('Mahasiswa 0901');

        // Email yang sama di periode yang sama ditolak
        $this->post(route('admin.students.store'), ['email' => $student->email])->assertSessionHasErrors('email');

        $this->post(route('admin.students.toggle', $student))->assertSessionHasNoErrors();
        $this->assertFalse($student->fresh()->activeInPeriod());
        $this->post(route('admin.students.toggle', $student))->assertSessionHasNoErrors();
        $this->assertTrue($student->fresh()->activeInPeriod());
    }

    public function test_admin_creates_and_updates_a_team_with_lecturers(): void
    {
        $members = [$this->newStudent('0911')->id, $this->newStudent('0912')->id];
        $lecturers = User::query()->lecturers()->inPeriod(Period::active())->orderBy('id')->take(2)->pluck('id');

        $this->post(route('admin.master-data.teams.store'), [
            'name' => 'Tim Uji Coba', 'members' => $members, 'supervisor_id' => $lecturers[0], 'examiner_id' => $lecturers[1],
        ])->assertSessionHasNoErrors();
        $team = $this->team('Tim Uji Coba');
        $this->assertSame($members[0], $team->leader_id);
        $this->assertEqualsCanonicalizing($members, $team->members()->pluck('user_id')->all());
        $this->assertSame([$lecturers[0], $lecturers[1]], [$team->supervisor->lecturer_id, $team->examiner->lecturer_id]);

        // Pembimbing = penguji ditolak
        $this->put(route('admin.master-data.teams.update', $team), [
            'name' => 'Tim Uji Coba', 'members' => $members, 'supervisor_id' => $lecturers[0], 'examiner_id' => $lecturers[0],
        ])->assertSessionHasErrors('examiner_id');

        // Ganti nama & ketua, penguji dilepas
        $this->put(route('admin.master-data.teams.update', $team), [
            'name' => 'Tim Ganti Nama', 'members' => array_reverse($members), 'supervisor_id' => $lecturers[0], 'examiner_id' => '',
        ])->assertSessionHasNoErrors();
        $team = $team->fresh();
        $this->assertSame(['Tim Ganti Nama', $members[1]], [$team->name, $team->leader_id]);
        $this->assertNull($team->examiner);
        $this->assertSame(1, $team->members()->where('is_leader', true)->count());
    }

    public function test_admin_manages_independent_topics(): void
    {
        $team = $this->team('Tim Bentala');
        $this->post(route('admin.master-data.topics.store'), ['team_id' => $team->id, 'title' => 'Topik baru', 'description' => 'Deskripsi.', 'object' => 'UMKM'])
            ->assertSessionHasNoErrors();
        $topic = Topic::query()->where('team_id', $team->id)->where('source', 'mandiri')->sole();
        $this->assertSame(['Topik baru', 'menunggu'], [$topic->title, $topic->status]);

        $this->put(route('admin.master-data.topics.update', $topic), ['title' => 'Topik diperbaiki', 'description' => 'Deskripsi.'])->assertSessionHasNoErrors();
        $this->assertSame('Topik diperbaiki', $topic->fresh()->title);

        $this->delete(route('admin.master-data.topics.destroy', $topic), ['confirm_text' => 'Hapus'])->assertSessionHasErrors('confirm_text');
        $this->assertModelExists($topic);
        $this->delete(route('admin.master-data.topics.destroy', $topic), ['confirm_text' => 'Hapus Topik diperbaiki'])->assertSessionHasNoErrors();
        $this->assertNull(Topic::query()->find($topic->id));
        $this->assertNull($team->fresh()->final_topic_id);
    }

    public function test_admin_manages_team_documents(): void
    {
        Queue::fake(); // sinkronisasi Drive berjalan di antrean, di luar cakupan tes ini
        $team = $this->team('Tim Lintang');
        $milestone = $team->period->documentMilestone('proposal');
        $upload = fn (string $name) => $this->post(route('admin.master-data.documents.store'), [
            'team_id' => $team->id, 'milestone_id' => $milestone->id, 'file' => UploadedFile::fake()->create($name, 100),
        ]);
        $upload('proposal.pdf')->assertRedirect()->assertSessionHasNoErrors();
        $upload('proposal.exe')->assertSessionHasErrors('file');
        $document = Document::query()->where('team_id', $team->id)->where('milestone_id', $milestone->id)->sole();

        $this->put(route('admin.master-data.documents.update', $document), ['review_status' => 'revisi', 'feedback' => 'Lengkapi bab 1.'])->assertSessionHasNoErrors();
        $this->assertSame(['revisi', 'Lengkapi bab 1.'], [$document->fresh()->review_status, $document->fresh()->feedback]);

        $this->delete(route('admin.master-data.documents.destroy', $document), ['confirm_text' => 'Hapus '.$document->displayName()])->assertSessionHasNoErrors();
        $this->assertFalse(Document::query()->where('state', 'aktif')->whereKey($document->id)->exists());
    }

    public function test_milestone_with_documents_cannot_be_deleted(): void
    {
        $used = Milestone::query()->findOrFail(Document::query()->whereNotNull('milestone_id')->value('milestone_id'));
        $this->delete(route('admin.milestones.destroy', $used))->assertSessionHasErrors('milestone');
        $this->assertModelExists($used);

        $unused = $used->period->milestones()->whereNotIn('id', Document::query()->whereNotNull('milestone_id')->pluck('milestone_id'))->firstOrFail();
        $this->delete(route('admin.milestones.destroy', $unused))->assertSessionHasNoErrors();
        $this->assertModelMissing($unused);
    }

    public function test_correcting_a_record_keeps_its_original_reviewer(): void
    {
        $lecturer = $this->user('dosen@gmail.com');
        $logbook = Logbook::query()->where('status', 'disetujui')->firstOrFail();
        $logbook->update(['reviewed_by' => $lecturer->id, 'reviewed_at' => '2026-10-01 08:00:00']);
        $edit = fn (array $changes) => $this->put(route('admin.master-data.logbooks.update', $logbook), $changes
            + ['session_date' => '2026-09-30', 'activity' => 'Catatan dibetulkan', 'status' => 'disetujui'])->assertSessionHasNoErrors();

        $edit([]);
        $this->assertSame(['Catatan dibetulkan', $lecturer->id, '2026-10-01'],
            [$logbook->refresh()->activity, $logbook->reviewed_by, $logbook->reviewed_at->toDateString()]);
        $edit(['status' => 'revisi']);
        $this->assertSame(auth()->id(), $logbook->refresh()->reviewed_by);
        $edit(['status' => 'menunggu']);
        $this->assertNull($logbook->refresh()->reviewed_by);

        $document = Document::query()->firstOrFail();
        $document->update(['feedback' => 'Perbaiki bab 2.', 'feedback_by' => $lecturer->id, 'feedback_at' => '2026-10-01 08:00:00']);
        $review = fn (string $feedback) => $this->put(route('admin.master-data.documents.update', $document),
            ['review_status' => 'revisi', 'feedback' => $feedback])->assertSessionHasNoErrors();
        $review('Perbaiki bab 2.');
        $this->assertSame($lecturer->id, $document->refresh()->feedback_by);
        $review('Perbaiki bab 3.');
        $this->assertSame(auth()->id(), $document->refresh()->feedback_by);
    }
}
