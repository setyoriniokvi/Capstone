<?php

/*
| Konstanta domain Capstone. Setiap nilai di file ini bersumber dari dokumen
| referensi (FR, PRD, Alur Capstone Project Apps). Nilai yang tidak tertulis di
| dokumen ditandai "PERLU KONFIRMASI" dan dapat diubah tanpa menyentuh kode.
*/

return [

    // F13 — bentuk penilaian bawaan. "role" = siapa yang mengisi (F47). Sejak bentuk penilaian dapat ditambah admin,
    // daftar ini hanya mengisi awal tabel assessment_components; daftar aktif dibaca dari config('capstone.components')
    // yang dimuat AssessmentComponent::syncConfig() (berisi juga "roles" — penilai, boleh pembimbing & penguji).
    'default_components' => [
        // document_types: jenis dokumen milestone yang dinilai (tombol Nilai di Deliverable); diatur admin per periode
        'proposal' => ['label' => 'Proposal', 'role' => 'pembimbing', 'document_types' => ['proposal']],
        'laporan_progress' => ['label' => 'Laporan Progress', 'role' => 'pembimbing', 'document_types' => ['laporan_progress']],
        'sidang_pembimbing' => ['label' => 'Sidang Capstone (Pembimbing)', 'role' => 'pembimbing', 'document_types' => ['laporan_akhir', 'materi_presentasi']],
        'sidang_penguji' => ['label' => 'Sidang Capstone (Penguji)', 'role' => 'penguji', 'document_types' => ['laporan_akhir', 'materi_presentasi']],
        // Urutan mengikuti template iGadis: … · Peer Review · Pameran
        'peer_review' => ['label' => 'Peer Review', 'role' => 'mahasiswa'],
        // F47: "sebagai penguji, dosen menilai laporan akhir, presentasi akhir, dan pameran"
        'pameran' => ['label' => 'Pameran', 'role' => 'penguji', 'document_types' => ['poster']],
    ],

    // F14 — skema penilaian indikator. "oral" = memakai Faktor Lisan (F16). Tanpa observasi (tidak dipakai di Capstone).
    'schemes' => [
        'dokumen' => ['label' => 'Dokumen', 'oral' => false],
        'lisan' => ['label' => 'Lisan', 'oral' => true],
        'dokumen_lisan' => ['label' => 'Dokumen + Lisan', 'oral' => true],
        'peer' => ['label' => 'Peer Review', 'oral' => false],
    ],

    // F15 — tingkat skor rubrik dokumen
    'score_levels' => [
        5 => ['label' => 'Sangat Baik', 'value' => 95],
        4 => ['label' => 'Baik', 'value' => 80],
        3 => ['label' => 'Cukup', 'value' => 70],
        2 => ['label' => 'Kurang', 'value' => 50],
        1 => ['label' => 'Sangat Kurang', 'value' => 40],
        0 => ['label' => 'Tidak Mengumpulkan', 'value' => 0],
    ],

    // F28 / Alur §3.9 — 6 aspek kerja tim, tiap aspek dinilai 0 / 50 / 65 / 75 / 90
    'peer_aspects' => [
        'komunikasi' => 'Kemampuan Komunikasi dan Memfasilitasi Tim',
        'koordinasi' => 'Kemampuan Merencanakan, Mengorganisasikan dan Melakukan Koordinasi',
        'keputusan' => 'Kemampuan Pengambilan Keputusan dan Penyelesaian Konflik',
        'interpersonal' => 'Kemampuan Interpersonal dan Kolaboratif',
        'kepemimpinan' => 'Kemampuan Kepemimpinan dan Pemantauan Kinerja',
        'kontribusi' => 'Kontribusi Kinerja',
    ],

    // PRD §4.2 documents.doc_type
    'document_types' => [
        'proposal' => 'Proposal',
        'laporan_progress' => 'Laporan Progress',
        'laporan_akhir' => 'Laporan Akhir',
        'materi_presentasi' => 'Materi Presentasi',
        'poster' => 'Poster',
        'lainnya' => 'Lainnya',
    ],

    // Jenis milestone: "dokumen" masuk ke pengumpulan (submission) mahasiswa; "lainnya" hanya tampil di dashboard & timeline.
    'milestone_categories' => [
        'dokumen' => 'Dokumen',
        'lainnya' => 'Lainnya',
    ],

    'milestone_kinds' => [
        'registrasi_tim' => 'Registrasi Tim',
        'pengajuan_topik' => 'Pengajuan Topik Mandiri',
        'apply_topik_dosen' => 'Apply Topik Dosen',
        'dokumen' => 'Pengumpulan Dokumen',
        'bimbingan' => 'Bimbingan',
        'sidang' => 'Sidang Capstone',
        'pameran' => 'Pameran',
        'peer_review' => 'Peer Review',
        'lainnya' => 'Lainnya',
    ],

    // F21 — ukuran tim
    'team_size' => ['min' => 2, 'max' => 3],

    // F21 — pilihan indeks nilai mata kuliah prasyarat pada formulir registrasi (dropdown, bukan isian teks)
    'course_grades' => ['A', 'AB', 'B', 'BC', 'C', 'D', 'E', 'Belum Lulus'],

    // PERLU KONFIRMASI — indeks yang dianggap lulus prasyarat; E dan "Belum Lulus" tidak lulus.
    'passing_grades' => ['A', 'AB', 'B', 'BC', 'C', 'D'],

    // F27 — minimal sesi bimbingan disetujui sebagai syarat presentasi akhir (nilai awal; diatur per periode di "Aturan tambahan")
    'min_approved_logbooks' => 8,

    // F19 — deadline dalam N hari ditandai "segera" di dashboard mahasiswa
    'dashboard_soon_days' => 7,

    // F19 — tahap pada timeline dashboard mahasiswa. Setiap tahap merangkum milestone menurut
    // kind atau "dokumen:<document_type>". Milestone yang tidak disebut (mis. bimbingan) tidak tampil.
    'dashboard_stages' => [
        'Registrasi Tim' => ['registrasi_tim'],
        'Penentuan Topik' => ['pengajuan_topik', 'apply_topik_dosen'],
        'Proposal' => ['dokumen:proposal'],
        'Laporan Progress' => ['dokumen:laporan_progress'],
        'Laporan Akhir' => ['dokumen:laporan_akhir', 'dokumen:materi_presentasi', 'sidang'],
        'Pameran' => ['dokumen:poster', 'pameran', 'peer_review'],
    ],

    // Pilihan tipe file yang dapat diizinkan admin per milestone dokumen (ekstensi => label)
    'document_file_types' => [
        'pdf' => 'PDF', 'docx' => 'DOCX', 'pptx' => 'PPTX', 'xlsx' => 'XLSX', 'jpg' => 'JPG', 'png' => 'PNG',
    ],

    // NFR — tipe file unggahan (document_mimes = bawaan milestone yang belum diatur admin)
    'upload' => [
        'document_mimes' => ['pdf', 'docx', 'pptx', 'jpg'],
        'document_max_kb' => 10240,
        'attachment_mimes' => ['pdf', 'jpg', 'jpeg', 'png'],
        'attachment_max_kb' => 10240,
    ],

    // F49 / F56 — jenis pekerjaan dosen yang dipantau
    'reminder_job_types' => [
        'penilaian' => 'Pengisian nilai',
        'approval_logbook' => 'Approval log bimbingan',
        'approval_pelamar' => 'Approval tim pelamar topik',
    ],

    // Indeks nilai Capstone dari Nilai Skor Mata Kuliah (NSM, 0–100). "above" = batas bawah EKSKLUSIF
    // (indeks berlaku bila NSM > above), diurutkan dari tertinggi; "point" = Nilai Angka Mutu (NAM).
    // PERLU KONFIRMASI — batas D (40 < NSM ≤ 50) dan E (NSM ≤ 40) tidak tercantum di ketentuan; mengikuti pedoman umum Telkom University.
    'grade_scale' => [
        ['grade' => 'A', 'above' => 85, 'point' => 4.0, 'label' => 'Istimewa'],
        ['grade' => 'AB', 'above' => 75, 'point' => 3.5, 'label' => 'Baik Sekali'],
        ['grade' => 'B', 'above' => 65, 'point' => 3.0, 'label' => 'Baik'],
        ['grade' => 'BC', 'above' => 60, 'point' => 2.5, 'label' => 'Cukup Baik'],
        ['grade' => 'C', 'above' => 50, 'point' => 2.0, 'label' => 'Cukup'],
        ['grade' => 'D', 'above' => 40, 'point' => 1.0, 'label' => 'Kurang'],
        ['grade' => 'E', 'above' => null, 'point' => 0.0, 'label' => 'Sangat Kurang'],
    ],

    'automation' => [
        // Pengirim pengingat dosen: "app" = aplikasi sendiri (WhatsApp lewat Fonnte, email lewat SMTP, dijadwalkan scheduler)
        // atau "n8n" = workflow n8n mengambil antrean lewat API. Pilih salah satu agar pesan tidak terkirim dua kali.
        'sender' => env('REMINDER_SENDER', 'app'),
        // Token yang wajib dikirim n8n pada header X-Automation-Token (F56)
        'token' => env('AUTOMATION_TOKEN'),
        'webhook_url' => env('N8N_REMINDER_WEBHOOK_URL'),
        'max_attempts' => (int) env('REMINDER_MAX_ATTEMPTS', 3),
    ],

    // F51 — WhatsApp lewat Fonnte: token perangkat dari dashboard Fonnte (menu Device)
    'fonnte' => [
        'token' => env('FONNTE_TOKEN'),
        'country_code' => env('FONNTE_COUNTRY_CODE', '62'),
    ],

    'drive' => [
        'enabled' => (bool) env('GOOGLE_DRIVE_ENABLED', false),
        // Hanya disalin sekali ke periode yang sudah ada (migrasi add_drive_auth_to_period_integrations); sesudahnya mode
        // OAuth / service account + file JSON diatur per periode di kartu Koneksi Google Drive (Sinkronisasi Dokumen).
        'auth' => env('GOOGLE_DRIVE_AUTH', 'service_account'),
        'credentials_path' => env('GOOGLE_DRIVE_CREDENTIALS'),
        'oauth' => [
            'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
            // Kosong = {APP_URL}/admin/google-drive/callback; harus sama persis dengan Authorized redirect URI di Google Cloud
            'redirect_uri' => env('GOOGLE_DRIVE_REDIRECT_URI'),
        ],
        'share_with_owner' => (bool) env('GOOGLE_DRIVE_SHARE_WITH_OWNER', true),
        'max_attempts' => (int) env('GOOGLE_DRIVE_MAX_ATTEMPTS', 3),
    ],

    // DATA DEMO — tampilkan daftar akun dummy di halaman login. Matikan (DEV_LOGIN=false) saat implementasi riil.
    'dev_login' => (bool) env('DEV_LOGIN', false),

    // Animasi bulatan hijau melayang di halaman login (nonaktif bawaan).
    'login_orbs' => (bool) env('LOGIN_ORBS', false),

    // Verifikasi dua langkah (kode OTP via email) untuk login dosen & mahasiswa; admin tanpa OTP.
    // Matikan hanya untuk pengembangan lokal (akun demo memakai alamat email yang bukan milik Anda).
    'login_otp' => (bool) env('LOGIN_OTP', true),
    // Opsional (mis. saat demo): hanya email di daftar ini (dipisah koma) yang wajib OTP; kosong = semua dosen & mahasiswa.
    'login_otp_only' => array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) env('LOGIN_OTP_ONLY', ''))))),

    // Hosting tanpa queue worker permanen (shared hosting, mis. Hostinger): cron "schedule:run" tiap menit juga
    // memproses antrean (sinkronisasi Google Drive). Biarkan false bila sudah ada worker (Supervisor / systemd).
    'queue_via_scheduler' => (bool) env('QUEUE_VIA_SCHEDULER', false),

    // Password awal akun dosen hasil impor; dosen menggantinya sendiri lewat menu profil → Ganti Password.
    'lecturer_default_password' => env('LECTURER_DEFAULT_PASSWORD', '12345678'),

    // DATA DEMO — akun dummy dari DemoSeeder, semuanya ber-password demo_password. Hapus saat implementasi riil.
    'demo_password' => 'password',
    'demo_accounts' => [
        'Admin Fakultas' => ['admin@gmail.com'],
        'Admin Prodi' => ['adminprodi@gmail.com'],
        'Mahasiswa' => ['mahasiswa@gmail.com'],
        'Dosen' => ['dosen@gmail.com'],
    ],
];
