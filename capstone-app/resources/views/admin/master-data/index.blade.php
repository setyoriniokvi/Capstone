{{-- Master Data (di bawah menu Log): kelola penuh data periode yang sedang dibuka. Tab: Mahasiswa · Dosen · Tim · Topik ·
     Log Bimbingan · Dokumen (tambah / ubah / hapus) · Penilaian · Peer Review (hanya dilihat). Tiap tab: Cari + jumlah data
     per halaman, tabel dengan kolom identitas beku (x-scroll-pager freeze), Ubah lewat modal. Hapus ikut menghapus seluruh
     data terkait: dialog peringatan + wajib mengetik "Hapus <nama data>" (admin/master-data/_delete). --}}
@php
    $head = 'bg-brand-tint [&>tr>th]:border-0 [&>tr>th]:py-3.5 [&>tr>th]:text-sm [&>tr>th]:font-semibold [&>tr>th]:text-brand-deep';
    $table = 'data-table w-full border-t border-rule [&_td]:align-top [&_td]:text-sm';
    $date = fn ($d, $format = 'j M Y, H:i') => $d?->translatedFormat($format) ?? '—';
    $chip = 'whitespace-nowrap rounded-md border border-rule bg-sunken px-2 py-0.5 text-caption font-medium text-muted';
    $readonly = in_array($tab, ['penilaian', 'peer'], true);
@endphp
<x-layouts.app title="Master Data">
    <x-page-head title="Master Data" :lede="'Kelola seluruh data '.$period->name.'. Menghapus data ikut menghapus semua data yang terkait dengannya.'" />

    @error('confirm_text')<p class="mb-4 rounded-lg border border-bad-line bg-bad-tint px-4 py-3 text-sm text-bad-ink">{{ $message }}</p>@enderror
    @error('document')<p class="mb-4 rounded-lg border border-bad-line bg-bad-tint px-4 py-3 text-sm text-bad-ink">{{ $message }}</p>@enderror

    {{-- Tab --}}
    <section class="panel mb-6 p-2" aria-label="Jenis data">
        <nav class="grid grid-cols-2 gap-1 sm:grid-cols-4 xl:grid-cols-8">
            @foreach ($tabs as $key => $label)
                <a href="{{ route('admin.master-data.index', ['tab' => $key]) }}" @if ($tab === $key) aria-current="page" @endif
                   class="flex min-h-[44px] items-center justify-center rounded-lg px-3 text-center text-sm font-medium {{ $tab === $key ? 'bg-brand-tint text-brand-deep' : 'text-muted hover:bg-sunken hover:text-ink' }}">
                    {{ $label }}
                </a>
            @endforeach
        </nav>
    </section>

    <section class="panel overflow-hidden" aria-labelledby="master-judul">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5 sm:px-6">
            <div class="flex flex-wrap items-baseline gap-x-3">
                <h2 id="master-judul" class="text-lg font-semibold text-ink">{{ $tabs[$tab] }}</h2>
                <span class="text-sm text-muted">Total: <span class="tabular font-medium text-ink">{{ $rows->total() }}</span> data</span>
                @if ($readonly)<span class="{{ $chip }}">Hanya dilihat</span>@endif
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @includeWhen($tab === 'mahasiswa', 'admin.master-data._add', ['title' => 'Tambah mahasiswa', 'open' => old('_student') === 'baru', 'form' => 'admin.students._form', 'with' => ['student' => new \App\Models\User(['role' => 'mahasiswa']), 'returnMasterData' => true]])
                @includeWhen($tab === 'dosen', 'admin.master-data._add', ['title' => 'Tambah dosen', 'open' => old('_lecturer') === 'baru', 'form' => 'admin.lecturers._form', 'with' => ['lecturer' => new \App\Models\User(['role' => 'dosen']), 'profile' => new \App\Models\LecturerProfile, 'returnMasterData' => true]])
                @includeWhen($tab === 'tim', 'admin.master-data._add', ['title' => 'Tambah tim', 'open' => old('_team') === 'baru', 'form' => 'admin.master-data._team-form', 'with' => ['team' => new \App\Models\Team]])
                @includeWhen($tab === 'bimbingan', 'admin.master-data._add', ['title' => 'Tambah log bimbingan', 'open' => old('_logbook') === 'baru', 'form' => 'admin.master-data._logbook-form', 'with' => ['logbook' => new \App\Models\Logbook(['status' => 'menunggu'])]])
                @includeWhen($tab === 'dokumen', 'admin.master-data._add', ['title' => 'Unggah dokumen', 'open' => old('_document') === 'baru', 'form' => 'admin.master-data._document-upload', 'with' => []])
            </div>
        </div>
        <form method="GET" action="{{ route('admin.master-data.index') }}" x-data="autoSubmit" @change="submit" class="flex flex-wrap items-end gap-3 px-5 pb-4 pt-3 sm:px-6">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <div class="min-w-[12rem] flex-1">
                <label class="field-label" for="master-cari">Cari</label>
                <input id="master-cari" type="search" name="q" value="{{ request('q') }}" class="input" autocomplete="off"
                       placeholder="{{ ['mahasiswa' => 'Nama, NIM, email', 'dosen' => 'Nama, kode dosen, email', 'tim' => 'Nama tim, anggota, NIM', 'topik' => 'Judul, objek, tim, dosen'][$tab] ?? 'Nama tim'.($tab === 'penilaian' ? ', dosen penilai' : ($tab === 'peer' ? ', nama mahasiswa' : '')) }}">
            </div>
            <div>
                <label class="field-label" for="master-per">Tampilkan</label>
                <select id="master-per" name="per" class="input">
                    @foreach (\App\Support\PerPage::OPTIONS as $n)<option value="{{ $n }}" @selected($perPage === $n)>{{ $n }} data</option>@endforeach
                </select>
            </div>
            <button class="btn btn-secondary">Cari</button>
        </form>

        @if ($rows->isEmpty())
            <div class="border-t border-rule"><x-empty title="Belum ada data" icon="circle-stack">{{ request('q') ? 'Tidak ada data yang cocok dengan pencarian.' : 'Data pada tab ini masih kosong.' }}</x-empty></div>
        @else
            @include('admin.master-data._'.$tab)
            <div class="border-t border-rule px-5 py-3 sm:px-6">{{ $rows->links() }}</div>
        @endif
    </section>
</x-layouts.app>
