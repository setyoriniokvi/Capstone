# Capstone — Fakultas Rekayasa Industri, Telkom University

Aplikasi web untuk mengelola siklus mata kuliah Capstone Design & Project selama 16 minggu: registrasi tim, topik, plotting dosen, bimbingan, dokumen milestone, penilaian berbasis rubrik, peer review, sampai rekap nilai akhir. Ada empat peran: **Admin Fakultas**, **Admin Prodi**, **Mahasiswa**, dan **Dosen**.

```
Capstone/
├── capstone-app/                 Aplikasi Laravel 12 (PHP 8.2+, Blade, Tailwind, Alpine)
├── n8n/
│   └── capstone-reminder-workflow.json   Workflow n8n siap impor (pengingat email & WhatsApp)
├── .claude/skills/hallmark/      Skill desain anti "AI slop" (Nutlope/hallmark)
└── (dokumen referensi: FR, PRD, BPMN, flowchart, logo, rubrik)
```

## Menjalankan secara lokal

```bash
cd capstone-app
composer install
npm install && npm run build
cp .env.example .env
php artisan key:generate
```

Untuk mencoba cepat tanpa MySQL, ubah `.env`:

```dotenv
DB_CONNECTION=sqlite        # lalu: touch database/database.sqlite
APP_ENV=local
DEV_LOGIN=true              # menampilkan daftar akun demo di bawah form login
MAIL_MAILER=log             # bawaan: email (keputusan registrasi, tautan atur password) ditulis ke storage/logs/laravel.log
```

```bash
php artisan migrate --seed                      # master data: prodi, 8 CLO, rubrik lisan
php artisan db:seed --class=DemoSeeder          # opsional: data contoh untuk mencoba alur
php artisan serve                               # http://127.0.0.1:8000
php artisan queue:work                          # wajib bila sinkronisasi Google Drive aktif
php artisan schedule:work                       # notifikasi deadline mahasiswa (tiap jam)
php artisan test                                # 59 test fitur & alur
```

## Setelah `git pull`

Hasil build tampilan (`public/build`) tidak disimpan di git, jadi setiap selesai pull jalankan dari folder `capstone-app`:

```bash
composer install        # bila ada package PHP baru
npm install             # bila ada package JS baru
php artisan migrate     # bila ada migration baru
npm run build           # wajib: bangun ulang CSS, JS, dan gambar
```

Bila `php artisan migrate` gagal pada database lama yang hanya berisi data demo, buat ulang databasenya (**semua data terhapus**):

```bash
php artisan migrate:fresh --seed
php artisan db:seed --class=DemoSeeder
```

Untuk memakai data yang sama dengan laptop utama, salin snapshot database (dengan `DB_CONNECTION=sqlite` dan `DB_DATABASE=capstone_apps`). Database lokal di laptop tersebut akan **tertimpa**:

```bash
cd capstone-app
cp database/capstone_apps.snapshot capstone_apps
php artisan migrate
```

Snapshot tidak berisi cache, sesi login, dan token Google Drive, jadi akun Google perlu dihubungkan ulang di menu Sinkronisasi Dokumen.

Selama mengembangkan tampilan, `npm run dev` lebih praktis karena perubahan langsung terlihat tanpa build ulang. Jangan mengedit file di `public/build` — isinya ditimpa setiap build; yang diedit selalu `resources/`.

### Letak gambar

| Folder | Isi | Cara memakai |
| --- | --- | --- |
| `resources/images/` | Semua gambar aplikasi (logo, foto login) | Blade: `{{ Vite::asset('resources/images/nama.png') }}` · CSS: `url('../images/nama.jpg')` |
| `public/icons/` | Ikon browser (favicon, apple-touch-icon) — URL-nya harus tetap | `{{ asset('icons/favicon.png') }}` |

Gambar di `resources/images` diberi nama ber-hash saat build, sehingga browser otomatis memuat versi terbaru bila gambar diganti.

Akun demo (password semua akun `password`, daftarnya tampil di bawah form login bila `DEV_LOGIN=true`): `admin@gmail.com` (admin fakultas), `adminprodi@gmail.com` (admin prodi periode demo), `mahasiswa@gmail.com`, `dosen@gmail.com`. Data demo lain memakai `mahasiswa2`–`mahasiswa14@gmail.com` dan `dosen2`–`dosen5@gmail.com`. Semua nama dan email pada `DemoSeeder` adalah contoh, bukan data resmi.

Ada dua peran admin:
- **Admin fakultas** mengelola semua periode (Kelola Periode). Admin fakultas juga mengatur akun admin prodi lewat kartu *Akun admin prodi* di pengaturan periode.
- **Admin prodi** punya satu akun per periode. Saat masuk, admin prodi langsung berada di Dashboard Periode miliknya. Jika email yang sama dipakai di beberapa periode, itu satu akun dan bisa berganti periode lewat menu periode di sidebar.

Semua akun bisa masuk dari beberapa perangkat sekaligus.

Data master dimiliki tiap periode, jadi perubahan di satu periode tidak memengaruhi periode lain. Data master ini mencakup:
- bentuk penilaian, CLO, indikator, dan rubrik
- reminder
- instruksi dan kata kunci topik
- file pendukung
- log master data
- daftar dosen dan mahasiswa
- koneksi Google Drive (OAuth)

Periode baru menyalin data master dari periode lain atau dari data bawaan.

Beberapa periode boleh aktif bersamaan, sehingga tiap prodi bisa berjalan paralel:
- **Dosen dan mahasiswa** yang terdaftar di beberapa periode aktif mendapat menu ganti periode di sidebar. Pilihannya disimpan per sesi, jadi tiap perangkat bisa membuka periode berbeda.
- **Registrasi tim** meminta pendaftar memilih periode/prodi bila ada lebih dari satu periode aktif.
- **Reminder dan notifikasi deadline** berjalan untuk setiap periode aktif.
- **Profil dosen dibuat per periode:** kode dosen, NIP, peminatan, hak Pembimbing/Penguji, dan nomor WhatsApp. Email, nama, dan password tetap satu akun.

## Konfigurasi produksi

Langkah pemasangan, update, rollback, backup, cron, dan daftar periksa go-live di Hostinger ada di [DEPLOY-HOSTINGER.md](DEPLOY-HOSTINGER.md). Template `.env` production: [`capstone-app/.env.production.example`](capstone-app/.env.production.example).

| Kebutuhan | Variabel `.env` | Catatan |
| --- | --- | --- |
| Database (PRD §3.1) | `DB_CONNECTION=mysql`, `DB_*` | MySQL/MariaDB 8 |
| Login (F1) | `DEV_LOGIN=false` | Login email + password. Password awal akun impor: mahasiswa = NIM, dosen = `LECTURER_DEFAULT_PASSWORD` (bawaan `12345678`); dosen menggantinya sendiri lewat menu profil → Ganti Password, admin juga dapat menggantinya di form edit. `DEV_LOGIN=false` menyembunyikan daftar akun demo |
| Google Drive (F33–F41) — service account | `GOOGLE_DRIVE_ENABLED=true`, `GOOGLE_DRIVE_AUTH=service_account`, `GOOGLE_DRIVE_CREDENTIALS` | Service account JSON. Folder tujuan sebaiknya di **Shared Drive** yang dibagikan ke email service account. ID folder Drive diatur per milestone di menu Periode |
| Google Drive (F33–F41) — OAuth | `GOOGLE_DRIVE_ENABLED=true`, `GOOGLE_DRIVE_AUTH=oauth`, `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_REDIRECT_URI` (opsional) | OAuth client ID tipe *Web application*; Authorized redirect URI = `{APP_URL}/admin/google-drive/callback`. Admin lalu klik **Hubungkan akun Google** di menu Sinkronisasi Dokumen, satu kali per periode. Token tersimpan terenkripsi per periode di `storage/app/private` (tidak masuk git) |
| Email (F21) | `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Mengirim keputusan registrasi tim dan tautan atur password ke anggota. Tanpa SMTP (`MAIL_MAILER=log`) email hanya ditulis ke `storage/logs/laravel.log` |
| WhatsApp pengingat dosen (F49–F57) | `REMINDER_SENDER=app`, `FONNTE_TOKEN` | Aplikasi mengirim sendiri: WhatsApp lewat Fonnte (token perangkat dari dashboard Fonnte → Device), email lewat SMTP. Jalankan scheduler (`php artisan schedule:work` saat lokal); uji di Admin → Notifikasi Otomatis → *Kirim pesan uji* |
| n8n (F49–F57, alternatif) | `REMINDER_SENDER=n8n`, `AUTOMATION_TOKEN`, `N8N_REMINDER_WEBHOOK_URL` | Token acak panjang; URL webhook diambil dari node *Pemicu manual* |

Akun dosen dan admin dibuat lewat impor / ditambah admin. Mahasiswa dapat mendaftar sendiri di `/registrasi`: ketua membuat akunnya sekaligus mendaftarkan tim; anggota lain mengatur password lewat tautan di email keputusan admin. Peran dibaca dari data akun.

## Workflow n8n

1. Di n8n: **Workflows → Import from File** → pilih `n8n/capstone-reminder-workflow.json`.
2. Ikuti catatan di kanvas: ubah `base_url`, buat kredensial `Capstone Automation Token` (Header Auth, `X-Automation-Token`), `Fonnte Token` (Header Auth, `Authorization`), dan `SMTP Capstone`.
3. Aktifkan workflow. Ia berjalan tiap jam dan juga dipicu langsung saat admin menekan "Kirim reminder".

Alurnya: n8n memanggil `POST /api/automation/reminders/claim` → backend mengembalikan pesan yang jatuh tempo (sudah dicek ulang apakah pekerjaannya masih belum selesai, dan sudah dicegah duplikatnya) → n8n mengirim email atau WhatsApp → n8n melaporkan hasil ke `POST /api/automation/reminders/{id}/report`. Pengiriman yang gagal dicoba ulang otomatis hingga `REMINDER_MAX_ATTEMPTS`, dan admin bisa mengirim ulang dari menu **Notifikasi Otomatis**.

## Peta Functional Requirement

| FR | Lokasi di aplikasi |
| --- | --- |
| F1 | Login email + password, pengalihan ke dashboard sesuai peran |
| F2 | Admin → Periode & Timeline (milestone, deadline, jendela penilaian, folder Google Drive Database) |
| F3, F4 | Admin → Dosen / Mahasiswa / Registrasi Tim, termasuk impor Excel/CSV dengan pratinjau per baris |
| F5, F6 | Admin → Aturan Registrasi; screening otomatis (flag + skor) di detail tim |
| F7, F8 | Admin → Approval Topik (cek kata kunci terlarang), Rekap Topik Final |
| F9, F10 | Admin → Kuota Dosen (minimum & maksimum per peran, cakupan global / dosen kelas / dosen tertentu; maksimum 0 = tidak menerima tim). Hak akses Dosen Kelas dapat dicentang di Data Dosen atau diimpor (kolom kode_dosen + hak_akses), Plotting Dosen dengan sisa kuota (dari maksimum) dan flag OVER/UNDER |
| F11, F12 | Admin → Progres Tim, Penilaian & Reminder |
| F13–F16 | Admin → Master Penilaian (CLO, indikator, rubrik dokumen, rubrik lisan) |
| F17, F20, F45 | File Pendukung |
| F18 | Rekap Nilai (admin & dosen), ekspor XLSX satu baris per mahasiswa, penuh atau parsial |
| F19, F21–F30 | Menu mahasiswa: dashboard, tim, topik, bank topik, dokumen, log bimbingan, peer review, hasil, QR |
| F31, F32, F58–F61 | `/q/{token}`: validasi QR di backend, wajib login, hanya untuk dosen tim dan tahap aktif |
| F33–F41 | Unggah dokumen → sinkronisasi Drive di antrean, revisi memperbarui file yang sama, Trash/permanen, log & retry |
| F42–F47 | Menu dosen: topik, tim pelamar, detail tim, approval bimbingan, penilaian berbasis rubrik |
| F48 | Notifikasi dalam aplikasi + `capstone:notify-deadlines` |
| F49–F57 | `ReminderService` + API automation + workflow n8n |

## Keputusan yang diambil saat dokumen berbeda

Functional Requirement dijadikan acuan utama, sesuai arahan.

- **Login**: email + password dari akun yang diimpor / ditambah admin. Daftar akun demo di halaman login hanya tampil bila `DEV_LOGIN=true`.
- **Admin**: satu peran Admin dengan filter prodi (sesuai pilihan Anda).
- **Pameran dinilai penguji**: mengikuti F47. PRD dan BPMN menyebut pembimbing atau pihak eksternal.
- **Bentuk penilaian** mengikuti F13 (Proposal, Laporan Progress, Sidang Pembimbing, Sidang Penguji, Peer Review, Pameran). Bobot "Laporan Akhir + Presentasi Akhir" dari tabel PRD digabung ke Sidang.
- **Skala skor** mengikuti F15 (5 = 95 … 0 = 0), bukan skala 50–95 di PRD.
- **Screening** memberi flag dan skor, lalu admin yang memutuskan (F6). Sistem hanya memblokir hal yang jelas: jumlah anggota, undangan yang belum dijawab, dan lampiran yang belum lengkap.
- **Akses dokumen**: mahasiswa hanya bisa membuka dokumen yang ia unggah sendiri (F36). Rekan satu tim hanya melihat bahwa dokumen sudah dikumpulkan.
- **Gate**: unggah dokumen dibuka setelah topik final ada. Materi presentasi dan penilaian sidang menunggu minimal 8 log bimbingan disetujui. Nilai akhir terbuka setelah peer review diisi.
- **Rubrik Level AI** belum dipakai (sesuai pilihan Anda).

## Perlu konfirmasi

1. **Skala grade** (A, AB, B, …) tidak tercantum di dokumen. Nilai sementara ada di `config/capstone.php → grade_scale`.
2. **Template iGadis** tidak dilampirkan. Ekspor memakai kolom dari dokumen Alur §6.6 (NIM, Nama, Kode Kelompok, Prodi, CLO1–CLO8, Total, Grade).
3. **Master penilaian** (CLO, indikator, rubrik dokumen, rubrik lisan) diambil dari `Rubrik Capstone Design Project.xlsx` lewat `database/seeders/data/rubrik-capstone.php`. Perubahan berikutnya dilakukan lewat menu Master Penilaian.
4. **Mata kuliah prasyarat** per prodi belum disebutkan. Demo memakai "KP — Kerja Praktek (contoh)".
