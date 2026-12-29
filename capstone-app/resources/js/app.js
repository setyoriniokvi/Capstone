import Alpine from './support/alpine';

/*
 * Titik masuk JavaScript. Satu modul per topik; tiap modul mendaftarkan komponennya sendiri lewat Alpine.data:
 *   layout/     kerangka semua halaman (sidebar, notifikasi, konfirmasi, loading)
 *   components/ isian & panel yang dipakai banyak halaman
 *   tables/     cari, saring, urut, centang, dan geser tabel
 *   pages/      perilaku khusus satu halaman / formulir
 *   support/    Alpine dan fungsi bantu tanpa komponen
 * confirm-dialog harus sebelum page-loader: formulir yang ditahan dialog tidak boleh memicu animasi loading.
 */
import './layout/shell';
import './layout/notifications';
import './layout/confirm-dialog';
import './layout/page-loader';

import './components/disclosure';
import './components/inputs';
import './components/uploader';
import './components/lecturer-pickers';
import './components/region-picker';
import './components/student-picker';
import './tables/filters';
import './tables/scroll-pager';
import './tables/selection';
import './tables/sort';
import './pages/admin-settings';
import './pages/login';
import './pages/period-form';
import './pages/score-sheet';
import './pages/peer-review';
import './pages/team-registration';
import './pages/topics';

// Daftarkan semua gambar di resources/images ke manifest Vite agar bisa dipakai di Blade:
//   {{ Vite::asset('resources/images/nama-file.png') }}
import.meta.glob(['../images/**']);

window.Alpine = Alpine;
Alpine.start();
