<?php

namespace Tests\Feature;

use App\Models\ForbiddenKeyword;
use App\Models\Period;
use App\Models\Team;
use App\Models\Topic;
use App\Models\TopicApplication;
use App\Models\TopicInstruction;
use App\Services\TopicService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\DemoTestCase;

/** Topik mandiri, topik dosen, lamaran, dan approval topik. */
class TopicTest extends DemoTestCase
{
    public function test_lecturer_topic_competency_must_match_period_specializations(): void
    {
        $lecturer = $this->user('dosen@gmail.com');
        $form = [
            'title' => 'Optimasi rute distribusi bahan baku', 'field' => 'Supply Chain', 'quota' => 1,
            'description' => str_repeat('Permasalahan distribusi lintas gudang yang belum terintegrasi. ', 2),
            'object' => 'PT Contoh Distribusi', 'prodi_codes' => ['TI', 'SI'],
            'competencies' => "Pemodelan jaringan distribusi.\nAnalisis data rute.",
        ];
        $coProposer = $this->user('dosen2@gmail.com');

        // Peminatan di luar daftar aturan registrasi periode ditolak; prodi wajib minimal satu
        $this->actingAs($lecturer)->post(route('dosen.topics.store'), $form + ['specializations' => ['Peminatan Fiktif']])->assertSessionHasErrors('specializations.0');
        $this->actingAs($lecturer)->post(route('dosen.topics.store'), ['prodi_codes' => []] + $form + ['specializations' => ['Enterprise Infrastructure Management']])->assertSessionHasErrors('prodi_codes');
        $this->actingAs($lecturer)->post(route('dosen.topics.store'), $form)->assertSessionHasErrors('specializations');

        $form['specializations'] = ['Enterprise Infrastructure Management', 'Enterprise Resource Planning'];
        $this->actingAs($lecturer)->post(route('dosen.topics.store'), $form + ['proposer_ids' => [$coProposer->id]])->assertSessionHasNoErrors();
        $topic = Topic::query()->where('title', $form['title'])->firstOrFail();
        $this->assertSame(['Enterprise Infrastructure Management', 'Enterprise Resource Planning'], $topic->specializations);
        $this->assertSame($form['competencies'], $topic->competencies);
        $this->assertSame(['TI', 'SI'], $topic->prodi_codes);
        $this->assertSame('PT Contoh Distribusi', $topic->object);

        // Pembuat = pengusul utama; dosen yang diundang menjadi pengusul bersama dan mendapat notifikasi
        $this->assertSame([$lecturer->id, $coProposer->id], $topic->proposers->pluck('id')->all());
        $this->assertSame($lecturer->id, $topic->lecturer_id);
        $notice = $coProposer->notifications()->latest()->first();
        $this->assertSame("Anda diinvite oleh {$lecturer->name} untuk menjadi pengusul pada topik dosen “{$topic->title}”.", $notice->data['body']);

        // Pengusul bersama berakses penuh: melihat dan mengubah topik; pengusul utama tetap tercatat
        $this->actingAs($coProposer)->get(route('dosen.topics.index'))->assertOk()->assertSee($topic->title)->assertSee('Anda pengusul bersama');
        $this->actingAs($coProposer)->put(route('dosen.topics.update', $topic), ['quota' => 2] + $form)->assertSessionHasNoErrors();
        $this->assertSame(2, $topic->fresh()->quota);
        $this->assertSame([$lecturer->id, $coProposer->id], $topic->fresh()->proposers->pluck('id')->all());

        // Dosen yang tidak diundang tidak berakses
        $this->actingAs($this->user('dosen3@gmail.com'))->put(route('dosen.topics.update', $topic), $form)->assertForbidden();

        // Pengusul utama menghapus undangan; pengusul utama tetap tercatat
        $this->actingAs($lecturer)->put(route('dosen.topics.update', $topic), $form)->assertSessionHasNoErrors();
        $this->assertSame([$lecturer->id], $topic->fresh()->proposers->pluck('id')->all());

        // Pengusul bersama juga dapat menghapus topik
        $topic->proposers()->attach($coProposer->id, ['invited_by' => $lecturer->id]);
        $this->actingAs($coProposer)->delete(route('dosen.topics.destroy', $topic))->assertSessionHasNoErrors();
        $this->assertModelMissing($topic);
    }

    public function test_applicants_of_shared_topic_reach_every_proposer(): void
    {
        // Topik "Integrasi data persediaan…" diusulkan dsn1 (utama) bersama dsn4
        $primary = $this->user('dosen@gmail.com');
        $coProposer = $this->user('dosen4@gmail.com');
        $topic = Topic::query()->published()->where('title', 'like', 'Integrasi data persediaan%')->firstOrFail();
        $this->assertSame([$primary->id, $coProposer->id], $topic->proposers->pluck('id')->all());

        $student = $this->user('mahasiswa4@gmail.com');
        $team = Team::query()->where('name', 'Tim Lintang')->first();
        $this->actingAs($student)->post(route('mahasiswa.bank.apply', $topic), ['portfolio_url' => 'https://drive.google.com/portofolio'])->assertSessionHasNoErrors();

        // Notifikasi & daftar approval sampai ke seluruh pengusul
        foreach ([$primary, $coProposer] as $lecturer) {
            $this->assertSame('Lamaran topik baru', $lecturer->notifications()->latest()->first()->data['title']);
            // Halaman utama: pilih topik ("Lihat Pengajuan") → halaman pengajuan topik itu
            $this->actingAs($lecturer)->get(route('dosen.applications.index'))->assertOk()->assertSee($topic->title)
                ->assertSeeText('Lihat Pengajuan')->assertSee(route('dosen.applications.show', $topic));
            $this->actingAs($lecturer)->get(route('dosen.applications.show', $topic))->assertOk()->assertSee($team->name)->assertDontSee('Riwayat');
        }

        // Detail tim (waktu pengajuan, SKS, nilai mata kuliah, KHS) dan filter peminatan anggota tim
        $application = TopicApplication::query()->where('team_id', $team->id)->where('topic_id', $topic->id)->firstOrFail();
        $spec = $student->specialization;
        $this->assertNotNull($spec);
        $this->actingAs($this->user('dosen5@gmail.com'))->get(route('dosen.applications.show', $topic))->assertForbidden();
        $this->actingAs($coProposer)->get(route('dosen.applications.show', $topic))
            ->assertSee('Detail tim')->assertSee('Waktu pengajuan')->assertSee($application->created_at->translatedFormat('j M Y, H:i'))
            ->assertSee('Jumlah SKS lulus')->assertSee('Lihat KHS');
        // Filter peminatan langsung di browser: semua pengajuan dikirim, baris membawa data-filter-peminatan
        $this->actingAs($coProposer)->get(route('dosen.applications.show', [$topic, 'peminatan' => $spec]))->assertSee($team->name)
            ->assertSee('data-filter="peminatan"', false)->assertSee($spec)->assertSee('Tidak ada pengajuan dari tim dengan peminatan ini.');
        $khsMember = $team->members()->whereNotNull('khs_path')->first();
        if ($khsMember) {
            Storage::disk('local')->put($khsMember->khs_path, 'pdf');
            $this->actingAs($coProposer)->get(route('attachments.download', [$team, $khsMember, 'khs']))->assertOk();
            $this->actingAs($this->user('dosen5@gmail.com'))->get(route('attachments.download', [$team, $khsMember, 'khs']))->assertForbidden();
        }

        // Pengusul bersama memutuskan → dia yang menjadi pembimbing
        $this->actingAs($this->user('dosen3@gmail.com'))->post(route('dosen.applications.decide', $application), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($coProposer)->post(route('dosen.applications.decide', $application), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame($coProposer->id, $team->fresh()->supervisor->lecturer_id);
    }

    public function test_admin_manages_optional_topic_instructions_shown_on_topic_pages(): void
    {
        $admin = $this->user('admin@gmail.com');
        $session = [Period::WORKSPACE_KEY => Period::active()->id];

        // Kartu instruksi di atas kata kunci terlarang; tanpa instruksi tombol Hapus nonaktif & halaman topik tanpa instruksi
        $this->actingAs($admin)->withSession($session)->get(route('admin.topics.index'))->assertOk()
            ->assertSeeInOrder(['Instruksi topik mandiri', 'Kata kunci terlarang topik mandiri']);
        $this->actingAs($this->user('mahasiswa@gmail.com'))->get(route('mahasiswa.topic.index'))->assertOk()->assertDontSee('aria-label="Instruksi"', false);

        $this->actingAs($admin)->withSession($session)->put(route('admin.topic-instructions.update', 'mandiri'), ['body' => 'Topik mandiri wajib memiliki mitra.'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->withSession($session)->put(route('admin.topic-instructions.update', 'dosen'), ['body' => 'Cantumkan kompetensi yang dibutuhkan.'])->assertSessionHasNoErrors();

        // Instruksi mandiri di tab Topik Tim mahasiswa; instruksi dosen di halaman Topik Dosen milik dosen
        $this->actingAs($this->user('mahasiswa@gmail.com'))->get(route('mahasiswa.topic.index'))->assertOk()
            ->assertSee('Topik mandiri wajib memiliki mitra.')->assertDontSee('Cantumkan kompetensi yang dibutuhkan.');
        $this->actingAs($this->user('dosen@gmail.com'))->get(route('dosen.topics.index'))->assertOk()
            ->assertSee('Cantumkan kompetensi yang dibutuhkan.')->assertDontSee('Topik mandiri wajib memiliki mitra.');

        // Isian kosong / Hapus = tanpa instruksi
        $this->actingAs($admin)->withSession($session)->put(route('admin.topic-instructions.update', 'mandiri'), ['body' => '  '])->assertSessionHasNoErrors();
        $this->actingAs($admin)->withSession($session)->delete(route('admin.topic-instructions.destroy', 'dosen'))->assertSessionHasNoErrors();
        $this->assertSame(0, TopicInstruction::query()->count());
    }

    public function test_admin_topic_approval_tabs_bulk_approve_and_bank_crud(): void
    {
        $admin = $this->user('admin@gmail.com');
        $period = Period::active();
        $session = [Period::WORKSPACE_KEY => $period->id];
        $independent = Topic::query()->where('source', 'mandiri')->where('status', 'menunggu')->firstOrFail();
        $lecturerTopic = Topic::query()->where('source', 'dosen')->where('status', 'menunggu')->firstOrFail();

        // Tab mandiri: hanya menunggu approval (tanpa riwayat), dibagi per halaman; tab dosen: menunggu approval
        $this->actingAs($admin)->withSession($session)->get(route('admin.topics.index'))->assertOk()
            ->assertSee('Kata kunci terlarang topik mandiri')->assertSee('Approval Topik Mandiri')->assertSee($independent->title)->assertDontSee('Riwayat')->assertDontSee('id="bank-judul"', false)
            ->assertSee('id="per-halaman-mandiri"', false)->assertSee('data-page-size="10"', false)->assertDontSee('dari 1 data');
        $this->actingAs($admin)->withSession($session)->get(route('admin.topics.index', ['tab' => 'dosen']))->assertOk()
            ->assertSee($lecturerTopic->title)->assertDontSee('id="bank-judul"', false)->assertSee('Setujui pilihan')->assertSee('Kata kunci terlarang topik dosen');
        // Bank Topik Dosen: menu sidebar tersendiri di bawah Approval Topik
        $this->actingAs($admin)->withSession($session)->get(route('admin.lecturer-topics.index'))->assertOk()
            ->assertSee('id="bank-judul"', false)->assertSee('Tambah Topik')->assertSee('topik terbit')
            ->assertSeeInOrder(['Approval Topik', 'Bank Topik Dosen', 'Kuota Dosen']);
        // Filter Semua / Flag / Non Flag di samping jumlah menunggu (baris ber-data-requirement)
        $this->actingAs($admin)->withSession($session)->get(route('admin.topics.index', ['tab' => 'dosen']))
            ->assertSee('id="filter-flag-dosen"', false)->assertSee('id="per-halaman-dosen"', false)->assertSee('<option value="flag">Flag</option>', false)->assertSee('<option value="nonflag">Non Flag</option>', false)
            ->assertSee('data-requirement="'.(empty($lecturerTopic->keyword_hits) ? 'nonflag' : 'flag').'"', false);

        // Kata kunci terlarang dipisah per jenis topik: kata kunci topik dosen tidak menandai topik mandiri
        $this->actingAs($admin)->withSession($session)->post(route('admin.keywords.store'), ['source' => 'dosen', 'keyword' => 'Blockchain'])->assertSessionHasNoErrors();
        $service = app(TopicService::class);
        $this->assertSame(['blockchain'], $service->keywordHits('Sistem blockchain logistik', 'dosen'));
        $this->assertSame([], $service->keywordHits('Sistem blockchain logistik', 'mandiri'));

        // Kata kunci baru langsung menandai topik dosen yang sudah menunggu approval; dihapus → tanda hilang
        $word = Str::lower(Str::before($lecturerTopic->title, ' '));
        $this->actingAs($admin)->withSession($session)->post(route('admin.keywords.store'), ['source' => 'dosen', 'keyword' => $word])->assertSessionHasNoErrors();
        $this->assertSame([$word], $lecturerTopic->fresh()->keyword_hits);
        $this->assertSame([], $independent->fresh()->keyword_hits ?? []);
        $this->actingAs($admin)->withSession($session)->get(route('admin.topics.index', ['tab' => 'dosen']))->assertSee('Kata kunci terlarang:')
            ->assertSee('Tolak pilihan')->assertSee('Tolak semua flag');
        $this->actingAs($admin)->delete(route('admin.keywords.destroy', ForbiddenKeyword::query()->where('source', 'dosen')->where('keyword', $word)->first()));
        $this->assertSame([], $lecturerTopic->fresh()->keyword_hits);

        // Setujui pilihan → topik dosen masuk bank topik
        $this->actingAs($admin)->withSession($session)->post(route('admin.topics.approve-many'), ['topics' => [$lecturerTopic->id, $independent->id]])
            ->assertSessionHasNoErrors()->assertSessionHas('status', '2 topik disetujui.');
        $this->assertSame('diterima', $lecturerTopic->fresh()->status);
        $this->assertSame('diterima', $independent->fresh()->status);

        // Tolak pilihan: alasan wajib; Tolak semua flag: hanya topik menunggu yang ber-flag, alasan menyebut kata kuncinya
        $flaggedTopic = Topic::create(['period_id' => $period->id, 'source' => 'dosen', 'lecturer_id' => $this->user('dosen2@gmail.com')->id,
            'title' => 'Topik ber-flag', 'description' => 'Deskripsi', 'quota' => 1, 'status' => 'menunggu', 'keyword_hits' => ['terlarang']]);
        $plainTopic = Topic::create(['period_id' => $period->id, 'source' => 'dosen', 'lecturer_id' => $this->user('dosen2@gmail.com')->id,
            'title' => 'Topik biasa', 'description' => 'Deskripsi', 'quota' => 1, 'status' => 'menunggu']);
        $this->actingAs($admin)->withSession($session)->post(route('admin.topics.reject-flagged'), ['source' => 'dosen'])->assertSessionHasNoErrors();
        $this->assertSame('ditolak', $flaggedTopic->fresh()->status);
        $this->assertSame('Topik mengandung kata kunci terlarang: terlarang.', $flaggedTopic->fresh()->review_notes);
        $this->assertSame('menunggu', $plainTopic->fresh()->status);
        $this->actingAs($admin)->withSession($session)->post(route('admin.topics.reject-many'), ['topics' => [$plainTopic->id]])->assertSessionHasErrors('notes');
        $this->actingAs($admin)->withSession($session)->post(route('admin.topics.reject-many'), ['topics' => [$plainTopic->id], 'notes' => 'Belum sesuai.'])->assertSessionHasNoErrors();
        $this->assertSame('ditolak', $plainTopic->fresh()->status);
        $this->assertSame('Belum sesuai.', $plainTopic->fresh()->review_notes);

        // Admin menambah topik ke bank (langsung terbit) atas nama dosen; pengusul diberi notifikasi
        $primary = $this->user('dosen5@gmail.com');
        $co = $this->user('dosen4@gmail.com');
        $form = [
            'title' => 'Topik tambahan admin', 'description' => 'Permasalahan integrasi data.', 'competencies' => 'Analisis data.',
            'prodi_codes' => ['SI'], 'specializations' => ['Enterprise Intelligence System Development'], 'object' => 'PT Admin', 'quota' => 2,
            'lecturer_id' => $primary->id, 'proposer_ids' => [$co->id],
        ];
        $this->actingAs($admin)->withSession($session)->post(route('admin.lecturer-topics.store'), ['lecturer_id' => ''] + $form)->assertSessionHasErrors('lecturer_id');
        $this->actingAs($admin)->withSession($session)->post(route('admin.lecturer-topics.store'), $form)->assertSessionHasNoErrors();
        $topic = Topic::query()->where('title', 'Topik tambahan admin')->firstOrFail();
        $this->assertSame('diterima', $topic->status);
        $this->assertSame([$primary->id, $co->id], $topic->proposers->pluck('id')->all());
        $this->assertSame('Topik ditambahkan admin', $primary->notifications()->get()->firstWhere('data.title', 'Topik ditambahkan admin')?->data['title']);

        // Ubah: tetap terbit; hapus bila belum ada pelamar
        $this->actingAs($admin)->withSession($session)->put(route('admin.lecturer-topics.update', $topic), ['quota' => 3] + $form)->assertSessionHasNoErrors();
        $this->assertSame(3, $topic->fresh()->quota);
        $this->assertSame('diterima', $topic->fresh()->status);
        $this->actingAs($admin)->withSession($session)->delete(route('admin.lecturer-topics.destroy', $topic))->assertSessionHasNoErrors();
        $this->assertModelMissing($topic);

        // Topik yang sudah diterima tim tetap dapat dihapus admin: tim kehilangan topik dosen & pembimbing otomatisnya, lalu diberi notifikasi
        $team = Team::query()->where('name', 'Tim Arunika')->firstOrFail();
        $taken = Topic::query()->findOrFail($team->final_topic_id);
        $this->assertSame('dosen', $taken->source);
        $student = $team->activeUsers()->first();
        $this->actingAs($admin)->withSession($session)->delete(route('admin.lecturer-topics.destroy', $taken))->assertSessionHasNoErrors();
        $this->assertModelMissing($taken);
        $team->refresh();
        $this->assertNotSame($taken->id, $team->final_topic_id);
        $this->assertFalse($team->applications()->where('status', 'diterima')->exists());
        $this->assertNull($team->supervisor()->where('source', 'sistem')->first());
        $notice = $student->notifications()->get()->firstWhere('data.title', 'Topik dosen dihapus admin');
        $this->assertStringContainsString('silakan ajukan topik lain', $notice->data['body']);
    }

    public function test_lecturer_sees_other_published_topics_but_manages_only_own(): void
    {
        $lecturer = $this->user('dosen@gmail.com');
        $others = Topic::query()->published()->where('lecturer_id', '!=', $lecturer->id)->first();
        $hiddenDraft = Topic::query()->where('source', 'dosen')->where('status', 'menunggu')->where('lecturer_id', '!=', $lecturer->id)->first();

        $page = $this->actingAs($lecturer)->get(route('dosen.topics.index'))->assertOk()->assertSee($others->title);
        if ($hiddenDraft) {
            $page->assertDontSee($hiddenDraft->title);
        }

        // Formulir tambah/edit tampil di atas halaman yang sama
        $own = Topic::query()->where('lecturer_id', $lecturer->id)->first();
        $this->actingAs($lecturer)->get(route('dosen.topics.index', ['edit' => $own->id]))->assertOk()->assertSee('Edit topik')->assertSee($own->object);
        $this->actingAs($lecturer)->get(route('dosen.topics.create'))->assertRedirect(route('dosen.topics.index', ['tambah' => 1]));
        $this->actingAs($lecturer)->get(route('dosen.topics.index', ['edit' => $others->id]))->assertForbidden();

        // Topik dosen lain tidak dapat diubah/dihapus
        $this->actingAs($lecturer)->get(route('dosen.topics.edit', $others))->assertForbidden();
        $this->actingAs($lecturer)->put(route('dosen.topics.update', $others), [])->assertForbidden();
        $this->actingAs($lecturer)->delete(route('dosen.topics.destroy', $others))->assertForbidden();
    }

    public function test_independent_topic_is_optional_and_parallel_with_lecturer_topics(): void
    {
        $period = Period::active();
        $leader = $this->user('mahasiswa14@gmail.com');
        $mate = $this->user('mahasiswa10@gmail.com');
        $mate->memberships()->delete();
        $leader->memberships()->delete();
        $team = Team::create(['period_id' => $period->id, 'name' => 'Tim Tanpa Mandiri',
            'leader_id' => $leader->id, 'status' => 'diterima', 'submitted_at' => now(), 'reviewed_at' => now()]);
        foreach ([$leader, $mate] as $i => $u) {
            $team->members()->create(['user_id' => $u->id, 'is_leader' => $i === 0, 'invite_status' => 'diterima', 'responded_at' => now()]);
        }
        $portfolio = ['portfolio_url' => 'https://drive.google.com/drive/folders/portofolio'];
        $bankTopic = Topic::query()->published()->where('period_id', $period->id)->get()->first(fn (Topic $t) => $t->remainingQuota() > 0);

        // Tanpa topik mandiri pun tim bisa langsung melamar topik dosen
        $this->actingAs($leader)->get(route('mahasiswa.topic.index', ['tab' => 'dosen']))->assertOk()
            ->assertDontSee('Pengajuan topik dosen dibuka setelah');
        $this->actingAs($leader)->post(route('mahasiswa.bank.apply', $bankTopic), $portfolio)->assertSessionHasNoErrors();
        $application = $team->applications()->sole();

        // Lamaran ditolak dan tim tidak mengajukan topik mandiri → belum ada topik final (konsekuensi tim)
        $this->actingAs($bankTopic->lecturer)->post(route('dosen.applications.decide', $application), ['decision' => 'reject', 'notes' => 'Belum sesuai'])
            ->assertSessionHasNoErrors();
        $this->assertNull($team->fresh()->final_topic_id);

        // Tim tetap boleh mengajukan topik mandiri; setelah diterima di topik dosen, topik mandiri ditutup
        $this->actingAs($leader)->get(route('mahasiswa.topic.index'))->assertOk()->assertSee('Pengajuan Topik Mandiri Tim')->assertDontSee('(opsional)');
        $other = Topic::query()->published()->where('period_id', $period->id)->whereKeyNot($bankTopic->id)->get()->first(fn (Topic $t) => $t->remainingQuota() > 0);
        $this->actingAs($leader)->post(route('mahasiswa.bank.apply', $other), $portfolio)->assertSessionHasNoErrors();
        $this->actingAs($other->lecturer)->post(route('dosen.applications.decide', $team->applications()->where('topic_id', $other->id)->sole()), ['decision' => 'approve'])
            ->assertSessionHasNoErrors();
        $this->assertSame($other->id, $team->fresh()->final_topic_id);
        $this->actingAs($leader)->post(route('mahasiswa.topic.store'), [
            'title' => 'Topik mandiri terlambat', 'description' => str_repeat('Permasalahan integrasi data. ', 3), 'object' => 'PT Contoh',
        ])->assertSessionHasErrors('title');
    }

    public function test_team_may_hold_several_pending_applications_until_one_is_accepted(): void
    {
        $student = $this->user('mahasiswa4@gmail.com');                  // Tim Lintang: 1 pengajuan menunggu (topik dsn3)
        $team = $student->teamFor(Period::active());
        $pending = $team->applications()->where('status', 'menunggu')->firstOrFail();
        $another = Topic::query()->published()->where('title', 'like', 'Dashboard%')->firstOrFail();
        $portfolio = ['portfolio_url' => 'https://drive.google.com/x'];

        // Masih menunggu → tetap boleh mengajukan topik lain, tetapi tidak topik yang sama dua kali
        $this->actingAs($student)->post(route('mahasiswa.bank.apply', $another), $portfolio)->assertSessionHasNoErrors();
        $this->actingAs($student)->post(route('mahasiswa.bank.apply', $another), $portfolio)->assertSessionHasErrors('topic');
        $this->assertSame(2, $team->applications()->where('status', 'menunggu')->count());

        // To Do dosen memuat pengajuan yang perlu diputuskan
        $this->actingAs($this->user('dosen3@gmail.com'))->get(route('dosen.dashboard'))->assertOk()
            ->assertSee('To Do')->assertSee('Putuskan pengajuan '.$team->name);

        // Halaman utama menampilkan kuota topik; pelamar tampil di halaman pengajuan topiknya
        $this->actingAs($this->user('dosen3@gmail.com'))->get(route('dosen.applications.index'))->assertOk()
            ->assertSee('Topik Saya')->assertSeeText('Lihat Pengajuan');
        $this->actingAs($this->user('dosen3@gmail.com'))->get(route('dosen.applications.show', $pending->topic))->assertOk()
            ->assertSee($team->name);

        // Satu diterima → pengajuan lain otomatis dibatalkan dan pengajuan baru ditolak
        $this->actingAs($this->user('dosen3@gmail.com'))->post(route('dosen.applications.decide', $pending), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('dibatalkan', $team->applications()->where('topic_id', $another->id)->value('status'));
        $third = Topic::query()->published()->whereNotIn('id', [$another->id, $pending->topic_id])->firstOrFail();
        $this->actingAs($student)->post(route('mahasiswa.bank.apply', $third), $portfolio)->assertSessionHasErrors('topic');

        // Penolakan boleh tanpa alasan
        $other = TopicApplication::create(['topic_id' => $third->id, 'team_id' => Team::where('name', 'Tim Bentala')->value('id')]);
        $this->actingAs($third->lecturer)->post(route('dosen.applications.decide', $other), ['decision' => 'reject'])->assertSessionHasNoErrors();
        $this->assertSame('ditolak', $other->fresh()->status);
    }

    public function test_quota_full_blocks_application(): void
    {
        $topic = Topic::query()->published()->where('title', 'like', 'Dashboard%')->first();
        $topic->update(['quota' => 1]);
        $t2 = Team::query()->where('name', 'Tim Lintang')->first();
        TopicApplication::create(['topic_id' => $topic->id, 'team_id' => Team::where('name', 'Tim Bentala')->value('id'), 'status' => 'diterima']);
        $t2->applications()->delete();

        $this->actingAs($this->user('mahasiswa4@gmail.com'))->post(route('mahasiswa.bank.apply', $topic), ['portfolio_url' => 'https://drive.google.com/x'])
            ->assertSessionHasErrors(['topic' => 'Kuota topik ini sudah penuh. Pilih topik lain.']);
    }
}
