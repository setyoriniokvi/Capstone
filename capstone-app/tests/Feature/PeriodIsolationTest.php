<?php

namespace Tests\Feature;

use App\Models\Clo;
use App\Models\Document;
use App\Models\ForbiddenKeyword;
use App\Models\LoadQuota;
use App\Models\Logbook;
use App\Models\PeerAspect;
use App\Models\PeerReview;
use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\ReminderRule;
use App\Models\SupportFile;
use App\Models\Team;
use App\Models\TeamLecturer;
use App\Models\Topic;
use App\Models\User;
use App\Support\PeriodContext;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\DemoTestCase;

/** Admin prodi hanya dapat membuka dan mengubah data periodenya sendiri, lewat id di alamat maupun id yang dikirim formulir. */
class PeriodIsolationTest extends DemoTestCase
{
    private Period $demo;

    private Period $other;

    private User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->demo = Period::active();
        $this->otherAdmin = User::query()->forceCreate(['name' => 'Admin prodi lain', 'role' => 'admin_prodi', 'is_active' => true, 'email' => 'prodi.lain@example.test', 'password' => 'rahasia1']);
        // Data master (CLO, rubrik, kata kunci, reminder) disalin otomatis saat periode dibuat
        $this->other = $this->demo->replicate();
        $this->other->forceFill(['name' => 'Periode prodi lain', 'is_active' => false, 'admin_user_id' => $this->otherAdmin->id])->save();
    }

    private function asOtherAdmin(): self
    {
        PeriodContext::refresh();

        return $this->actingAs($this->otherAdmin)->withSession([Period::WORKSPACE_KEY => $this->other->id]);
    }

    public function test_every_admin_address_rejects_records_of_another_period(): void
    {
        $inDemo = fn ($q) => $q->where('period_id', $this->demo->id);
        $team = Team::query()->where('period_id', $this->demo->id)->has('supervisor')->firstOrFail();
        $student = $team->leader;
        $quota = LoadQuota::query()->create(['period_id' => $this->demo->id, 'scope' => 'dosen', 'lecturer_id' => $team->supervisor->lecturer_id, 'max_total' => 5]);
        $file = SupportFile::query()->create(['title' => 'Panduan', 'category' => 'Panduan', 'visible_to' => ['dosen'], 'path' => 'x.pdf',
            'original_name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 1, 'uploaded_by' => $this->user('admin@gmail.com')->id]);
        $dispatch = ReminderDispatch::query()->where('period_id', $this->demo->id)->first();
        $records = [
            'team' => $team->id,
            'student' => $student->id,
            'topic' => Topic::query()->where('period_id', $this->demo->id)->value('id'),
            'logbook' => Logbook::query()->whereHas('team', $inDemo)->value('id'),
            'document' => Document::query()->whereHas('team', $inDemo)->value('id'),
            'quota' => $quota->id,
            'assignment' => TeamLecturer::query()->whereHas('team', $inDemo)->value('id'),
            'file' => $file->id,
            'keyword' => ForbiddenKeyword::query()->value('id'),
            'rule' => ReminderRule::query()->value('id'),
            'dispatch' => $dispatch?->id,
        ];

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $names = $route->parameterNames();
            if (! str_starts_with((string) $route->getName(), 'admin.') || ! array_intersect($names, array_keys(array_filter($records)))) {
                continue;
            }
            $parameters = collect($names)->mapWithKeys(fn ($n) => [$n => $records[$n] ?? 'proposal'])->all();
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            $status = $this->asOtherAdmin()->call($method, route($route->getName(), $parameters))->status();
            $this->assertSame(404, $status, "{$method} {$route->uri()} terbuka untuk admin prodi periode lain.");
            $checked++;
        }
        $this->assertGreaterThan(25, $checked);
    }

    public function test_bulk_decisions_ignore_teams_and_topics_of_another_period(): void
    {
        $team = Team::query()->where('period_id', $this->demo->id)->firstOrFail();
        $team->update(['status' => 'menunggu']);
        $topic = Topic::query()->where('period_id', $this->demo->id)->firstOrFail();
        $topic->update(['status' => 'menunggu']);

        foreach (['approve-many', 'reject-many'] as $action) {
            $this->asOtherAdmin()->post(route("admin.teams.{$action}"), ['teams' => [$team->id]])->assertSessionHasErrors('team');
            $this->asOtherAdmin()->post(route("admin.topics.{$action}"), ['topics' => [$topic->id], 'notes' => 'Tidak sesuai.'])->assertSessionHasErrors('topic');
        }
        $this->assertSame(['menunggu', 'menunggu'], [$team->fresh()->status, $topic->fresh()->status]);

        $this->asOtherAdmin()->get(route('admin.teams.index', ['tim' => $team->id]))->assertOk()->assertDontSee($team->name);
    }

    public function test_deleting_a_peer_aspect_keeps_the_reviews_of_other_periods(): void
    {
        $team = Team::query()->where('period_id', $this->demo->id)->has('members', '>=', 2)->firstOrFail();
        [$reviewer, $reviewee] = $team->members()->take(2)->pluck('user_id')->all();
        $key = PeerAspect::inPeriod($this->demo)->orderBy('id')->value('key');
        PeerReview::query()->updateOrCreate(['team_id' => $team->id, 'reviewer_id' => $reviewer, 'reviewee_id' => $reviewee, 'aspect' => $key], ['score' => 90]);
        $before = PeerReview::query()->count();

        $copy = PeerAspect::inPeriod($this->other)->where('key', $key)->value('id');
        $this->asOtherAdmin()->delete(route('admin.peer-rubric.destroy-many'), ['ids' => [$copy]])->assertSessionHasNoErrors();

        $this->assertFalse(PeerAspect::inPeriod($this->other)->whereKey($copy)->exists());
        $this->assertSame($before, PeerReview::query()->count());
    }

    public function test_keyword_changes_only_flag_topics_of_the_same_period(): void
    {
        $topic = Topic::query()->where('period_id', $this->demo->id)->where('source', 'mandiri')->firstOrFail();
        $topic->update(['status' => 'menunggu', 'title' => 'Sistem kasir warung', 'keyword_hits' => []]);

        $this->asOtherAdmin()->post(route('admin.keywords.store'), ['source' => 'mandiri', 'keyword' => 'kasir'])->assertSessionHasNoErrors();
        $this->assertTrue(ForbiddenKeyword::inPeriod($this->other)->where('keyword', 'kasir')->exists());
        $this->assertSame([], $topic->fresh()->keyword_hits);
    }

    public function test_bulk_master_data_changes_ignore_rows_of_another_period(): void
    {
        $clo = Clo::inPeriod($this->demo)->firstOrFail();
        $this->asOtherAdmin()->delete(route('admin.clos.destroy-many'), ['ids' => [$clo->id]]);
        $this->assertTrue(Clo::inPeriod($this->demo)->whereKey($clo->id)->exists());
    }
}
