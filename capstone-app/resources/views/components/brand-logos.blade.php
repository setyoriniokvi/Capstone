{{-- Deretan logo halaman tamu (login / registrasi / atur password): FRI | Sicapsi, dipisah garis tipis.
     white  : versi putih untuk latar gelap / foto
     height : kelas tinggi Tailwind untuk kedua logo (lebar mengikuti rasio)
     fill   : deretan logo mengisi penuh lebar wadahnya — tepi kiri FRI & tepi kanan Sicapsi sejajar dengan isi di bawahnya
              (mis. kolom form login). Tinggi kedua logo tetap sama: lebar tiap logo dibagi sebanding rasio gambarnya
              (FRI 499×112, Sicapsi 430×120), sehingga "height" diabaikan. --}}
@props(['white' => false, 'height' => 'h-8', 'fill' => false])
@php
    $suffix = $white ? '-white' : '';
    $img = $fill ? 'h-auto w-0 min-w-0' : "{$height} w-auto";
@endphp
<div {{ $attributes->merge(['class' => 'flex items-center gap-3'.($fill ? ' w-full' : '')]) }}>
    <img src="{{ Vite::asset("resources/images/fri-horizontal{$suffix}.png") }}" alt="Fakultas Rekayasa Industri" width="178" height="40" class="{{ $img }}" @if ($fill) style="flex: 4.455 1 0" @endif>
    <span class="h-7 w-px shrink-0 {{ $white ? 'bg-white/40' : 'bg-rule-strong' }}" aria-hidden="true"></span>
    <img src="{{ Vite::asset("resources/images/sicapsi-horizontal{$suffix}.png") }}" alt="Sicapsi" width="143" height="40" class="{{ $img }}" @if ($fill) style="flex: 3.583 1 0" @endif>
</div>
