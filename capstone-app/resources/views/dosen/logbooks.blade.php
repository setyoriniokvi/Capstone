{{-- F46 — Approval Bimbingan (dosen pembimbing) dengan dua tab.
     "Pengajuan Log Bimbingan": log yang menunggu keputusan dari semua tim bimbingan.
     "Log Bimbingan": satu tabel log semua tim bimbingan, dapat digeser ke samping.
     Pada tab pengajuan: Sort + dropdown di tengah judul (Sort di kiri dropdown); dropdown menyaring per tim langsung di browser; kotak centang per baris +
     "pilih semua" (log yang tampil) untuk "Setujui pilihan" sekaligus (Alpine "bulkApproval").
     Setujui = konfirmasi; Tolak = popup feedback opsional (status tersimpan "revisi", tampil "Ditolak" di mahasiswa). --}}
@php
    $greenHead = 'bg-brand-tint [&>tr>th]:border-0 [&>tr>th]:py-3.5 [&>tr>th]:text-sm [&>tr>th]:font-semibold [&>tr>th]:text-brand-deep';
    $cells = '[&_td]:break-words [&_td]:px-3 [&_th]:px-3 [&_td:first-child]:pl-5 [&_th:first-child]:pl-5 [&_td:last-child]:pr-5 [&_th:last-child]:pr-5 sm:[&_td:first-child]:pl-6 sm:[&_th:first-child]:pl-6 sm:[&_td:last-child]:pr-6 sm:[&_th:last-child]:pr-6';
@endphp
<x-layouts.app title="Approval Bimbingan">
    <x-page-head title="Approval Bimbingan" lede="Setujui log bimbingan tim atau tolak dengan feedback. Setiap tim perlu minimal {{ $minLogbooks }} log disetujui sebelum mengumpulkan Laporan Akhir dan Materi Presentasi." />

    @error('logbook')<p class="mb-6 rounded-lg border border-bad-line bg-bad-tint px-4 py-3 text-sm text-bad-ink">{{ $message }}</p>@enderror

    <nav class="mb-6 inline-flex rounded-xl border border-rule bg-sunken p-1" aria-label="Tab log bimbingan">
        @foreach (['pengajuan' => 'Pengajuan Log Bimbingan', 'log' => 'Log Bimbingan'] as $key => $label)
            <a href="{{ route('dosen.logbooks.index', $key === 'log' ? ['tab' => 'log'] : []) }}" @if ($tab === $key) aria-current="page" @endif
               class="inline-flex min-h-[40px] items-center rounded-lg px-4 text-sm font-medium {{ $tab === $key ? 'bg-surface text-ink shadow-panel' : 'text-muted hover:text-ink' }}">{{ $label }}</a>
        @endforeach
    </nav>

    @if ($teams->isEmpty())
        <div class="panel"><x-empty title="Anda belum menjadi pembimbing tim mana pun" icon="clipboard-document-check" /></div>
    @elseif ($tab === 'log')
        @include('dosen._logbook-history')
    @else
        <section x-data="bulkApproval" data-sort-scope @sorted="apply" class="panel overflow-hidden" aria-labelledby="log-judul">
            {{-- Judul · filter tim · jumlah menunggu --}}
            <div class="grid gap-3 px-5 py-4 sm:grid-cols-[1fr_auto_1fr] sm:items-center sm:px-6">
                <h2 id="log-judul" class="text-lg font-semibold text-ink">Pengajuan Log Bimbingan</h2>
                {{-- Sort di kiri filter tim (data menunggu: bawaan terbaru, diajukan paling akhir di atas) --}}
                <div class="flex items-center gap-2">
                    @if ($pending->isNotEmpty())<x-sort-by id="urut-log-menunggu" default="terbaru" dir="desc" :options="['terbaru' => 'Tanggal', 'nama' => 'Nama tim', 'sesi' => 'Sesi']" />@endif
                    <label for="filter-tim" class="sr-only">Filter tim</label>
                    <select id="filter-tim" class="input min-h-[44px] w-full min-w-0 py-1.5 text-sm sm:w-56" @change="change">
                        <option value="">Semua tim</option>
                        @foreach ($teams as $team)<option value="{{ $team->id }}">{{ $team->name }}</option>@endforeach
                    </select>
                </div>
                <p class="text-sm text-muted sm:text-right">Menunggu keputusan: <span class="tabular font-medium text-ink" x-text="count">{{ $pending->count() }}</span></p>
            </div>

            @if ($pending->isEmpty())
                <p class="border-t border-rule px-5 py-5 text-sm text-muted sm:px-6">Tidak ada log bimbingan yang menunggu.</p>
            @else
                {{-- Setujui sekaligus: kotak centang baris terhubung ke formulir ini lewat atribut form --}}
                <form id="setujui-terpilih" method="POST" action="{{ route('dosen.logbooks.approve-many') }}" data-confirm="Setujui semua log bimbingan yang dipilih?" data-confirm-label="Setujui" data-confirm-tone="positive"
                      class="flex flex-wrap items-center justify-between gap-3 border-t border-rule bg-sunken px-5 py-3 sm:px-6">
                    @csrf
                    <p class="text-sm text-muted"><span class="tabular font-medium text-ink" x-text="selected">0</span> log dipilih</p>
                    <button class="btn btn-primary btn-sm disabled:cursor-not-allowed disabled:opacity-50" :disabled="noneSelected" disabled title="Pilih log terlebih dahulu">
                        <x-heroicon-o-check class="h-4 w-4" /> Setujui pilihan
                    </button>
                </form>
                <table class="data-table min-w-0 w-full table-fixed border-t border-rule {{ $cells }} [&_tbody_tr:hover_td]:bg-transparent" @change="pick">
                    {{-- Layar < md: kolom Sesi, Tanggal, Catatan, Waktu pengajuan disembunyikan; isinya tampil di bawah nama tim --}}
                    <colgroup><col class="w-[3.25rem] md:w-[6%]"><col class="md:w-[16%]"><col class="max-md:hidden md:w-[7%]"><col class="max-md:hidden md:w-[13%]"><col class="max-md:hidden md:w-[29%]"><col class="max-md:hidden md:w-[13%]"><col class="w-[7rem] md:w-[16%]"></colgroup>
                    <thead class="{{ $greenHead }}"><tr>
                        <th><input type="checkbox" class="checkbox" data-select-all :checked="allSelected" aria-label="Pilih semua log yang tampil"></th>
                        <th>Nama tim</th><th class="max-md:hidden text-center">Sesi</th><th class="max-md:hidden">Tanggal</th><th class="max-md:hidden">Catatan bimbingan</th><th class="max-md:hidden">Waktu pengajuan</th><th class="text-center">Aksi</th>
                    </tr></thead>
                    <tbody data-sort-list>
                        @foreach ($pending as $log)
                            <tr x-data="disclosure" data-team="{{ $log->team_id }}" data-sort-item data-sort-terbaru="{{ $log->updated_at?->timestamp }}" data-sort-nama="{{ $log->team->name }}" data-sort-sesi="{{ $log->session_no }}" class="[&>td]:py-4 [&>td]:align-top">
                                <td class="!align-middle"><input type="checkbox" class="checkbox" form="setujui-terpilih" name="logbooks[]" value="{{ $log->id }}" data-select-row aria-label="Pilih log sesi {{ $log->session_no }} {{ $log->team->name }}"></td>
                                <td>
                                    <p class="font-semibold text-ink">{{ $log->team->name }}</p>
                                    <div class="mt-1.5 space-y-1.5 text-sm md:hidden">
                                        <p class="text-muted">Sesi <span class="tabular font-medium text-ink">{{ $log->session_no }}</span> · {{ $log->session_date->translatedFormat('j M Y') }}</p>
                                        <p class="whitespace-pre-line text-ink">{{ $log->activity }}</p>
                                        @if ($log->notes)<p class="text-caption text-muted"><span class="font-medium">Notes:</span> {!! \App\Support\Format::linkify($log->notes) !!}</p>@endif
                                        <p class="text-caption text-muted">Diajukan {{ $log->updated_at->translatedFormat('j M Y, H:i') }}</p>
                                    </div>
                                </td>
                                <td class="max-md:hidden text-center tabular text-ink">{{ $log->session_no }}</td>
                                <td class="max-md:hidden text-sm text-ink">{{ $log->session_date->translatedFormat('j M Y') }}</td>
                                <td class="max-md:hidden whitespace-pre-line text-sm text-ink">{{ $log->activity }}@if ($log->notes)<span class="mt-1.5 block text-caption text-muted"><span class="font-medium">Notes:</span> {!! \App\Support\Format::linkify($log->notes) !!}</span>@endif @if ($log->histories->where('event', 'revisi')->count())<span class="mt-1 block text-caption text-muted">Sudah {{ $log->histories->where('event', 'revisi')->count() }}× ditolak sebelumnya.</span>@endif</td>
                                <td class="max-md:hidden text-sm text-ink">{{ $log->updated_at->translatedFormat('j M Y, H:i') }}</td>
                                <td class="!align-middle">
                                    <div class="mx-auto flex max-w-[8rem] flex-col gap-2">
                                        <form method="POST" action="{{ route('dosen.logbooks.review', $log) }}" data-confirm="Setujui log sesi {{ $log->session_no }} {{ $log->team->name }}?" data-confirm-label="Setujui" data-confirm-tone="positive">
                                            @csrf
                                            <input type="hidden" name="decision" value="approve">
                                            <button class="btn btn-primary btn-sm w-full">Setujui</button>
                                        </form>
                                        <button type="button" class="btn btn-secondary btn-sm w-full text-bad-ink" @click="toggle">Tolak</button>
                                    </div>

                                    <x-modal width="sm:max-w-lg">
                                        <x-slot:heading>Tolak log sesi {{ $log->session_no }} · {{ $log->team->name }}</x-slot:heading>
                                        <form method="POST" action="{{ route('dosen.logbooks.review', $log) }}" class="space-y-4">
                                            @csrf
                                            <input type="hidden" name="decision" value="reject">
                                            <div>
                                                <label class="field-label" for="fb-{{ $log->id }}">Feedback untuk tim <span class="font-normal text-muted">(opsional)</span></label>
                                                <textarea id="fb-{{ $log->id }}" name="notes" rows="4" class="input" maxlength="3000" placeholder="Bagian yang perlu diperbaiki"></textarea>
                                            </div>
                                            <div class="flex justify-end gap-3 border-t border-rule pt-4">
                                                <button type="button" class="btn btn-ghost" @click="close">Batal</button>
                                                <button class="btn btn-danger" data-once>Kirim</button>
                                            </div>
                                        </form>
                                    </x-modal>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p x-show="empty" x-cloak class="border-t border-rule px-5 py-5 text-sm text-muted sm:px-6">Tim ini tidak memiliki log yang menunggu.</p>
            @endif
        </section>
    @endif
</x-layouts.app>
