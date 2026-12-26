{{-- Report & Reminder, tab Mahasiswa (hanya laporan, tanpa kirim reminder). Butuh $students dari
     PendingWork::incompleteStudentWork. Baris filter: Cari · Sort · Belum · Status — semuanya di browser
     (Alpine "bulkApproval" + <x-sort-by>), lalu "Tampilkan [10] data" + ‹ 1 2 3 ›.
     Tabel: Mahasiswa (+ kontak) | Tim | Dokumen belum dikumpulkan (milestone Dokumen yang sudah dibuka; merah = lewat deadline) |
     Peer review (rekan dinilai / jumlah rekan) | Status. Sel kosong = "-" di tengah. --}}
@php
    $greenHead = 'bg-brand-tint [&>tr>th]:border-0 [&>tr>th]:py-3.5 [&>tr>th]:text-sm [&>tr>th]:font-semibold [&>tr>th]:text-brand-deep';
    $emptyCell = 'text-center !align-middle text-muted';
@endphp
<section x-data="bulkApproval" data-page-size="10" data-sort-scope @sorted="apply" class="panel overflow-hidden" aria-label="Report mahasiswa">
    <div class="flex flex-wrap items-end gap-3 px-5 py-4 sm:px-6">
        <div class="min-w-[12rem] flex-1">
            <label class="field-label" for="cari-mahasiswa">Cari</label>
            <div class="flex gap-2">
                <input id="cari-mahasiswa" type="search" class="input min-w-0 flex-1" placeholder="Nama mahasiswa, NIM, email, tim" autocomplete="off" @input="search">
                <x-sort-by id="urut-report-mahasiswa" default="nama" :options="['nama' => 'Mahasiswa', 'tim' => 'Tim', 'kategori' => 'Kategori (Status)']" />
            </div>
        </div>
        <div><label class="field-label" for="kekurangan">Belum</label>
            <select id="kekurangan" name="kekurangan" data-filter="kekurangan" class="input" @change="filter">
                <option value="">Semua</option>
                <option value="dokumen" @selected(request('kekurangan') === 'dokumen')>Mengumpulkan dokumen</option>
                <option value="peer" @selected(request('kekurangan') === 'peer')>Mengisi peer review</option>
            </select></div>
        <div><label class="field-label" for="status-mahasiswa">Status</label>
            <select id="status-mahasiswa" name="status" data-filter="status" class="input" @change="filter">
                <option value="">Semua</option>
                <option value="belum" @selected(request('status', 'belum') === 'belum')>Belum lengkap</option>
                <option value="lengkap" @selected(request('status') === 'lengkap')>Lengkap</option>
            </select></div>
    </div>

    @if ($students->isEmpty())
        <x-empty title="Belum ada mahasiswa di tim yang diterima" icon="users">Mahasiswa tampil setelah registrasi timnya diterima.</x-empty>
    @else
        <x-scroll-pager freeze="1">
            <table class="data-table w-full min-w-[60rem] border-t border-rule [&_td]:align-top">
                <thead class="{{ $greenHead }}">
                    <tr><th>Mahasiswa</th><th>Tim</th><th>Dokumen belum dikumpulkan</th><th>Peer review</th><th>Status</th></tr>
                </thead>
                <tbody data-sort-list>
                    @foreach ($students as $row)
                        @php
                            $s = $row['student'];
                            $peerMissing = $row['peer_done'] < $row['peer_total'];
                            $lacks = collect([$row['documents']->isNotEmpty() ? 'dokumen' : null, $peerMissing ? 'peer' : null])->filter()->implode('|');
                            $search = mb_strtolower(implode(' ', [$s->name, $s->nim, $s->email, $row['team']->name]));
                        @endphp
                        <tr data-team="{{ $s->id }}" data-search="{{ $search }}" data-sort-item data-sort-nama="{{ $s->name }}" data-sort-tim="{{ $row['team']->name }}"
                            data-sort-kategori="{{ $row['complete'] ? 'Lengkap' : 'Belum lengkap' }}"
                            data-filter-kekurangan="{{ $lacks }}" data-filter-status="{{ $row['complete'] ? 'lengkap' : 'belum' }}">
                            <td>
                                <p class="font-medium text-ink">{{ $s->name }}@if ($row['leader']) <span class="whitespace-nowrap rounded-md border border-rule bg-sunken px-1.5 py-0.5 text-caption font-medium text-muted">Ketua</span>@endif</p>
                                <p class="code text-caption text-muted">{{ $s->nim ?: '—' }}</p>
                                <p class="text-caption text-muted">{{ $s->email }}</p>
                            </td>
                            <td class="text-sm text-ink">{{ $row['team']->name }}</td>
                            @if ($row['documents']->isEmpty())
                                <td class="{{ $emptyCell }}">-</td>
                            @else
                                <td class="text-sm">
                                    @foreach ($row['documents'] as $m)
                                        <p class="{{ $m->due_at->isPast() ? 'text-bad-ink' : 'text-ink' }}">{{ $m->name }}
                                            <span class="whitespace-nowrap text-caption {{ $m->due_at->isPast() ? '' : 'text-muted' }}">({{ $m->due_at->isPast() ? 'lewat deadline' : 'deadline' }} {{ $m->due_at->translatedFormat('j M Y, H:i') }})</span></p>
                                    @endforeach
                                </td>
                            @endif
                            @if ($row['peer_total'] === 0)
                                <td class="{{ $emptyCell }}">-</td>
                            @else
                                <td class="whitespace-nowrap text-sm">
                                    @if ($peerMissing)<x-badge status="belum" label="Belum lengkap" />@else<x-badge status="lengkap" label="Sudah diisi" />@endif
                                    <p class="mt-1 text-caption tabular text-muted">{{ $row['peer_done'] }}/{{ $row['peer_total'] }} rekan dinilai</p>
                                </td>
                            @endif
                            <td class="whitespace-nowrap">
                                @if ($row['complete'])<x-badge status="lengkap" label="Lengkap" />@else<x-badge status="belum" label="Belum lengkap" />@endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-scroll-pager>
        <p x-show="empty" x-cloak class="border-t border-rule px-5 py-5 text-sm text-muted sm:px-6">Tidak ada mahasiswa yang cocok dengan pencarian atau filter.</p>
        <x-client-pager id="per-halaman-mahasiswa" label="Halaman report mahasiswa" />
    @endif
</section>
