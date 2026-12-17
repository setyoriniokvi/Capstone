<?php

namespace Database\Seeders;

use App\Models\ForbiddenKeyword;
use App\Models\LecturerProfile;
use App\Models\LoadQuota;
use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\ScoreAdjustment;
use App\Models\SupportFile;
use App\Models\Team;
use App\Models\TeamLecturer;
use App\Models\TopicInstruction;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\SystemNotice;
use App\Services\QrService;
use App\Services\ScreeningService;
use App\Services\TopicService;
use App\Support\PeriodContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DATA DEMO FINAL (presentasi ke Kaprodi) — mengisi periode milik akun demo admin prodi (adminprodi@gmail.com).
 *
 * 1. Bersihkan data dummy: akun dosen2..n / mahasiswa2..n @gmail.com dan semua akun @demo.test, beserta tim yang tidak
 *    beranggotakan akun asli (dokumen, log, nilai, topik ikut terhapus lewat foreign key). Akun demo di halaman login
 *    (config capstone.demo_accounts) dan akun asli TIDAK dihapus; log aktivitas tetap disimpan (user_id menjadi kosong).
 * 2. Isi ulang setiap proses dengan data contoh (semua akun @gmail.com, password "password"; nomor WA dikosongkan):
 *    registrasi (menunggu / diterima / ditolak / draft), topik mandiri & dosen, pelamar, plotting, kuota, log bimbingan,
 *    dokumen & sinkronisasi, penilaian (final / draft), peer review, penyesuaian nilai, rekap, reminder, notifikasi,
 *    file pendukung. Semua akun demo ditandai sudah pernah masuk.
 *
 * Dapat dijalankan ulang (data demo lama dibersihkan dulu):
 *   php artisan db:seed --class=DemoFinalSeeder
 */
class DemoFinalSeeder extends ShowcaseSeeder
{
    /** Semua akun demo memakai @gmail.com (permintaan demo final). */
    public const DOMAIN = 'gmail.com';

    /**
     * Akun demo/dummy yang dibersihkan sebelum diisi ulang: dosen2@ / mahasiswa14@gmail.com (data lama), mhs02@gmail.com …
     * dan akun dosen demo (andi@ … sari@gmail.com) dari run sebelumnya, serta semua akun @demo.test lama.
     * Akun demo login (dosen@ / mahasiswa@gmail.com, dst.) tidak termasuk.
     */
    private const DUMMY_GMAIL = '/^((dosen|mahasiswa|mhs)\d+|andi|rina|budi|dewi|fajar|sari)@gmail\.com$/';

    /** @var list<string> file lokal milik data yang dihapus; dibuang setelah transaksi berhasil */
    private array $orphanFiles = [];

    public function run(ScreeningService $screening, TopicService $topics, QrService $qr): void
    {
        $prodiAdmin = User::query()->where('email', 'adminprodi@gmail.com')->first()
            ?? throw new RuntimeException('Akun demo adminprodi@gmail.com tidak ditemukan.');
        $period = Period::query()->where('admin_user_id', $prodiAdmin->id)->orderByDesc('is_active')->orderByDesc('id')->first()
            ?? throw new RuntimeException('Periode milik adminprodi@gmail.com tidak ditemukan.');

        DB::transaction(function () use ($period, $prodiAdmin, $screening, $topics, $qr) {
            $this->period = $period;
            $this->prodiAdmin = $prodiAdmin;
            $this->admin = User::query()->where('email', 'admin@gmail.com')->firstOrFail();
            $this->start = Carbon::parse($period->starts_on)->startOfWeek();

            $this->cleanUp();
            PeriodContext::using($period, function () use ($screening, $topics, $qr) {
                $this->completeMilestones();
                $this->topicRules();
                $this->finalPeople();
                $this->finalQuotas();
                $bank = $this->finalBankTopics();
                $this->finalTeams($bank, $screening, $topics, $qr);
                $this->realTeam($bank, $topics);
                $this->finalSupportFiles();
                $this->finalReminders();
                $this->finalNotifications();
            });
        });

        // Hanya file yang tidak dirujuk lagi: file demo baru bisa memakai path yang sama dengan file lama yang dihapus.
        $used = DB::table('document_versions')->pluck('local_path')
            ->merge(DB::table('team_members')->pluck('khs_path'))->merge(DB::table('team_members')->pluck('domicile_path'))
            ->merge(DB::table('support_files')->pluck('path'))->filter()->all();
        Storage::disk('local')->delete(array_values(array_diff($this->orphanFiles, $used)));
    }

    // ------------------------------------------------------------------ pembersihan

    private function cleanUp(): void
    {
        $users = User::query()->get(['id', 'email']);
        $demo = collect(config('capstone.demo_accounts'))->flatten()->map(fn ($e) => strtolower($e));
        $dummyIds = $users->filter(fn ($u) => preg_match(self::DUMMY_GMAIL, strtolower($u->email)) || str_ends_with($u->email, '@demo.test'))->pluck('id');
        $realEmails = $users->reject(fn ($u) => $dummyIds->contains($u->id) || $demo->contains(strtolower($u->email)))->pluck('email')->map(fn ($e) => strtolower($e));
        $demoIds = $users->filter(fn ($u) => $demo->contains(strtolower($u->email)))->pluck('id');

        // Tim tanpa akun asli (anggota aktif maupun arsip pendaftar) = data dummy
        $teams = Team::query()->with('members.user:id,email')->get()->filter(function (Team $team) use ($realEmails) {
            $emails = $team->members->toBase()->map(fn ($m) => strtolower((string) $m->user?->email))
                ->merge(collect($team->archived_members ?? [])->map(fn ($m) => strtolower((string) ($m['email'] ?? ''))));

            return $emails->intersect($realEmails)->isEmpty();
        });
        $teamIds = $teams->pluck('id');

        $this->orphanFiles = DB::table('document_versions')->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->whereIn('documents.team_id', $teamIds)->orWhereIn('document_versions.uploaded_by', $dummyIds)->pluck('local_path')
            ->merge(DB::table('team_members')->whereIn('team_id', $teamIds)->orWhereIn('user_id', $dummyIds)->get(['khs_path', 'domicile_path'])
                ->flatMap(fn ($m) => [$m->khs_path, $m->domicile_path]))
            ->merge(DB::table('support_files')->where('path', 'like', 'support-files/demo-final-%')->pluck('path'))
            ->filter()->unique()->values()->all();

        DB::table('teams')->whereIn('id', $teamIds)->delete();
        // Topik dosen milik akun demo / dummy (pelamar ikut terhapus); topik dosen akun asli dipertahankan
        DB::table('topics')->where('source', 'dosen')->whereIn('lecturer_id', $dummyIds->merge($demoIds))->delete();
        DB::table('users')->whereIn('id', $dummyIds)->delete();

        // Data turunan akun demo yang akan diisi ulang
        $morph = (new User)->getMorphClass();
        DB::table('notifications')->where('notifiable_type', $morph)
            ->where(fn ($q) => $q->whereIn('notifiable_id', $demoIds)->orWhereNotIn('notifiable_id', DB::table('users')->select('id')))->delete();
        DB::table('sessions')->whereNotNull('user_id')->whereNotIn('user_id', DB::table('users')->select('id'))->delete();
        DB::table('reminder_dispatches')->where('period_id', $this->period->id)->whereIn('lecturer_id', $demoIds)->delete();
        DB::table('load_quotas')->where('period_id', $this->period->id)->delete();
        DB::table('support_files')->where('path', 'like', 'support-files/demo-final-%')->delete();
    }

    // ------------------------------------------------------------------ jadwal

    /** Lengkapi milestone yang belum ada agar seluruh tahap tampil di timeline (milestone yang sudah ada tidak diubah). */
    private function completeMilestones(): void
    {
        $end = Carbon::parse($this->period->ends_on)->setTime(23, 59);
        $rows = [
            'registrasi_tim' => ['Registrasi tim', $this->at(1, 0), now()->addWeeks(2)->endOfDay()->min($end)],
            'bimbingan' => ['Bimbingan & logbook', $this->at(2, 0), $end->copy()->subWeeks(2)],
            'peer_review' => ['Peer review', now()->subWeek()->startOfDay(), $end->copy()->subWeek()],
            'pameran' => ['Pameran prototipe', $end->copy()->subDays(4)->setTime(8, 0), $end->copy()->subDays(3)->setTime(17, 0)],
        ];
        $order = (int) $this->period->milestones()->max('sort_order');
        foreach ($rows as $kind => [$name, $from, $to]) {
            if (! $this->period->milestones()->where('kind', $kind)->exists()) {
                $this->period->milestones()->create(['name' => $name, 'kind' => $kind, 'starts_at' => $from, 'due_at' => $to, 'sort_order' => ++$order]);
            }
        }
        // Urutkan ulang sesuai tanggal mulai
        foreach ($this->period->milestones()->orderBy('starts_at')->orderBy('due_at')->get() as $i => $milestone) {
            $milestone->update(['sort_order' => $i]);
        }
    }

    /**
     * Instruksi pengajuan topik & kata kunci terlarang periode ini (isi uji coba lama diganti). Kata kunci dipilih agar
     * menandai satu topik mandiri & satu topik dosen yang masih menunggu approval.
     */
    private function topicRules(): void
    {
        TopicInstruction::query()->delete();
        TopicInstruction::create(['source' => 'mandiri', 'body' => "Topik mandiri berasal dari masalah nyata di tempat Kerja Praktek.\nSertakan objek/mitra, rumusan masalah, dan proses bisnis yang akan diintegrasikan. Hindari topik yang hanya berupa aplikasi CRUD."]);
        TopicInstruction::create(['source' => 'dosen', 'body' => "Topik dosen wajib menyebutkan problem owner, kuota tim, dan kompetensi yang dibutuhkan.\nTopik lintas peminatan diperbolehkan."]);

        ForbiddenKeyword::query()->delete();
        foreach (['mandiri' => ['absensi', 'rekomendasi', 'chatbot'], 'dosen' => ['IoT', 'blockchain']] as $source => $keywords) {
            foreach ($keywords as $keyword) {
                ForbiddenKeyword::create(['source' => $source, 'keyword' => $keyword]);
            }
        }
    }

    // ------------------------------------------------------------------ akun

    private function finalPeople(): void
    {
        $password = config('capstone.demo_password');
        $lastLogin = fn (int $i) => now()->subHours(3 + $i * 5)->subMinutes($i * 7);

        // [kunci, nama, kode, NIP, peminatan, pembimbing, penguji, dosen kelas, password]
        $rows = [
            ['ratna', null, 'RWL', '198004122006042001', 'Enterprise Intelligence System Development', true, true, true, null],
            ['andi', 'Dr. Andi Wijaya, S.T., M.T.', 'ADW', '198201012008011001', 'Enterprise Intelligence System Development', true, true, true, $password],
            ['rina', 'Rina Kusuma, S.Kom., M.Kom.', 'RKS', '198503152010122002', 'Enterprise Data Management', true, true, false, $password],
            ['budi', 'Dr. Budi Santoso, M.Sc.', 'BST', '197907202005011003', 'System Architecture and Governance', false, true, false, $password],
            ['dewi', 'Dewi Lestari, S.T., M.T.', 'DLS', '198811052014042004', 'Enterprise Resource Planning', true, false, true, $password],
            ['fajar', 'Fajar Nugroho, S.Kom., M.Sc.', 'FNG', '199002102018031005', 'Enterprise Infrastructure Management', true, true, true, $password],
            ['sari', 'Sari Utami, S.E., M.M.', 'SUT', '199104252019032006', 'Enterprise Resource Planning', true, true, false, $password],
        ];
        foreach ($rows as $i => [$key, $name, $code, $nip, $spec, $supervise, $examine, $class, $pw]) {
            $user = $key === 'ratna'
                ? User::query()->where('email', 'dosen@gmail.com')->firstOrFail()
                : User::create(['name' => $name, 'email' => "{$key}@".self::DOMAIN, 'role' => 'dosen', 'password' => $pw]);
            $user->forceFill(['last_login_at' => $lastLogin($i), 'is_active' => true])->save();
            LecturerProfile::query()->withoutGlobalScopes()->updateOrCreate(['user_id' => $user->id, 'period_id' => $this->period->id], [
                'lecturer_code' => $code, 'nip' => $nip, 'specialization' => $spec,
                'can_supervise' => $supervise, 'can_examine' => $examine, 'is_class_lecturer' => $class,
            ]);
            $user->joinPeriod($this->period, true);
            $this->lecturers[$key] = $user;
        }

        // [no, nama, kelas, SKS, asal, peminatan, nilai KP]; no 1 = akun demo mahasiswa@gmail.com
        $rows = [
            [1, null, 'SI-47-01', 128, 'Kota Bandung, Jawa Barat', 2, 'A'],
            [2, 'Bima Nugraha', 'SI-47-01', 124, 'Kota Medan, Sumatera Utara', 1, 'AB'],
            [3, 'Citra Ayuningtyas', 'SI-47-02', 130, 'Kota Semarang, Jawa Tengah', 3, 'A'],
            [4, 'Dimas Prakoso', 'SI-47-02', 126, 'Kota Surabaya, Jawa Timur', 4, 'B'],
            [5, 'Eka Larasati', 'SI-47-03', 121, 'Kota Samarinda, Kalimantan Timur', 0, 'AB'],
            [6, 'Farhan Akbar', 'SI-47-03', 119, 'Kota Makassar, Sulawesi Selatan', 3, 'B'],
            [7, 'Gita Permatasari', 'SI-47-04', 122, 'Kota Denpasar, Bali', 2, 'A'],
            [8, 'Hafiz Ramadhan', 'SI-47-04', 116, 'Kota Pekanbaru, Riau', 1, 'BC'],
            [9, 'Indah Puspita', 'SI-47-05', 127, 'Kota Yogyakarta, DI Yogyakarta', 2, 'A'],
            [10, 'Joko Santoso', 'SI-47-05', 118, 'Kota Malang, Jawa Timur', 4, 'B'],
            [11, 'Kevin Wijaya', 'SI-47-06', 125, 'Kota Serang, Banten', 0, 'AB'],
            [12, 'Laras Sekar', 'SI-47-06', 120, 'Kota Jayapura, Papua', 3, 'B'],
            [13, 'Mira Anggraini', 'SI-47-07', 123, 'Kota Padang, Sumatera Barat', 1, 'AB'],
            [14, 'Naufal Hakim', 'SI-47-07', 131, 'Kota Banda Aceh, Aceh', 0, 'A'],
            [15, 'Olivia Hartono', 'SI-47-08', 122, 'Kota Pontianak, Kalimantan Barat', 2, 'B'],
            [16, 'Putra Mahendra', 'SI-47-08', 117, 'Kota Mataram, NTB', 4, 'BC'],
            [17, 'Qonita Azzahra', 'SI-47-09', 126, 'Kota Palembang, Sumatera Selatan', 3, 'AB'],
            [18, 'Rizal Fauzan', 'SI-47-09', 120, 'Kota Bogor, Jawa Barat', 1, 'B'],
            [19, 'Salsabila Putri', 'SI-47-10', 102, 'Kota Cirebon, Jawa Barat', 2, 'C'],   // SKS < 110 → screening gagal
            [20, 'Taufik Hidayat', 'SI-47-10', 129, 'Kota Manado, Sulawesi Utara', 0, 'A'],
            [21, 'Umi Kalsum', 'SI-47-INT', 124, 'Kota Kupang, NTT', 4, 'AB'],
            [22, 'Vino Saputra', 'SI-47-01', 125, 'Kota Balikpapan, Kalimantan Timur', 3, 'B'],
            [23, 'Wulan Sari', 'SI-47-02', 121, 'Kota Tasikmalaya, Jawa Barat', 1, 'AB'],
            [24, 'Yoga Pratama', 'SI-47-03', 127, 'Kota Bekasi, Jawa Barat', 0, 'A'],
            [25, 'Zahra Amelia', 'SI-47-04', 123, 'Kota Depok, Jawa Barat', 2, 'B'],
            [26, 'Arif Rahman', 'SI-47-05', 118, 'Kota Jambi, Jambi', 3, 'B'],
            [27, 'Bella Oktaviani', 'SI-47-06', 112, 'Kota Bengkulu, Bengkulu', 4, 'BC'],
            [28, 'Candra Kirana', 'SI-47-07', 100, 'Kota Ambon, Maluku', 1, 'C'],   // belum memenuhi SKS minimal
            [29, 'Dian Safitri', 'SI-47-08', 124, 'Kota Sukabumi, Jawa Barat', 3, 'AB'],
            [30, 'Erlangga Putra', 'SI-47-08', 121, 'Kota Kediri, Jawa Timur', 1, 'B'],
            [31, 'Fitri Handayani', 'SI-47-09', 126, 'Kota Purwokerto, Jawa Tengah', 4, 'A'],
            [32, 'Galih Pratama', 'SI-47-09', 119, 'Kota Garut, Jawa Barat', 0, 'B'],
        ];
        $courses = $this->period->registrationRule?->courses()->pluck('code')->all() ?: ['KP'];
        foreach ($rows as $i => [$no, $name, $class, $sks, $region, $spec, $grade]) {
            $data = [
                'class_name' => $class, 'sks_passed' => $sks, 'origin_region' => $region, 'specialization' => self::SPECIALIZATIONS[$spec],
                'passed_courses' => $sks >= 110 ? $courses : [], 'course_grades' => array_fill_keys($courses, $grade), 'is_active' => true,
            ];
            $user = $no === 1
                ? tap(User::query()->where('email', 'mahasiswa@gmail.com')->firstOrFail())->update($data)
                : User::create($data + ['name' => $name, 'email' => sprintf('mhs%02d@', $no).self::DOMAIN, 'role' => 'mahasiswa', 'password' => $password,
                    'nim' => '1032230'.sprintf('%05d', $no)]);
            $user->forceFill(['last_login_at' => $lastLogin($i + 1)])->save();
            $user->joinPeriod($this->period, true);
            $this->students[sprintf('s%02d', $no)] = $user;
        }

        foreach ([$this->admin, $this->prodiAdmin] as $i => $admin) {
            $admin->forceFill(['last_login_at' => now()->subHours(1 + $i)])->save();
        }
    }

    private function finalQuotas(): void
    {
        $base = ['period_id' => $this->period->id];
        LoadQuota::create($base + ['scope' => 'global', 'category' => null, 'lecturer_id' => null, 'supervise_min' => 1, 'supervise_max' => 4, 'examine_min' => 1, 'examine_max' => 4]);
        LoadQuota::create($base + ['scope' => 'kategori', 'category' => 'dosen_kelas', 'lecturer_id' => null, 'supervise_min' => 2, 'supervise_max' => 5, 'examine_min' => 1, 'examine_max' => 5]);
        LoadQuota::create($base + ['scope' => 'dosen', 'category' => null, 'lecturer_id' => $this->lecturers['budi']->id, 'supervise_min' => 0, 'supervise_max' => 0, 'examine_min' => 2, 'examine_max' => 6]);
    }

    // ------------------------------------------------------------------ topik dosen

    /** @return array<string, Topic> */
    private function finalBankTopics(): array
    {
        $rows = [
            // kunci => [pengusul, judul, bidang, kuota, objek, peminatan, status, catatan admin, pengusul bersama]
            'gudang' => ['ratna', 'Integrasi data persediaan multi-gudang untuk perencanaan pengadaan', 'Supply Chain', 2, 'PT Sinar Distribusi Nusantara', [2, 3], 'diterima', null, ['fajar']],
            'akademik' => ['rina', 'Dashboard pemantauan kinerja layanan akademik berbasis data terintegrasi', 'Business Intelligence', 1, 'Direktorat Akademik Universitas', [2, 0], 'diterima', null, []],
            'umkm' => ['ratna', 'Platform pelaporan keuangan UMKM yang terhubung dengan sistem kasir', 'Sistem Informasi Keuangan', 2, 'Koperasi UMKM Kota Bandung', [0, 3], 'diterima', null, []],
            'produksi' => ['dewi', 'Perancangan ERP penjadwalan produksi terintegrasi dengan perawatan mesin', 'Enterprise Resource Planning', 2, 'PT Tekstil Majalaya Jaya', [3, 1], 'diterima', null, []],
            'retail' => ['sari', 'Sistem rekomendasi stok toko ritel berbasis data penjualan harian', 'Retail Analytics', 2, 'Koperasi Mahasiswa Telkom University', [3, 2], 'diterima', null, []],
            'kampus' => ['andi', 'Sistem pemesanan dan pemantauan ruang kelas pintar terintegrasi jadwal akademik', 'Smart Campus', 1, 'Direktorat Sistem Informasi Kampus', [2, 0], 'diterima', null, []],
            'datagov' => ['budi', 'Kerangka tata kelola data induk untuk integrasi sistem layanan kampus', 'Tata Kelola Data', 1, 'Biro Perencanaan Kampus', [4, 1], 'diterima', null, []],
            'energi' => ['andi', 'Aplikasi pemantauan konsumsi energi gedung kampus berbasis IoT', 'Internet of Things', 2, 'Unit Logistik & Fasilitas Kampus', [1, 2], 'menunggu', null, ['ratna']],
            'blockchain' => ['budi', 'Kajian tata kelola blockchain untuk arsip digital', 'Tata Kelola TI', 1, 'Arsip Daerah Kota Bandung', [4], 'ditolak', 'Ruang lingkup terlalu luas untuk satu semester; mohon dipersempit ke satu proses arsip.', []],
        ];
        $topics = [];
        foreach ($rows as $key => [$owner, $title, $field, $quota, $object, $specs, $status, $notes, $co]) {
            $topic = Topic::create([
                'period_id' => $this->period->id, 'source' => 'dosen', 'lecturer_id' => $this->lecturers[$owner]->id,
                'title' => $title, 'field' => $field, 'quota' => $quota, 'object' => $object, 'prodi_codes' => ['SI'],
                'specializations' => array_map(fn ($i) => self::SPECIALIZATIONS[$i], $specs),
                'competencies' => "Analisis kebutuhan dan pemodelan proses bisnis.\nPerancangan basis data dan integrasi sistem.",
                'description' => "{$title}. Tim memetakan proses bisnis eksisting di {$object}, merancang solusi sistem terintegrasi, lalu memverifikasi rancangan bersama problem owner.",
                'status' => $status, 'review_notes' => $notes,
                'reviewed_by' => $status === 'menunggu' ? null : $this->prodiAdmin->id, 'reviewed_at' => $status === 'menunggu' ? null : $this->at(2, 1),
                'created_at' => $this->at(1, 2),
            ]);
            $topic->proposers()->attach($this->lecturers[$owner]->id);
            foreach ($co as $c) {
                $topic->proposers()->attach($this->lecturers[$c]->id, ['invited_by' => $this->lecturers[$owner]->id]);
            }
            $topics[$key] = $topic;
        }

        return $topics;
    }

    // ------------------------------------------------------------------ tim

    /** @param array<string, Topic> $bank */
    private function finalTeams(array $bank, ScreeningService $screening, TopicService $topics, QrService $qr): void
    {
        $s = $this->students;
        $l = $this->lecturers;

        // 1. Tim Nusantara (akun demo mahasiswa@gmail.com, pembimbing dosen@gmail.com) — semua nilai final, peer review lengkap;
        //    satu log bimbingan terbaru masih menunggu persetujuan pembimbing.
        $t = $this->team('Tim Nusantara', [$s['s01'], $s['s02'], $s['s03']], 'diterima', $screening, $qr);
        $this->apply($t, $bank['gudang'], 'diterima', $l['ratna'], $topics, 'Pengalaman KP di bagian gudang distributor.');
        $this->plot($t, 'penguji', $l['budi']);
        $this->logbooks($t, 11, 10, 0, $l['ratna'], $s['s01']);
        $this->document($t, 'proposal', $s['s01'], 2, 'berhasil', 'disetujui', 'Sudah sesuai template. Lanjutkan.');
        $this->document($t, 'laporan_progress', $s['s02'], 1, 'berhasil', 'disetujui', 'Progress baik, pertahankan.');
        $this->document($t, 'laporan_akhir', $s['s01'], 1, 'berhasil', 'ditinjau', null);
        $this->assessAll($t, ['proposal', 'laporan_progress', 'sidang_pembimbing'], $l['ratna'], 'pembimbing', 'final', 1.0);
        $this->assessAll($t, ['sidang_penguji', 'pameran'], $l['budi'], 'penguji', 'final', 0.97);
        $this->peer($t, 'semua', [5, 4, 5, 4, 5, 5]);

        // 2. Tim Cakrawala — selesai dengan nilai lebih rendah; penguji dosen@gmail.com; satu anggota mendapat penyesuaian nilai
        $t = $this->team('Tim Cakrawala', [$s['s04'], $s['s05'], $s['s06']], 'diterima', $screening, $qr);
        $this->independent($t, 'Sistem informasi manajemen aset fasilitas kampus berbasis QR', 'diterima', $topics);
        $this->plot($t, 'pembimbing', $l['rina']);
        $this->plot($t, 'penguji', $l['ratna']);
        $this->logbooks($t, 9, 9, 0, $l['rina'], $s['s04']);
        $this->document($t, 'proposal', $s['s04'], 1, 'berhasil', 'disetujui', null);
        $this->document($t, 'laporan_progress', $s['s05'], 2, 'berhasil', 'disetujui', null);
        $this->document($t, 'laporan_akhir', $s['s04'], 1, 'berhasil', 'disetujui', null);
        $this->assessAll($t, ['proposal', 'laporan_progress', 'sidang_pembimbing'], $l['rina'], 'pembimbing', 'final', 0.85);
        $this->assessAll($t, ['sidang_penguji', 'pameran'], $l['ratna'], 'penguji', 'final', 0.82);
        $this->peer($t, 'semua', [4, 3, 4, 4, 3, 4]);
        ScoreAdjustment::create(['team_id' => $t->id, 'student_id' => $s['s06']->id, 'lecturer_id' => $l['rina']->id, 'score' => 20,
            'reason' => 'Kontribusi pada pengujian sistem minim dan dua kali tidak hadir bimbingan tanpa keterangan.']);

        // 3. Tim Harmoni — berjalan; pembimbing dosen@gmail.com: sidang pembimbing masih draft, log ada yang menunggu & ditolak
        $t = $this->team('Tim Harmoni', [$s['s07'], $s['s08']], 'diterima', $screening, $qr);
        $this->independent($t, 'Aplikasi pemesanan dan antrean layanan bengkel UMKM', 'diterima', $topics);
        $this->plot($t, 'pembimbing', $l['ratna']);
        $this->plot($t, 'penguji', $l['budi']);
        $this->logbooks($t, 9, 6, 1, $l['ratna'], $s['s07']);
        $this->document($t, 'proposal', $s['s07'], 1, 'berhasil', 'disetujui', null);
        $this->document($t, 'laporan_progress', $s['s08'], 2, 'berhasil', 'revisi', 'Bab 3 perlu diagram konteks dan DFD level 1.');
        $this->document($t, 'laporan_akhir', $s['s07'], 1, 'menunggu', 'dikumpulkan', null);
        $this->assessAll($t, ['proposal', 'laporan_progress'], $l['ratna'], 'pembimbing', 'final', 0.8);
        $this->assessAll($t, ['sidang_pembimbing'], $l['ratna'], 'pembimbing', 'draft', 0.75, half: true);
        $this->peer($t, 'sebagian', [4, 4, 5, 4, 4, 4]);

        // 4. Tim Lentera — topik mandiri pernah ditolak, lalu diterima di topik dosen; laporan progress gagal sinkron Drive
        $t = $this->team('Tim Lentera', [$s['s09'], $s['s10'], $s['s11']], 'diterima', $screening, $qr);
        $this->independent($t, 'Aplikasi absensi karyawan berbasis wajah', 'ditolak', $topics, 'Topik sudah banyak dikerjakan dan belum menunjukkan integrasi proses bisnis. Silakan pilih topik dosen.');
        $this->apply($t, $bank['akademik'], 'diterima', $l['rina'], $topics, 'Tertarik pada business intelligence akademik.');
        $this->plot($t, 'penguji', $l['andi']);
        $this->logbooks($t, 6, 5, 0, $l['rina'], $s['s09']);
        $this->document($t, 'proposal', $s['s09'], 1, 'berhasil', 'ditinjau', null);
        $this->document($t, 'laporan_progress', $s['s10'], 1, 'gagal', 'dikumpulkan', null);
        $this->assessAll($t, ['proposal'], $l['rina'], 'pembimbing', 'final', 0.78);

        // 5. Tim Pelangi — topik mandiri menunggu approval admin, belum diplot (demo plotting)
        $t = $this->team('Tim Pelangi', [$s['s12'], $s['s13']], 'diterima', $screening, $qr);
        $this->independent($t, 'Sistem rekomendasi menu katering sehat berbasis data pesanan', 'menunggu', $topics);

        // 6. Tim Samudera — melamar topik dosen@gmail.com, menunggu keputusan (demo approval pelamar)
        $t = $this->team('Tim Samudera', [$s['s14'], $s['s15'], $s['s16']], 'diterima', $screening, $qr);
        $this->apply($t, $bank['umkm'], 'menunggu', null, $topics, 'Anggota tim pernah membantu pembukuan UMKM keluarga.');

        // 7. Tim Bahari — registrasi menunggu, satu anggota SKS < 110 (screening gagal)
        $this->team('Tim Bahari', [$s['s17'], $s['s18'], $s['s19']], 'menunggu', $screening, $qr);

        // 8. Tim Gemilang — registrasi menunggu, semua syarat terpenuhi
        $this->team('Tim Gemilang', [$s['s20'], $s['s21']], 'menunggu', $screening, $qr);

        // 9. Tim Rinjani — registrasi ditolak (tim dibubarkan, pendaftar tersimpan di log)
        Team::create([
            'period_id' => $this->period->id, 'name' => 'Tim Rinjani', 'leader_id' => null, 'status' => 'ditolak',
            'review_notes' => 'KHS anggota kedua tidak terbaca. Silakan daftar ulang dengan KHS yang jelas.',
            'reviewed_by' => $this->prodiAdmin->id, 'reviewed_at' => $this->at(2, 3), 'submitted_at' => $this->at(2, 1),
            'archived_members' => [
                ['name' => 'Hendra Kurniawan', 'is_leader' => true, 'nim' => '103223009901', 'email' => 'hendra@'.self::DOMAIN, 'sks_passed' => 120, 'grades' => ['KP' => 'B'], 'specialization' => self::SPECIALIZATIONS[1], 'origin_region' => 'Kota Cimahi, Jawa Barat'],
                ['name' => 'Intan Maharani', 'is_leader' => false, 'nim' => '103223009902', 'email' => 'intan@'.self::DOMAIN, 'sks_passed' => 115, 'grades' => ['KP' => 'BC'], 'specialization' => self::SPECIALIZATIONS[1], 'origin_region' => 'Kota Garut, Jawa Barat'],
            ],
        ]);

        // 10. Tim Kirana — draft: ketua sudah mengundang, undangan anggota belum dijawab
        $t = $this->team('Tim Kirana', [$s['s22']], 'draft', $screening, $qr);
        $t->members()->create(['user_id' => $s['s23']->id, 'invite_status' => 'diundang']);

        // 11. Tim Garuda — topik dosen Dr. Andi diterima; penguji Rina; log & proposal menunggu tindak lanjut pembimbing
        $t = $this->team('Tim Garuda', [$s['s24'], $s['s25'], $s['s26']], 'diterima', $screening, $qr);
        $this->apply($t, $bank['kampus'], 'diterima', $l['andi'], $topics, 'Tim pernah membuat prototipe pemesanan ruang saat KP.');
        $this->plot($t, 'penguji', $l['rina']);
        $this->logbooks($t, 5, 3, 0, $l['andi'], $s['s24']);
        $this->document($t, 'proposal', $s['s24'], 1, 'berhasil', 'disetujui', 'Rumusan masalah jelas. Tambahkan batasan sistem.');
        $this->document($t, 'laporan_progress', $s['s25'], 1, 'berhasil', 'dikumpulkan', null);
        $this->assessAll($t, ['proposal'], $l['andi'], 'pembimbing', 'final', 0.88);
        $this->assessAll($t, ['laporan_progress'], $l['andi'], 'pembimbing', 'draft', 0.8, half: true);

        // 12. Tim Mahakam — topik mandiri diterima; pembimbing Dewi, penguji Sari
        $t = $this->team('Tim Mahakam', [$s['s29'], $s['s30']], 'diterima', $screening, $qr);
        $this->independent($t, 'Sistem informasi distribusi dan tagihan air bersih desa', 'diterima', $topics);
        $this->plot($t, 'pembimbing', $l['dewi']);
        $this->plot($t, 'penguji', $l['sari']);
        $this->logbooks($t, 6, 4, 1, $l['dewi'], $s['s29']);
        $this->document($t, 'proposal', $s['s29'], 1, 'berhasil', 'disetujui', 'Sudah baik. Lengkapi lampiran wawancara.');
        $this->document($t, 'laporan_progress', $s['s30'], 1, 'berhasil', 'ditinjau', null);
        $this->assessAll($t, ['proposal'], $l['dewi'], 'pembimbing', 'final', 0.83);
        $this->assessAll($t, ['laporan_progress'], $l['dewi'], 'pembimbing', 'draft', 0.78, half: true);

        // 13. Tim Kapuas — topik mandiri diterima, pembimbing Fajar, penguji BELUM diplot (demo plotting)
        $t = $this->team('Tim Kapuas', [$s['s31'], $s['s32']], 'diterima', $screening, $qr);
        $this->independent($t, 'Dashboard pemantauan rantai dingin hasil perikanan koperasi nelayan', 'diterima', $topics);
        $this->plot($t, 'pembimbing', $l['fajar']);
        $this->logbooks($t, 3, 2, 0, $l['fajar'], $s['s31']);
        $this->document($t, 'proposal', $s['s31'], 1, 'berhasil', 'dikumpulkan', null);

        // s27 & s28 belum bertim (bebas untuk demo registrasi tim baru; s28 belum memenuhi SKS)

        foreach (TeamLecturer::query()->whereIn('team_id', Team::query()->where('period_id', $this->period->id)->pluck('id'))->get() as $assignment) {
            LecturerProfile::grant($assignment->lecturer_id, $assignment->role);
        }
    }

    /**
     * Tim akun asli yang sudah diterima tetapi belum bertopik (mis. tim milik auliarizki389@gmail.com): diberi topik dosen,
     * pembimbing & penguji, beberapa log bimbingan, dan proposal agar halamannya tidak kosong saat demo. Anggota tidak diubah.
     *
     * @param  array<string, Topic>  $bank
     */
    private function realTeam(array $bank, TopicService $topics): void
    {
        $teams = Team::query()->where('period_id', $this->period->id)->where('status', 'diterima')
            ->whereNotIn('id', Team::query()->whereIn('name', $this->demoTeamNames())->select('id'))
            ->whereDoesntHave('lecturers')->with('members.user')->get();
        foreach ($teams as $team) {
            $members = $team->members->where('invite_status', 'diterima')->pluck('user')->filter()->values();
            if ($members->isEmpty()) {
                continue;
            }
            foreach ($members as $member) {
                $member->joinPeriod($this->period, true);
            }
            // Idempoten: saat dijalankan ulang, log & proposal dari run sebelumnya dipertahankan (dosen demo dibuat ulang).
            if (! $team->applications()->where('status', 'diterima')->exists()) {
                $this->apply($team, $bank['retail'], 'diterima', $this->lecturers['sari'], $topics, 'Tim tertarik pada analitik data penjualan ritel.');
            }
            $this->plot($team, 'penguji', $this->lecturers['fajar']);
            if (! $team->logbooks()->exists()) {
                $this->logbooks($team, 4, 3, 0, $this->lecturers['sari'], $members->first());
            }
            if (! $team->documents()->exists()) {
                $this->document($team, 'proposal', $members->first(), 1, 'berhasil', 'ditinjau', null);
            }
            LecturerProfile::grant($this->lecturers['sari']->id, 'pembimbing');
            LecturerProfile::grant($this->lecturers['fajar']->id, 'penguji');
        }
    }

    /** @return list<string> */
    private function demoTeamNames(): array
    {
        return ['Tim Nusantara', 'Tim Cakrawala', 'Tim Harmoni', 'Tim Lentera', 'Tim Pelangi', 'Tim Samudera', 'Tim Bahari', 'Tim Gemilang', 'Tim Rinjani', 'Tim Kirana',
            'Tim Garuda', 'Tim Mahakam', 'Tim Kapuas'];
    }

    // ------------------------------------------------------------------ lain-lain

    private function finalSupportFiles(): void
    {
        foreach ([
            ['Template Proposal Capstone', 'Template', ['mahasiswa'], 'template-proposal.pdf'],
            ['Pedoman Penilaian Sidang untuk Dosen', 'Pedoman', ['dosen'], 'pedoman-penilaian.pdf'],
            ['Format Logbook Bimbingan', 'Template', ['dosen', 'mahasiswa'], 'format-logbook.pdf'],
        ] as [$title, $category, $visible, $file]) {
            $path = $this->pdf("support-files/demo-final-{$file}", $title);
            SupportFile::create(['title' => $title, 'category' => $category, 'visible_to' => $visible, 'description' => 'Berkas contoh untuk demo.',
                'path' => $path, 'original_name' => $file, 'mime' => 'application/pdf', 'size' => Storage::disk('local')->size($path), 'uploaded_by' => $this->prodiAdmin->id]);
        }
    }

    /** Riwayat reminder manual & otomatis (terkirim dan gagal) untuk halaman Reminder & Monitoring penilaian. */
    private function finalReminders(): void
    {
        $rows = [
            ['ratna', 'manual', 'email', 'dosen@gmail.com', 'terkirim', null, 3, 'sidang_pembimbing'],
            ['dewi', 'manual', 'whatsapp', '', 'gagal', 'Nomor WhatsApp dosen kosong.', 3, 'sidang_pembimbing'],
            ['rina', 'otomatis', 'email', 'rina@'.self::DOMAIN, 'terkirim', null, 1, 'laporan_progress'],
            ['budi', 'otomatis', 'email', 'budi@'.self::DOMAIN, 'gagal', 'SMTP: alamat tujuan tidak dapat dihubungi.', 1, 'sidang_penguji'],
            ['andi', 'otomatis', 'email', 'andi@'.self::DOMAIN, 'terkirim', null, 2, 'sidang_penguji'],
        ];
        foreach ($rows as $i => [$key, $trigger, $channel, $recipient, $status, $error, $days, $component]) {
            ReminderDispatch::create([
                'period_id' => $this->period->id, 'dedupe_key' => 'demo-final-'.$i.'-'.Str::random(8), 'job_type' => 'penilaian', 'job_ref' => $component,
                'lecturer_id' => $this->lecturers[$key]->id, 'trigger' => $trigger, 'channel' => $channel, 'recipient' => $recipient,
                'payload' => ['message' => 'Pengingat penilaian Capstone (contoh data demo).'], 'status' => $status, 'attempts' => 1,
                'last_error' => $error, 'deadline_at' => now()->addDays(10), 'sent_at' => $status === 'terkirim' ? now()->subDays($days) : null,
                'created_by' => $trigger === 'manual' ? $this->prodiAdmin->id : null, 'created_at' => now()->subDays($days),
            ]);
        }
    }

    /** Notifikasi di lonceng akun demo dosen, admin prodi & admin fakultas (mahasiswa sudah mendapat notifikasi registrasi diterima). */
    private function finalNotifications(): void
    {
        $notices = [
            [$this->lecturers['ratna'], 'Pelamar topik baru', 'Tim Samudera melamar topik "Platform pelaporan keuangan UMKM yang terhubung dengan sistem kasir".', route('dosen.applications.index')],
            [$this->lecturers['ratna'], 'Log bimbingan menunggu persetujuan', 'Tim Nusantara dan Tim Harmoni mengirim log bimbingan baru.', route('dosen.logbooks.index')],
            [$this->lecturers['ratna'], 'Undangan pengusul bersama', 'Dr. Andi Wijaya mengajak Anda menjadi pengusul topik "Aplikasi pemantauan konsumsi energi gedung kampus berbasis IoT".', route('dosen.dashboard')],
            [$this->prodiAdmin, 'Registrasi tim baru', 'Tim Bahari dan Tim Gemilang menunggu persetujuan registrasi.', route('admin.teams.index')],
            [$this->prodiAdmin, 'Topik menunggu approval', 'Topik mandiri Tim Pelangi dan topik dosen Dr. Andi Wijaya menunggu persetujuan.', route('admin.topics.index')],
            [$this->admin, 'Periode berjalan', 'Periode '.$this->period->name.' sedang berjalan di minggu ke-'.(int) ($this->start->diffInWeeks(now()) + 1).'.', route('admin.periods.index')],
            [$this->admin, 'Admin prodi masuk', $this->prodiAdmin->name.' baru saja masuk dan meninjau registrasi tim.', route('admin.periods.index')],
            [$this->prodiAdmin, 'Sinkronisasi Google Drive gagal', 'Laporan progress Tim Lentera gagal disinkronkan ke Google Drive.', route('admin.logs.index')],
        ];
        $l = $this->lecturers;
        $s = $this->students;
        $notices = array_merge($notices, [
            [$l['andi'], 'Log bimbingan menunggu persetujuan', 'Tim Garuda mengirim 2 log bimbingan baru.', route('dosen.logbooks.index')],
            [$l['andi'], 'Plotting dosen', 'Anda diplot sebagai penguji Tim Lentera.', route('dosen.dashboard')],
            [$l['rina'], 'Plotting dosen', 'Anda diplot sebagai penguji Tim Garuda.', route('dosen.dashboard')],
            [$l['rina'], 'Penyesuaian nilai tersimpan', 'Penyesuaian nilai Farhan Akbar (Tim Cakrawala) tersimpan.', route('dosen.assessments.index')],
            [$l['budi'], 'Topik diterima', 'Topik "Kerangka tata kelola data induk untuk integrasi sistem layanan kampus" diterima admin prodi.', route('dosen.dashboard')],
            [$l['budi'], 'Topik ditolak', 'Topik "Kajian tata kelola blockchain untuk arsip digital" ditolak. Lihat catatan admin.', route('dosen.dashboard')],
            [$l['dewi'], 'Log bimbingan menunggu persetujuan', 'Tim Mahakam mengirim log bimbingan baru.', route('dosen.logbooks.index')],
            [$l['dewi'], 'Plotting dosen', 'Anda diplot sebagai pembimbing Tim Mahakam.', route('dosen.dashboard')],
            [$l['fajar'], 'Plotting dosen', 'Anda diplot sebagai pembimbing Tim Kapuas.', route('dosen.dashboard')],
            [$l['fajar'], 'Dokumen baru', 'Tim Kapuas mengunggah proposal.', route('dosen.dashboard')],
            [$l['sari'], 'Topik diterima', 'Topik "Sistem rekomendasi stok toko ritel berbasis data penjualan harian" diterima admin prodi.', route('dosen.dashboard')],
            [$l['sari'], 'Plotting dosen', 'Anda diplot sebagai penguji Tim Mahakam.', route('dosen.dashboard')],
        ]);
        foreach (['s17', 's18', 's19', 's20', 's21'] as $key) {
            $notices[] = [$s[$key], 'Registrasi tim terkirim', 'Registrasi tim Anda sudah diajukan dan menunggu persetujuan admin prodi.', route('mahasiswa.dashboard')];
        }
        $notices[] = [$s['s22'], 'Undangan anggota terkirim', 'Undangan untuk Wulan Sari sudah dikirim. Registrasi dapat diajukan setelah anggota menerima undangan.', route('mahasiswa.dashboard')];
        $notices[] = [$s['s23'], 'Undangan tim', 'Vino Saputra mengundang Anda bergabung ke Tim Kirana.', route('mahasiswa.dashboard')];
        foreach (['s27', 's28'] as $key) {
            $notices[] = [$s[$key], 'Registrasi tim dibuka', 'Registrasi tim Capstone dibuka. Bentuk tim dan daftarkan melalui menu Tim Saya.', route('mahasiswa.dashboard')];
        }
        foreach ($notices as [$user, $title, $body, $url]) {
            $user->notify(new SystemNotice($title, $body, $url));
        }
    }

    /** Daftar akun demo untuk dicetak setelah seeding. */
    public static function accounts(): Collection
    {
        return User::query()->where(fn ($q) => $q->where('email', 'like', '%@'.self::DOMAIN)
            ->orWhereIn('email', collect(config('capstone.demo_accounts'))->flatten()))
            ->orderByRaw("case role when 'admin' then 0 when 'admin_prodi' then 1 when 'dosen' then 2 else 3 end")->orderBy('email')
            ->get(['name', 'email', 'role', 'last_login_at']);
    }
}
