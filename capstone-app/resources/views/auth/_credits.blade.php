{{-- Kredit tim di halaman login. "Dikembangkan oleh" + garis di sampingnya, lalu foto bulat yang saling menumpuk
     (paling kanan di atas). Foto yang disorot / difokus membesar dan memanjang ke kanan menjadi pil berisi nama & peran.
     $class: login-credits--hero (di atas foto gedung, desktop) atau login-credits--panel (latar terang, layar sempit). --}}
@php
    $credits = [
        ['photo' => 'syfa', 'name' => 'Syfa Nur Lathifah, S.Kom, M.T', 'role' => 'Project Supervisor'],
        ['photo' => 'via', 'name' => 'Setyorini Okviana', 'role' => 'Developer'],
        ['photo' => 'jay', 'name' => 'Jay Davinci Reis Marpaung', 'role' => 'Developer'],
        ['photo' => 'rizki', 'name' => 'M. Rizki Aulia Wibowo', 'role' => 'Developer'],
    ];
@endphp
<div class="login-credits {{ $class ?? '' }}">
    <p class="login-credits__label">Dikembangkan oleh</p>
    <ul class="login-credits__list" x-data="loginCredits" @touchstart.window.passive="closeOutside">
        @foreach ($credits as $person)
            <li class="login-credit" tabindex="0" @click="open">
                <div class="login-credit__card">
                    <img src="{{ Vite::asset('resources/images/credits/'.$person['photo'].'.webp') }}" alt="" width="240" height="240" loading="lazy" decoding="async" class="login-credit__photo">
                    <span class="login-credit__info">
                        <span class="login-credit__name">{{ $person['name'] }}</span>
                        <span class="login-credit__role">{{ $person['role'] }}</span>
                    </span>
                </div>
            </li>
        @endforeach
    </ul>
</div>
