# Naskah Voice-over — Bumper Sicapsi (30 detik)

Bahasa Indonesia santai (bukan gaya pembaca berita), seperti orang yang sedang cerita ke teman. Total sekitar 20 detik bicara; sisanya jeda & musik.

**Cara baca kolom:** *Mulai* = kapan kalimat mulai diucapkan di video; *Maks.* = durasi paling lama agar tidak menabrak adegan berikutnya. Kalimat sengaja pendek supaya masih ada napas.

| # | Mulai | Maks. | Adegan | Naskah | Arahan ekspresi |
|---|---|---|---|---|---|
| 1 | 00:00.13 | 3.1 dtk | Pembuka · 16 irisan menyatu jadi logo | **Enam belas minggu, satu alur. Sicapsi!** | Tenang, seperti membuka cerita. "Sicapsi" tepat saat logonya terbaca, jelas dan hangat. |
| 2 | 00:03.27 | 4.4 dtk | Admin menerima tim | **Syarat tim? Dicek otomatis. Keputusannya, tetap di tangan admin.** | Mantap, yakin. Jeda singkat sebelum "tetap di tangan admin", nada turun, meyakinkan. |
| 3 | 00:07.77 | 2.7 dtk | Dashboard mahasiswa + ponsel | **Semua progres timmu, cukup di satu layar!** | Ringan, bersahabat, agak tersenyum. "satu layar" naik sedikit. |
| 4 | 00:10.63 | 3.9 dtk | Dosen menyetujui bimbingan | **Dosen setuju, progres langsung naik. Dari HP juga bisa!** | Dua napas: kalimat pertama santai, "Bahkan di HP." pendek dan kagum. |
| 5 | 00:14.67 | 3.8 dtk | Rubrik jadi nilai | **Nilai? Dihitung otomatis, dan rumusnya bisa disesuaikan.** | "Nilai?" seperti bertanya ke penonton, dijawab santai. "selesai" pendek, mantap. |
| 6 | 00:18.60 | 3.9 dtk | Email pengingat ke dosen | **Dosen telat menilai? Tenang... diingatkan otomatis lewat email.** | Sedikit usil di "telat menilai?", lalu lega di "Tenang...". |
| 7 | 00:22.63 | 2.4 dtk | Rekap nilai + ekspor iGadis | **Nilai akhir beres, tinggal ekspor ke iGadis!** | Cepat dan puas, seperti pekerjaan beres. "iGadis" jelas. |
| 8 | 00:25.17 | 2.1 dtk | Kredit tim | **Dibuat oleh Du Bist Gut Genug.** | Bangga tapi rendah hati. Nama tim diucapkan jelas. |
| 9 | 00:27.87 | 1.9 dtk | Penutup · klik sicapsi.com | **Yuk, kunjungi Sicapsi dot com!** | Mengajak, tersenyum. Ucapkan "titik kom" jelas; selesai tepat saat tombol diklik. |

> Pelafalan: "Sicapsi" dibaca si-cap-si ("c" seperti pada kata *cap*), bukan si-kap-si.
>
> Suara saat ini: ElevenLabs `eleven_v4`, suara Leon (`public/audio/vo`). Alternatif suara Bunga (masih melafalkan si-kap-si) ada di `public/audio/vo-bunga`; pakai dengan `VO_DIR=public/audio/vo-bunga npm run audio`.

## Tips rekaman

- Rekam per kalimat (9 file), jangan satu take panjang; mudah diulang dan pas dengan frame.
- Titik-titik (`...`) = jeda kecil sambil menahan napas; tanda tanya benar-benar dinaikkan.
- Bicara sedikit tersenyum; senyum terdengar di suara. Jarak mulut ±15 cm dari mik, ruangan senyap.
- Kalau kalimat lebih panjang dari kolom *Maks.*, percepat sedikit atau pangkas kata — jangan potong napas.

## Memasukkan rekaman ke video

1. Simpan tiap rekaman sebagai WAV dengan nama sesuai id: `video/public/audio/vo/01-hook.wav`, `02-admin.wav`, `03-mhs.wav`, `04-bimbingan.wav`, `05-rubrik.wav`, `06-email.wav`, `07-rekap.wav`, `08-outro.wav`, `09-kredit.wav`.
2. Jalankan `npm run audio` lalu `npm run render` di folder `video/`. Skrip otomatis menaruh tiap file di waktu mulainya dan merendahkan musik/efek saat Anda bicara (ducking).
3. Mau geser waktu mulai atau ganti teks? Ubah `video/src/vo.json` (kolom `f` = nomor frame, 30 frame = 1 detik).

Format file lain (mp3/m4a) belum dibaca skrip — konversi dulu ke WAV (`ffmpeg -i rekaman.m4a 01-hook.wav`).
