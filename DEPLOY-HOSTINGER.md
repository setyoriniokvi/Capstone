# Deploy SICAPSI ke Hostinger

Panduan memasang dan memperbarui SICAPSI (`capstone-app`, Laravel 12) di Hostinger dengan MySQL. Diasumsikan paket Hostinger punya akses SSH (paket Business/Cloud). Tanpa SSH, langkah yang memakai terminal tidak bisa dijalankan.

## 1. Kebutuhan server

| Kebutuhan | Nilai |
| --- | --- |
| PHP | 8.2 atau lebih baru (hPanel → Advanced → PHP Configuration) |
| Ekstensi PHP | `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `zip`, `gd`, `intl`, `bcmath` |
| OPcache | Aktif (hPanel → PHP Configuration → PHP Options) |
| Database | MySQL / MariaDB, satu database + user khusus SICAPSI |
| HTTPS | Sertifikat SSL aktif untuk domain (hPanel → Security → SSL) |

Node.js tidak perlu ada di server: aset (CSS, JS, gambar, font) di-build di komputer lalu diunggah.

## 2. Struktur folder di server

Simpan aplikasi di **luar** `public_html`, lalu arahkan `public_html` ke folder `public` milik aplikasi. Dengan begitu `.env`, `storage`, dan kode tidak bisa dibuka lewat browser.

```
/home/<user>/domains/<domain>/
├── sicapsi/            ← isi folder capstone-app
└── public_html  →  sicapsi/public   (symlink)
```

```bash
cd ~/domains/<domain>
mv public_html public_html.bak        # simpan isi bawaan Hostinger
ln -s ~/domains/<domain>/sicapsi/public public_html
```

## 3. Pemasangan pertama

1. **Build aset di komputer** (folder `capstone-app`):
   ```bash
   npm ci && npm run build
   ```
2. **Unggah** folder `capstone-app` ke `~/domains/<domain>/sicapsi`, **tanpa**: `node_modules/`, `vendor/`, `.env`, `capstone_apps*` (database dev), `database/*.snapshot`, `storage/logs/*`. Folder `public/build/` wajib ikut terunggah.
3. **Pasang dependency PHP** di server:
   ```bash
   cd ~/domains/<domain>/sicapsi
   composer install --no-dev --optimize-autoloader
   ```
4. **Buat `.env`** dari template, lalu isi nilai bertanda `<...>`:
   ```bash
   cp .env.production.example .env
   php artisan key:generate
   ```
   Simpan salinan `APP_KEY` di tempat aman (password manager). Kalau kunci ini hilang, token Google Drive dan data terenkripsi tidak bisa dibaca lagi.
5. **Hak akses folder:** hanya `storage/` dan `bootstrap/cache/` yang perlu bisa ditulis.
   ```bash
   chmod -R 775 storage bootstrap/cache
   chmod 640 .env
   ```
6. **Database & data awal:**
   ```bash
   php artisan migrate --force
   php artisan db:seed --force          # data master (prodi, CLO, indikator, rubrik)
   ```
   Jangan jalankan `DemoSeeder` atau `ShowcaseSeeder` di production. Keduanya membuat akun demo ber-password `password`.
7. **Akun admin fakultas pertama:**
   ```bash
   php artisan tinker --execute "App\Models\User::create(['name' => 'Admin Fakultas', 'email' => '<email-admin>', 'role' => 'admin', 'password' => '<password-kuat>', 'is_active' => true]);"
   ```
8. **Cache production:**
   ```bash
   php artisan optimize
   ```
9. **Cron** (hPanel → Advanced → Cron Jobs → *Custom*, setiap menit):
   ```
   cd /home/<user>/domains/<domain>/sicapsi && php artisan schedule:run >> /dev/null 2>&1
   ```
   Cron ini menjalankan pengingat dosen, notifikasi deadline, dan antrean sinkronisasi Google Drive. Antrean ikut diproses karena `QUEUE_VIA_SCHEDULER=true`, sebab Hostinger tidak menyediakan worker yang berjalan terus.

## 4. Memperbarui aplikasi (update)

```bash
cd ~/domains/<domain>/sicapsi
php artisan down --retry=60                  # halaman "sedang pemeliharaan"
# unggah file baru (termasuk public/build hasil npm run build), atau: git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize                          # wajib diulang: cache lama memakai kode lama
php artisan queue:restart
php artisan up
```

## 5. Rollback

Sebelum setiap update, buat cadangan (bagian 6), lalu catat versi yang sedang berjalan (`git rev-parse HEAD` atau nama arsip yang diunggah).

1. `php artisan down`
2. Kembalikan kode ke versi sebelumnya (`git checkout <versi-lama>` atau unggah arsip lama, termasuk `public/build`).
3. Kalau update tadi menjalankan migration, pulihkan database dari cadangan sebelum update. Jangan mengandalkan `migrate:rollback` di production: sebagian migration mengubah data dan tidak bisa dibalik dengan sempurna.
4. `composer install --no-dev --optimize-autoloader && php artisan optimize && php artisan up`

## 6. Backup & restore

Yang perlu dicadangkan:
- **Database MySQL:** semua data aplikasi.
- **`storage/app/private/`:** dokumen mahasiswa yang belum tersinkron ke Drive, lampiran KHS/domisili, file pendukung, dan token Google Drive.
- **`.env`:** simpan terpisah di tempat aman, jangan di folder yang sama dengan backup lain.

Cek fitur backup otomatis paket Anda di hPanel → Files → Backups. Tambahkan juga backup harian sendiri lewat cron (setiap hari 02.00), disimpan 14 hari di luar `public_html`:

```
0 2 * * * mkdir -p ~/backups && mysqldump --single-transaction -u<db-user> -p'<db-password>' <db-name> | gzip > ~/backups/db-$(date +\%F).sql.gz && tar -czf ~/backups/files-$(date +\%F).tar.gz -C ~/domains/<domain>/sicapsi storage/app/private && find ~/backups -mtime +14 -delete
```

Unduh sebagian cadangan ke tempat lain secara berkala; cadangan yang hanya ada di server yang sama ikut hilang kalau servernya bermasalah.

**Uji restore** minimal sekali sebelum go-live, lalu setiap semester, ke database terpisah (bukan database production):
```bash
mysql -u<db-user> -p <db-uji> < <(gunzip -c ~/backups/db-<tanggal>.sql.gz)
```
Restore dianggap berhasil kalau jumlah tim, mahasiswa, dan penilaian di database uji sama dengan production pada tanggal backup.

## 7. Pemantauan

- **Galat aplikasi:** `storage/logs/laravel-YYYY-MM-DD.log` (berisi level warning ke atas, disimpan 14 hari). Periksa setelah setiap update.
- **Antrean macet:** `php artisan queue:failed`. Dokumen yang gagal sinkron juga terlihat di menu Log → Sinkronisasi Dokumen dan bisa dikirim ulang dari sana.
- **Aplikasi hidup:** `https://<domain>/up` menjawab 200. Daftarkan URL ini di layanan uptime monitor gratis (mis. UptimeRobot).
- **Resource server:** hPanel → Websites → Dashboard → *Resource usage* (CPU, RAM, entry process). Kalau sering menyentuh batas saat periode ramai, misalnya pengumpulan dokumen atau penilaian, naikkan paket.

## 8. Daftar periksa sebelum go-live

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `DEV_LOGIN=false`
- [ ] `APP_URL` memakai `https://` dan domain yang benar
- [ ] `SESSION_SECURE_COOKIE=true`; HTTPS aktif (http otomatis dialihkan ke https oleh `public/.htaccess`)
- [ ] `LECTURER_DEFAULT_PASSWORD` sudah diganti dari `12345678`
- [ ] Tidak ada akun demo (`@gmail.com` dari DemoSeeder) di database production
- [ ] `public_html` menunjuk ke `sicapsi/public`; `https://<domain>/.env` menjawab 404
- [ ] Cron `schedule:run` aktif; `php artisan schedule:list` menampilkan jadwal
- [ ] Email uji terkirim (Admin → Notifikasi Otomatis → *Kirim pesan uji*)
- [ ] Backup otomatis berjalan dan restore sudah diuji sekali
- [ ] `php artisan optimize` sudah dijalankan setelah `.env` final
