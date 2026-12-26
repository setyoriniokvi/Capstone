<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk - Capstone FRI</title>
    <x-head-assets />
</head>
{{-- Tanpa animasi intro: halaman login langsung tampil utuh saat dibuka. --}}
<body class="bg-surface">
    {{-- Desktop: foto kampus 70% + panel login 30%. Layar sempit: hanya panel login.
         Ukuran & jarak panel diatur kelas .login-* di app.css agar selalu muat satu layar. --}}
    <div class="login-shell grid overflow-hidden md:grid-cols-[minmax(0,1fr)_minmax(26rem,30%)]">
        {{-- Kolom foto: judul di tengah ruang yang tersisa, kredit tim (foto monokrom berlatar polos) di sisi bawah --}}
        <section class="login-hero relative hidden md:flex md:flex-col" aria-label="Capstone Design and Project">
            <div class="login-hero__bg" aria-hidden="true"></div>
            <div class="login-hero__shade" aria-hidden="true"></div>
            {{-- Bulatan hijau melayang (gaya .login-hero__orbs di app.css); dinonaktifkan bawaan, nyalakan dengan LOGIN_ORBS=true --}}
            @if (config('capstone.login_orbs'))
                <div class="login-hero__orbs" aria-hidden="true">@for ($i = 0; $i < 10; $i++)<span></span>@endfor</div>
            @endif
            <div class="login-hero__content relative my-auto max-w-[52rem] px-12 pt-10 text-white lg:px-16">
{{-- Ilustrasi di atas judul, selebar "Capstone Design" (≈8,4em ukuran huruf judul). Tinggi dibatasi 52vh
                     (object-contain, rata kiri) agar kolom foto tetap muat satu layar di laptop. --}}
                <img src="{{ Vite::asset('resources/images/login-illustration.webp') }}" alt="" width="404" height="404" decoding="async"
                     class="mb-4 aspect-square max-h-[44vh] w-[8.4em] object-contain object-left text-[2.5rem] drop-shadow-xl lg:text-[3rem]" aria-hidden="true">
                <p class="text-[2.5rem] font-bold leading-[1.1] tracking-[-0.025em] lg:text-[3rem]">Capstone Design and Project</p>
                <p class="mt-4 max-w-[34rem] text-lg leading-relaxed text-white/85">Platform terintegrasi untuk mengelola Capstone Design &amp; Project di Fakultas Rekayasa Industri.</p>
            </div>

            {{-- Kredit tim: foto monokrom bulat saling menumpuk; disorot → pil berisi nama & peran --}}
            @include('auth._credits', ['class' => 'login-credits--hero'])
        </section>

        <main class="login-main">
            {{-- Khusus layar sempit (kolom foto disembunyikan): ilustrasi yang sama, di tengah antara tepi atas layar dan logo --}}
            <div class="login-illustration-area md:hidden" aria-hidden="true">
                <img src="{{ Vite::asset('resources/images/login-illustration.webp') }}" alt="" width="404" height="404" decoding="async" class="login-illustration">
            </div>
            <div class="login-panel">
                <div class="login-intro">
                    {{-- Logo kecil berdekatan di tengah, tanpa garis pemisah (semua ukuran layar) --}}
                    <x-brand-logos :divider="false" height="h-8" class="login-logos" />
                    {{-- Layar sempit: judul hanya untuk pembaca layar, langsung logo lalu form --}}
                    <h1 class="login-title max-md:sr-only">Masuk ke Capstone</h1>

                    @if (session('status'))
                        <div role="status" class="mt-4 rounded-lg border border-ok-line bg-ok-tint px-4 py-3 text-sm text-ok-ink">{{ session('status') }}</div>
                    @endif
                    @if ($errors->any())
                        <div role="alert" class="mt-4 rounded-lg border border-bad-line bg-bad-tint px-4 py-3 text-sm text-bad-ink">{{ $errors->first() }}</div>
                    @endif
                </div>

                <form method="POST" action="{{ route('login.attempt') }}" class="login-form">
                    @csrf
                    <div>
                        <label for="email" class="field-label">Email</label>
                        <input id="email" type="email" name="email" class="input" value="{{ old('email') }}" required autofocus autocomplete="username">
                    </div>
                    <div>
                        <label for="password" class="field-label">Password</label>
                        <x-password-input id="password" name="password" required autocomplete="current-password" />
                    </div>
                    <label class="flex items-center gap-3 text-sm">
                        <input type="checkbox" class="checkbox" name="remember" value="1" @checked(old('remember'))>
                        <span>Ingat saya</span>
                    </label>
                    <button class="btn btn-primary w-full text-base" type="submit">Masuk</button>
                    <p class="text-center text-sm text-muted">Belum punya akun? <a href="{{ route('register') }}" class="link">Registrasi akun &amp; tim</a></p>
                </form>

            </div>

            {{-- Khusus layar sempit: kredit tim di bawah form (versi terang) --}}
            @include('auth._credits', ['class' => 'login-credits--panel md:hidden'])
        </main>
    </div>
    <x-page-loader />
</body>
</html>
