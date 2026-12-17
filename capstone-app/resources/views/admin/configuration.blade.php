{{-- Menu Konfigurasi (per periode; admin prodi & admin fakultas di Dashboard Periode):
     1. WhatsApp (Fonnte) — token (terenkripsi; field berisi token saat ini, disensor titik, tombol mata untuk melihat) + nomor
        WhatsApp pengirim; kosong = periode ini tanpa nilai (tidak memakai .env). Uji kirim tetap di Reminder Otomatis.
     2. Email (SMTP, mis. Brevo) — host kosong = memakai MAIL_* dari .env; password terenkripsi & disensor. Uji kirim di
        Reminder Otomatis.
     3. Koneksi Google Drive — mode OAuth / service account beserta kredensialnya.
     4. Folder Google Drive Database — data yang sama dengan kartu di Pengaturan Periode (ubah di satu tempat, yang lain ikut).
     Status sinkronisasi dokumen ada di menu Log (tab Log Sinkronisasi Drive). --}}
@php
    $savedToken = $config?->fonnte_token;
    $mailSet = (bool) $config?->hasMail();
    $documentMilestones = $period->milestones->where('kind', 'dokumen')->values();
@endphp
<x-layouts.app title="Konfigurasi">
    <x-page-head title="Konfigurasi" :lede="'Pengaturan layanan luar untuk '.$period->name.'.'" />

    <div class="space-y-6">
        {{-- WhatsApp (Fonnte) --}}
        <section class="panel" aria-labelledby="konfig-wa">
            <div class="panel-head">
                <h2 id="konfig-wa" class="panel-title">WhatsApp (Fonnte)</h2>
            </div>
            <form method="POST" action="{{ route('admin.config.whatsapp') }}" class="panel-body grid gap-4 sm:grid-cols-2">
                @csrf @method('PUT')
                <x-field label="Token Fonnte" name="fonnte_token" :hint="filled($savedToken) ? null : 'Belum diisi untuk periode ini.'">
                    <x-password-input id="fonnte_token" name="fonnte_token" autocomplete="off" maxlength="255" :value="old('fonnte_token', $savedToken)" placeholder="Token perangkat Fonnte" />
                </x-field>
                <x-field label="Nomor WhatsApp pengirim" name="wa_sender">
                    <input id="wa_sender" name="wa_sender" class="input" inputmode="tel" maxlength="20" value="{{ old('wa_sender', $config?->wa_sender) }}" placeholder="081234567890">
                </x-field>
                <div class="flex flex-wrap items-center justify-between gap-3 sm:col-span-2">
                    <p class="text-caption text-muted">Uji kirim pesan WhatsApp di menu <a href="{{ route('admin.reminders.index') }}" class="link">Reminder Otomatis</a>.</p>
                    <button class="btn btn-primary">Simpan</button>
                </div>
            </form>
        </section>

        {{-- Email (SMTP) --}}
        <section class="panel" aria-labelledby="konfig-mail">
            <div class="panel-head">
                <h2 id="konfig-mail" class="panel-title">Email (SMTP)</h2>
                <x-badge :status="$mailSet ? 'aktif' : 'default'" :label="$mailSet ? 'Dipakai periode ini' : 'Memakai pengaturan server'" />
            </div>
            <form method="POST" action="{{ route('admin.config.mail') }}" class="panel-body grid gap-4 sm:grid-cols-2">
                @csrf @method('PUT')
                <p class="text-caption text-muted sm:col-span-2">Dipakai untuk kode OTP login, aktivasi akun anggota tim, keputusan registrasi, dan reminder email. Contoh Brevo: host <code>smtp-relay.brevo.com</code>, port <code>587</code>, username = login SMTP Brevo, password = SMTP key. Kosongkan host untuk kembali memakai pengaturan email server (.env).</p>
                <x-field label="Host SMTP" name="mail_host">
                    <input id="mail_host" name="mail_host" class="input" maxlength="255" autocomplete="off" value="{{ old('mail_host', $config?->mail_host) }}" placeholder="smtp-relay.brevo.com">
                </x-field>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field label="Port" name="mail_port">
                        <input id="mail_port" name="mail_port" class="input" inputmode="numeric" maxlength="5" value="{{ old('mail_port', $config?->mail_port) }}" placeholder="587">
                    </x-field>
                    <x-field label="Enkripsi" name="mail_scheme">
                        <select id="mail_scheme" name="mail_scheme" class="input">
                            @foreach (\App\Models\PeriodIntegration::MAIL_SCHEMES as $value => $label)
                                <option value="{{ $value }}" @selected(old('mail_scheme', $config?->mail_scheme ?? '') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </x-field>
                </div>
                <x-field label="Username SMTP" name="mail_username">
                    <input id="mail_username" name="mail_username" class="input" maxlength="255" autocomplete="off" value="{{ old('mail_username', $config?->mail_username) }}" placeholder="Login SMTP">
                </x-field>
                <x-field label="Password / SMTP key" name="mail_password">
                    <x-password-input id="mail_password" name="mail_password" autocomplete="new-password" maxlength="255" :value="old('mail_password', $config?->mail_password)" placeholder="SMTP key" />
                </x-field>
                <x-field label="Email pengirim" name="mail_from_address" hint="Harus sudah diverifikasi di layanan SMTP (Brevo: Senders).">
                    <input id="mail_from_address" name="mail_from_address" type="email" class="input" maxlength="255" value="{{ old('mail_from_address', $config?->mail_from_address) }}" placeholder="noreply@sicapsi.com">
                </x-field>
                <x-field label="Nama pengirim" name="mail_from_name">
                    <input id="mail_from_name" name="mail_from_name" class="input" maxlength="100" value="{{ old('mail_from_name', $config?->mail_from_name) }}" placeholder="Capstone FRI">
                </x-field>
                <div class="flex flex-wrap items-center justify-between gap-3 sm:col-span-2">
                    <p class="text-caption text-muted">Uji kirim email di menu <a href="{{ route('admin.reminders.index') }}" class="link">Reminder Otomatis</a>.</p>
                    <button class="btn btn-primary">Simpan</button>
                </div>
            </form>
        </section>

        @include('admin.configuration._drive-connection')

        {{-- Folder Google Drive Database: sama dengan kartu di Pengaturan Periode (milestones.drive_folder_id) --}}
        <form id="config-folder-form" method="POST" action="{{ route('admin.config.folders') }}">@csrf @method('PUT')</form>
        <section class="panel" aria-labelledby="konfig-folder">
            <div class="panel-head">
                <h2 id="konfig-folder" class="panel-title">Folder Google Drive Database</h2>
            </div>
            <div x-data="driveFolders">
                <div data-folder-rows x-show="hasFolders" class="panel-body grid gap-4 sm:grid-cols-2">
                    @foreach ($documentMilestones as $m)
                        @php $value = old('drive_folders.'.$m->id, $m->driveFolderUrl()); @endphp
                        @include('admin.periods._drive-folder-row', ['key' => $m->id, 'label' => $m->name, 'value' => $value, 'formId' => 'config-folder-form',
                            'hidden' => blank($value) && ! $errors->has('drive_folders.'.$m->id)])
                    @endforeach
                </div>
                <p x-show="noMilestones" x-cloak class="panel-body text-sm text-muted">Belum ada milestone berjenis Dokumen. Tambahkan milestone dokumen agar foldernya dapat dipilih di sini.</p>
                <p x-show="noFolders" x-cloak class="panel-body text-sm text-muted">Belum ada folder. Klik Tambah Folder untuk memilih milestone dokumen.</p>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-rule px-4 py-4 sm:px-6">
                    <button type="button" class="btn btn-secondary disabled:cursor-not-allowed disabled:opacity-50" @click="open" :disabled="cannotAdd" :title="addTitle"><x-heroicon-o-plus class="h-5 w-5" /> Tambah Folder</button>
                    <button form="config-folder-form" class="btn btn-primary">Simpan</button>
                </div>
                <x-modal width="sm:max-w-xl">
                    <x-slot:heading>Tambah folder Google Drive</x-slot:heading>
                    <form @submit.prevent="save" class="space-y-4">
                        <div>
                            <label class="field-label" for="drive-pick">Milestone dokumen<span class="text-bad-ink" aria-hidden="true"> *</span></label>
                            <select id="drive-pick" x-ref="pick" class="input" required></select>
                            <p class="field-hint">Dokumen tim pada milestone ini diunggah ke folder tersebut.</p>
                        </div>
                        <div>
                            <label class="field-label" for="drive-url">Tautan folder<span class="text-bad-ink" aria-hidden="true"> *</span></label>
                            <input id="drive-url" x-ref="url" class="input" inputmode="url" required placeholder="https://drive.google.com/drive/folders/…">
                            <p class="field-hint">Salin tautan folder dari address bar Google Drive.</p>
                        </div>
                        <div class="flex justify-end gap-3 border-t border-rule pt-4">
                            <button type="button" class="btn btn-ghost" @click="close">Batal</button>
                            <button class="btn btn-primary">Simpan</button>
                        </div>
                    </form>
                </x-modal>
            </div>
        </section>
    </div>
</x-layouts.app>
