<?php

namespace Tests\Feature;

use App\Models\Logbook;
use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\Team;
use App\Models\Topic;
use App\Models\TopicApplication;
use App\Models\User;
use App\Notifications\AccountActivation;
use App\Notifications\SystemNotice;
use App\Services\Reminders\PendingWork;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\DemoTestCase;

/** Membatalkan pengajuan, menghapus log, membuka notifikasi, dan mengirim ulang reminder / tautan aktivasi. */
class WithdrawAndResendTest extends DemoTestCase
{
    public function test_student_deletes_only_unapproved_logbooks_of_own_team(): void
    {
        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $approved = $team->logbooks()->where('status', 'disetujui')->firstOrFail();
        $waiting = $team->logbooks()->create(['session_no' => 99, 'session_date' => now(), 'activity' => 'Sesi uji', 'created_by' => $team->leader_id, 'status' => 'menunggu']);

        $this->actingAs($this->user('mahasiswa4@gmail.com'))->delete(route('mahasiswa.logbooks.destroy', $waiting))->assertNotFound();
        $student = $this->actingAs($this->user('mahasiswa@gmail.com'));
        $student->delete(route('mahasiswa.logbooks.destroy', $approved))->assertSessionHasErrors('logbook');
        $student->delete(route('mahasiswa.logbooks.destroy', $waiting))->assertSessionHasNoErrors();
        $this->assertModelExists($approved);
        $this->assertFalse(Logbook::query()->whereKey($waiting->id)->exists());
    }

    public function test_team_withdraws_a_pending_topic_application(): void
    {
        $team = Team::query()->where('name', 'Tim Bentala')->firstOrFail();
        $topic = Topic::query()->where('source', 'dosen')->where('status', 'diterima')->firstOrFail();
        $application = TopicApplication::create(['topic_id' => $topic->id, 'team_id' => $team->id, 'status' => 'menunggu', 'portfolio_url' => 'https://example.com']);

        $this->actingAs($this->user('mahasiswa@gmail.com'))->delete(route('mahasiswa.bank.withdraw', $application))->assertForbidden();
        $leader = $this->actingAs($team->leader);
        $leader->delete(route('mahasiswa.bank.withdraw', $application))->assertSessionHasNoErrors();
        $this->assertSame('dibatalkan', $application->fresh()->status);
        $leader->delete(route('mahasiswa.bank.withdraw', $application))->assertSessionHasErrors('topic');
    }

    public function test_opening_a_notification_marks_it_read_and_goes_to_its_page(): void
    {
        $student = $this->user('mahasiswa@gmail.com');
        SystemNotice::sendTo([$student], 'Judul', 'Isi', route('mahasiswa.documents.index'));
        $notification = $student->notifications()->get()->firstWhere('data.title', 'Judul');

        $this->actingAs($this->user('mahasiswa4@gmail.com'))->get(route('notifications.open', $notification->id))->assertNotFound();
        $this->actingAs($student)->get(route('notifications.open', $notification->id))->assertRedirect(route('mahasiswa.documents.index'));
        $this->assertNotNull($notification->fresh()->read_at);
    }

    private function dispatchTo(User $lecturer, string $status, string $ref): ReminderDispatch
    {
        return ReminderDispatch::create([
            'period_id' => Period::active()->id, 'dedupe_key' => "uji-{$status}-{$ref}", 'job_type' => 'assessment', 'job_ref' => $ref, 'lecturer_id' => $lecturer->id,
            'trigger' => 'manual', 'channel' => 'email', 'recipient' => 'alamat-lama@example.com', 'payload' => [], 'status' => $status, 'attempts' => 3, 'last_error' => 'x',
        ]);
    }

    public function test_admin_retries_only_failed_reminders(): void
    {
        config(['capstone.automation.sender' => 'n8n']);
        $lecturer = $this->user('dosen@gmail.com');
        [$failed, $sent] = [$this->dispatchTo($lecturer, 'gagal', 'uji'), $this->dispatchTo($lecturer, 'terkirim', 'uji')];

        $admin = $this->actingAs($this->user('admin@gmail.com'));
        $admin->post(route('admin.reminders.retry', $sent))->assertSessionHasErrors('dispatch');
        $admin->post(route('admin.reminders.retry', $failed))->assertSessionHasNoErrors();
        $failed->refresh();
        $this->assertSame(['antre', 0, null], [$failed->status, $failed->attempts, $failed->last_error]);
        $this->assertSame($lecturer->email, $failed->recipient, 'Kirim ulang memakai kontak dosen yang terbaru');
    }

    public function test_retry_message_matches_what_really_happened(): void
    {
        config(['capstone.automation.sender' => 'app']);
        Mail::fake();
        $lecturer = $this->user('dosen@gmail.com');
        $job = app(PendingWork::class)->manualAssessmentJob(Period::active(), $lecturer);
        $this->assertNotEmpty($job['items'] ?? []);
        $pending = $this->dispatchTo($lecturer, 'gagal', $job['ref']);
        $finished = $this->dispatchTo($lecturer, 'gagal', 'pekerjaan-yang-sudah-selesai');
        $admin = $this->actingAs($this->user('admin@gmail.com'));

        $admin->post(route('admin.reminders.retry', $finished))->assertSessionHas('status', fn ($message) => str_starts_with($message, 'Tidak dikirim.'));
        $admin->post(route('admin.reminders.retry', $pending))->assertSessionHas('status', 'Pengiriman ulang berhasil.');
        $this->assertSame(['dibatalkan', 'terkirim'], [$finished->fresh()->status, $pending->fresh()->status]);
    }

    public function test_admin_resends_activation_link_and_the_link_opens(): void
    {
        Notification::fake();
        $team = Team::query()->where('name', 'Tim Lintang')->firstOrFail();
        $member = $team->leader;
        $member->forceFill(['password' => null])->save();
        $this->assertTrue($member->fresh()->awaitingActivation());

        $this->actingAs($this->user('admin@gmail.com'))->post(route('admin.teams.activation', $team))->assertSessionHasNoErrors();
        Notification::assertSentTo($member, AccountActivation::class);

        auth()->logout();
        $this->get(URL::temporarySignedRoute('password.setup', now()->addDay(), ['user' => $member->id]))->assertOk()->assertSee($member->email);
        $this->get(route('password.setup', $member))->assertForbidden();
    }
}
