{{-- Animasi loading saat berpindah halaman: simbol Sicapsi (logo bulat, tanpa tulisan) memantul seperti bola, dengan bayangan di bawahnya
     yang mengecil & memudar saat logo di atas dan melebar saat logo mendarat.
     Ditampilkan resources/js/app.js (klik tautan / kirim form) setelah jeda singkat agar tidak berkedip.
     Tautan unduhan (atribut download), tab baru, dan data-no-loader dikecualikan.
     Teks di bawah animasi mengikuti aksinya (diisi app.js): pindah halaman biasa tanpa teks; "Sedang menyimpan…",
     "Sedang mengimpor…", "Sedang menghapus…"; form dapat menentukan sendiri lewat data-loader-text. --}}
<div id="page-loader" class="page-loader" role="status" aria-live="polite" aria-hidden="true">
    <div class="flex flex-col items-center">
        <img src="{{ Vite::asset('resources/images/sicapsi-mark.png') }}" alt="" class="page-loader__logo h-14 w-14" width="56" height="56" aria-hidden="true">
        <span class="page-loader__shadow" aria-hidden="true"></span>
        <p class="page-loader__text" data-page-loader-text hidden></p>
    </div>
</div>
