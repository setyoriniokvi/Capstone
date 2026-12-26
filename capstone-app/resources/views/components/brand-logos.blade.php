{{-- Deretan logo halaman tamu (login / registrasi / atur password): FRI | Sicapsi, dipisah garis tipis.
     white  : versi putih untuk latar gelap / foto
     height : kelas tinggi Tailwind untuk kedua logo (lebar mengikuti rasio)
     divider: garis tipis di antara kedua logo (false = tanpa garis). --}}
@props(['white' => false, 'height' => 'h-8', 'divider' => true])
@php
    $suffix = $white ? '-white' : '';
    $img = "{$height} w-auto";
@endphp
<div {{ $attributes->merge(['class' => 'flex items-center gap-3']) }}>
    <img src="{{ Vite::asset("resources/images/fri-horizontal{$suffix}.png") }}" alt="Fakultas Rekayasa Industri" width="178" height="40" class="{{ $img }}">
    @if ($divider)
        <span class="h-7 w-px shrink-0 {{ $white ? 'bg-white/40' : 'bg-rule-strong' }}" aria-hidden="true"></span>
    @endif
    <img src="{{ Vite::asset("resources/images/sicapsi-horizontal{$suffix}.png") }}" alt="Sicapsi" width="143" height="40" class="{{ $img }}">
</div>
