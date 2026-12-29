# Sicapsi — panduan pengembang

Aplikasi Capstone Design & Project (Laravel 12, Blade, Tailwind 3, Alpine CSP). Cara memasang, konfigurasi `.env`, dan peta
Functional Requirement ada di [`../README.md`](../README.md); pemasangan di server ada di [`../DEPLOY-HOSTINGER.md`](../DEPLOY-HOSTINGER.md).

## Alur satu permintaan

```
routes/web.php → Middleware → Controller → Service → Model → Database
                                  └→ View (Blade) → komponen Alpine
```

Arah ketergantungan hanya ke kanan: service tidak memanggil controller, dan controller tidak memanggil controller lain.
Bila dua halaman butuh logika yang sama, pindahkan logikanya ke service.

## Isi folder `app/`

| Folder | Isi | Aturan |
| --- | --- | --- |
| `Http/Controllers/{Admin,Lecturer,Student,Auth,Api}` | Satu controller per menu, dikelompokkan per peran | Validasi, panggil service, kembalikan view. Perhitungan tidak ditulis di sini |
| `Http/Middleware` | Peran (`role`), periode admin (`admin.period`), konteks periode, header keamanan, token API | |
| `Http/Validation` | Aturan validasi yang dipakai lebih dari satu formulir | |
| `Services` | Aturan bisnis | Tidak memanggil controller atau view. Hanya `LoginVerification` dan `TeamRegistration` yang membaca `Request` |
| `Models` | Tabel, relasi, scope, dan pertanyaan sederhana tentang satu baris | Tidak memanggil service |
| `Support` | Fungsi bantu lintas fitur (format, urutan tabel, konteks periode, menu) | |
| `Events`, `Observers`, `Jobs`, `Notifications` | Reaksi terhadap perubahan data, pekerjaan antrean, email & notifikasi | Didaftarkan di `AppServiceProvider` |

## Letak logika utama

| Topik | File |
| --- | --- |
| Hak akses tiap halaman | grup middleware di `routes/web.php` |
| Menu samping per peran | `Support/Navigation.php` |
| Registrasi tim dan screening | `Services/TeamRegistration.php`, `ScreeningService.php` |
| Topik dan lamaran topik | `Services/TopicService.php` |
| Plotting dan beban dosen | `Services/LecturerPlotting.php`, `LoadBalanceService.php` |
| Unggah dokumen → Google Drive | `Services/DocumentService.php` → `Jobs/SyncDocumentVersion.php` → `Services/DocumentDriveSync.php` → `Services/Drive/` |
| Menyimpan penilaian dosen | `Services/AssessmentRecorder.php` |
| Menghitung nilai | `Services/ScoreCalculator.php` (satu-satunya tempat rumus nilai) |
| Raw data, rekap, ekspor iGadis | `Services/RawScoreSheet.php`, `RecapExporter.php` |
| Progres tim (kartu "Lihat detail") | `Services/TeamProgress.php` |
| Pengingat dosen | `Services/Reminders/`: `PendingWork` (siapa yang belum) → `ReminderQueue` (antrekan) → `ReminderSender` (kirim) |
| Notifikasi deadline mahasiswa | `Services/DeadlineNotifier.php` |
| Data periode baru | `Services/PeriodSetup.php`, `PeriodMasterData.php` |
| Master Data dan log perubahan | `Services/MasterData/` |
| Perintah terjadwal | `routes/console.php` |

## Data per periode

Setiap periode punya data master sendiri (CLO, indikator, rubrik, reminder, dan lainnya).

- Model yang memakai `Models/Concerns/BelongsToPeriod` otomatis disaring ke periode yang sedang dibuka. `where('period_id', …)` tidak perlu ditulis untuk model itu.
- `Support/PeriodContext` menentukan periode yang dibuka: admin memakai periode di Dashboard Periode, dosen dan mahasiswa memakai periode aktif.
- Untuk memproses periode lain, pakai `PeriodContext::using()`.
- Saat periode berganti, event `PeriodContextChanged` membuat `Support/ScoringConfig` memuat ulang bentuk penilaian dan rubrik peer review.

`Period` dan `PeriodContext` saling mengenal, begitu juga relasi antarmodel (misalnya `Team` ↔ `Topic`). Itu relasi dua arah biasa di Eloquent.
Ketergantungan melingkar antar service atau antar controller tidak diperbolehkan.

Kredensial WhatsApp, email, dan Google Drive berlaku untuk semua periode (`Models/IntegrationSetting`), dan hanya diatur admin fakultas.

## Tampilan

| Folder | Isi |
| --- | --- |
| `resources/views/{admin,dosen,mahasiswa,auth}` | Halaman per peran. File berawalan `_` adalah potongan halaman |
| `resources/views/shared` | Potongan yang dipakai lebih dari satu peran |
| `resources/views/components` | Komponen `<x-…>`: tabel, modal, kartu, pager |
| `lang/id` | Pesan validasi bahasa Indonesia dan nama isian yang tampil di pesan |
| `resources/css` | `tokens.css` (warna, ukuran) dan `app.css` |
| `resources/js` | `app.js` hanya mengimpor modul: `layout/`, `components/`, `tables/`, `pages/`, `support/` |

Build Alpine yang dipakai (CSP) tidak menjalankan ekspresi bebas di Blade. Perilaku baru ditulis sebagai `Alpine.data('nama', …)` di modul
yang sesuai, lalu dipanggil dengan `x-data="nama"`. Modul baru didaftarkan di `resources/js/app.js`.

## Menambah fitur

1. Tambah route di grup peran yang sesuai di `routes/web.php`.
2. Tulis controller yang tipis. Taruh aturan bisnisnya di `Services`.
3. Muat relasi dengan `with()` sebelum perulangan, supaya jumlah query tidak bertambah mengikuti jumlah baris.
4. Buat tampilannya dari komponen yang sudah ada, lalu tambahkan menunya di `Support/Navigation.php`.
5. Tulis test di `tests/Feature`. Turunkan dari `Tests\DemoTestCase` bila butuh data contoh.

## Sebelum menyimpan perubahan

```bash
vendor/bin/pint        # rapikan gaya penulisan PHP
php artisan test       # seluruh test
npm run build          # bila mengubah resources/css, resources/js, atau kelas Tailwind
```
