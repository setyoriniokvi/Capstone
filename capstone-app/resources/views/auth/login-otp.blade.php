<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verifikasi Masuk - Capstone FRI</title>
    <x-head-assets />
</head>
{{-- Verifikasi dua langkah dosen & mahasiswa: kode OTP 6 digit dari email, setelah password benar. --}}
<body class="bg-sunken">
    <main class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-10">
        <div class="panel p-6 sm:p-8">
            <x-brand-logos height="h-8" />
            <h1 class="mt-6 text-2xl font-bold tracking-tight text-ink">Masukkan kode verifikasi</h1>
            <p class="mt-2 text-sm text-muted">Kode 6 angka sudah dikirim ke <span class="font-semibold text-ink">{{ $email }}</span>. Kode berlaku {{ $minutes }} menit. Periksa juga folder Spam.</p>

            @if (session('status'))
                <div role="status" class="mt-4 rounded-lg border border-ok-line bg-ok-tint px-4 py-3 text-sm text-ok-ink">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div role="alert" class="mt-4 rounded-lg border border-bad-line bg-bad-tint px-4 py-3 text-sm text-bad-ink">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('login.otp.verify') }}" class="mt-6 space-y-4">
                @csrf
                <div>
                    <label for="code" class="field-label">Kode verifikasi</label>
                    <input id="code" name="code" class="input tabular text-center text-2xl tracking-[0.5em]" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus>
                </div>
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" class="checkbox mt-0.5" name="trust_device" value="1" checked>
                    <span>Ingat perangkat ini {{ $trustDays }} hari <span class="block text-muted">Kode tidak diminta lagi di perangkat ini. Jangan centang di komputer umum.</span></span>
                </label>
                <button class="btn btn-primary w-full text-base" data-once>Verifikasi &amp; masuk</button>
            </form>

            <div class="mt-4 flex items-center justify-between text-sm">
                <form method="POST" action="{{ route('login.otp.resend') }}">
                    @csrf
                    <button class="link" type="submit">Kirim ulang kode</button>
                </form>
                <a href="{{ route('login') }}" class="link">Kembali ke login</a>
            </div>
        </div>
    </main>
    <x-page-loader />
</body>
</html>
