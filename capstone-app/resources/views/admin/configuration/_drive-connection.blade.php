{{-- Kartu Koneksi Google Drive di menu Konfigurasi (per periode). Data: $driveEnabled, $driveAuth, $oauth, $config. --}}
@unless ($driveEnabled)
    <p class="rounded-lg border border-warn-line bg-warn-tint px-4 py-3 text-sm text-warn-ink">
        <span class="font-medium">Integrasi Google Drive nonaktif.</span> Dokumen tersimpan di server aplikasi. Atur <span class="code">GOOGLE_DRIVE_ENABLED=true</span> di .env, lalu lengkapi Koneksi Google Drive di bawah untuk mengaktifkan sinkronisasi.
    </p>
@endunless

{{-- Koneksi Google Drive (per periode). Bagian atas = status mode tersimpan:
     OAuth → akun Google yang dihubungkan admin (Hubungkan / Hubungkan ulang / Putuskan);
     service account → email service account dari file JSON yang diunggah.
     Form di bawahnya: pilih Mode; OAuth → Client ID, Client Secret (field berisi nilai saat ini, disensor titik, tombol
     mata untuk melihat; kosong = periode ini tanpa nilai) + Redirect URI hanya dibaca; service account → unggah file JSON
     (terenkripsi; tanpa file baru = file lama tetap dipakai). Tidak ada cadangan .env. --}}
@php
    $savedSecret = $config?->drive_client_secret;
    $serviceKey = $config?->drive_service_account ? json_decode($config->drive_service_account, true) : null;
    $serviceEmail = $serviceKey['client_email'] ?? null;
@endphp
<section class="panel" aria-labelledby="drive-koneksi">
    <div class="flex flex-col gap-4 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
        <div class="min-w-0">
            <h2 id="drive-koneksi" class="font-semibold text-ink">Koneksi Google Drive</h2>
            @if ($driveAuth === 'oauth')
                @php $connection = $oauth->status(); @endphp
                <p class="mt-1 text-sm text-muted">Mode OAuth</p>
                @if (! $oauth->configured())
                    <p class="text-sm text-bad-ink">Client ID / Client Secret Google belum diisi. Isi di bawah ini.</p>
                @elseif ($connection)
                    <p class="text-sm font-medium text-ink">{{ $connection['email'] ?? 'akun Google' }}</p>
                    @if ($connection['connected_at'])<p class="text-sm text-muted">terakhir dihubungkan {{ $connection['connected_at']->translatedFormat('j F Y') }}</p>@endif
                    @if ($connection['expired_at'])
                        {{-- Google menolak token: sinkronisasi & membuka dokumen yang sudah di Drive gagal sampai dihubungkan ulang --}}
                        <p class="mt-2 rounded-lg border border-bad-line bg-bad-tint px-3 py-2 text-sm text-bad-ink" role="alert">
                            <span class="font-medium">Koneksi kedaluwarsa sejak {{ $connection['expired_at']->translatedFormat('j F Y H:i') }}.</span>
                            Dokumen yang sudah dipindah ke Google Drive tidak bisa dibuka dan sinkronisasi gagal. Klik Hubungkan ulang.
                            Bila berulang tiap ±7 hari, ubah status aplikasi OAuth di Google Cloud Console dari "Testing" ke "In production".
                        </p>
                    @endif
                @else
                    <p class="text-sm text-warn-ink">Belum ada akun Google yang terhubung.</p>
                @endif
            @else
                <p class="mt-1 text-sm text-muted">Mode service account</p>
                @if ($serviceEmail)
                    <p class="text-sm font-medium text-ink">{{ $serviceEmail }}</p>
                    <p class="text-sm text-muted">Bagikan folder tujuan (di Shared Drive) ke email ini sebagai Content manager.</p>
                @else
                    <p class="text-sm text-bad-ink">File JSON service account belum diunggah. Unggah di bawah ini.</p>
                @endif
            @endif
        </div>
        @if ($driveAuth === 'oauth')
            <div class="flex shrink-0 flex-wrap gap-2">
                @if ($connection)
                    <form method="POST" action="{{ route('admin.drive.disconnect') }}" data-confirm="Putuskan Google Drive {{ $connection['email'] }}? Sinkronisasi berikutnya gagal sampai akun dihubungkan lagi." data-confirm-label="Putuskan">
                        @csrf @method('DELETE')
                        <button class="btn btn-ghost text-bad-ink">Putuskan</button>
                    </form>
                @endif
                @if ($oauth->configured())
                    <a href="{{ route('admin.drive.connect') }}" class="btn {{ $connection && ! $connection['expired_at'] ? 'btn-secondary' : 'btn-primary' }}"><x-heroicon-o-link class="h-5 w-5" />{{ $connection ? 'Hubungkan ulang' : 'Hubungkan akun Google' }}</a>
                @else
                    <button type="button" class="btn btn-primary disabled:cursor-not-allowed disabled:opacity-50" disabled title="Isi Client ID & Client Secret di bawah ini"><x-heroicon-o-link class="h-5 w-5" />Hubungkan akun Google</button>
                @endif
            </div>
        @endif
    </div>
    <form method="POST" action="{{ route('admin.drive.credentials') }}" enctype="multipart/form-data" class="grid gap-4 border-t border-rule px-5 py-4 sm:grid-cols-2 sm:px-6" x-data="driveMode">
        @csrf @method('PUT')
        <x-field label="Mode" name="drive_auth" class="sm:col-span-2">
            <select id="drive_auth" name="drive_auth" class="input sm:max-w-xs" x-ref="mode" @change="sync">
                @foreach (\App\Models\PeriodIntegration::DRIVE_AUTHS as $value => $label)
                    <option value="{{ $value }}" @selected(old('drive_auth', $driveAuth) === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </x-field>
        <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2" x-show="isOauth" @if (old('drive_auth', $driveAuth) !== 'oauth') x-cloak @endif>
            <x-field label="Client ID" name="drive_client_id" :hint="filled($config?->drive_client_id) ? 'Client ID OAuth dari Google Cloud Console.' : 'Belum diisi untuk periode ini.'">
                <input id="drive_client_id" name="drive_client_id" class="input" maxlength="255" autocomplete="off" value="{{ old('drive_client_id', $config?->drive_client_id) }}" placeholder="xxxx.apps.googleusercontent.com">
            </x-field>
            <x-field label="Client Secret" name="drive_client_secret" :hint="filled($savedSecret) ? null : 'Belum diisi untuk periode ini.'">
                <x-password-input id="drive_client_secret" name="drive_client_secret" autocomplete="off" maxlength="255" :value="old('drive_client_secret', $savedSecret)" placeholder="Client secret OAuth" />
            </x-field>
            <div class="sm:col-span-2">
                <label class="field-label" for="redirect_uri">Redirect URI</label>
                <input id="redirect_uri" class="input bg-sunken" value="{{ $oauth->redirectUri() }}" readonly>
                <p class="field-hint">Isikan persis sebagai Authorized redirect URI di Google Cloud Console.</p>
            </div>
        </div>
        <div class="sm:col-span-2" x-show="isServiceAccount" @if (old('drive_auth', $driveAuth) !== 'service_account') x-cloak @endif>
            <x-field label="File JSON service account" name="drive_service_account"
                     :hint="($serviceEmail ? 'Terpasang: '.$serviceEmail.'. Pilih file baru hanya bila ingin mengganti. ' : 'Belum diunggah untuk periode ini. ').'Unduh dari Google Cloud Console → IAM & Admin → Service Accounts → Keys. Service account hanya bisa menyimpan ke Shared Drive.'">
                <input id="drive_service_account" name="drive_service_account" type="file" accept=".json,application/json" class="input">
            </x-field>
        </div>
        <div class="flex justify-end sm:col-span-2">
            <button class="btn btn-primary">Simpan</button>
        </div>
    </form>
</section>
