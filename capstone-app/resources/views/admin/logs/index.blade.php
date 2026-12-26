{{-- Log (dulu menu "Master Data"; hanya dilihat): tab Log Mahasiswa / Log Dosen. Tiap proses punya kartu log sendiri (Cari | Sort | filter,
     "Tampilkan [n] data" + ‹ ›; parameter berawalan kunci kartu agar tidak saling bentrok):
       Mahasiswa: Log Registrasi Tim (admin/teams/_history) · Pengajuan Topik · Bimbingan · Submission · Peer Review (_student-cards)
       Dosen    : Status Dosen · Pengajuan Topik Dosen · Penilaian (_lecturer-cards)
       Reminder : riwayat pengiriman reminder ke dosen (_reminders)
       Drive    : status sinkronisasi dokumen ke Google Drive (_drive-sync)
     Kartu terakhir tab Mahasiswa & Dosen: Log Perubahan Data (MasterDataLogger) — siapa, kapan, data apa, sebelum → sesudah (_change-log). --}}
@php
    $greenHead = 'bg-brand-tint [&>tr>th]:border-0 [&>tr>th]:py-3.5 [&>tr>th]:text-sm [&>tr>th]:font-semibold [&>tr>th]:text-brand-deep';
@endphp
<x-layouts.app title="Log">
    <x-page-head title="Log" />

    {{-- Tab --}}
    <section class="panel mb-6 p-2" aria-label="Jenis log">
        <nav class="grid gap-1 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($tabs as $key => $label)
                <a href="{{ route('admin.logs.index', $key === 'mahasiswa' ? [] : ['tab' => $key]) }}" @if ($tab === $key) aria-current="page" @endif
                   class="flex min-h-[44px] items-center justify-center gap-2 rounded-lg px-4 text-sm font-medium {{ $tab === $key ? 'bg-brand-tint text-brand-deep' : 'text-muted hover:bg-sunken hover:text-ink' }}">
                    {{ $label }}
                </a>
            @endforeach
        </nav>
    </section>

    @isset($decided)
        @include('admin.teams._history')
        @include('admin.logs._student-cards')
    @endisset
    @isset($assignmentLog)
        @include('admin.logs._lecturer-cards')
    @endisset
    @isset($dispatches)
        @include('admin.logs._reminders')
    @endisset
    @isset($versions)
        @include('admin.logs._drive-sync')
    @endisset
    @isset($changeLog)
        @include('admin.logs._change-log')
    @endisset
</x-layouts.app>
