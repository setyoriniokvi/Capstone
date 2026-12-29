{{-- Menu "Report" dosen: tim bimbingan & tim uji yang belum / sudah mengumpulkan dokumen (hanya laporan).
     Baris filter: Cari · Sort · Status dokumen (bawaan "Belum mengumpulkan dokumen") — langsung di browser (Alpine "bulkApproval").
     Tabel: Nama tim (+ peran dosen) | Anggota | Dokumen (milestone yang sudah dibuka; merah = lewat deadline) | Jumlah bimbingan |
     Peer review | Lihat detail → kartu yang sama dengan Tim Bimbingan / Tim Uji (dosen/_team-detail).
     Butuh $rows, $docMilestones, $minLogbooks (Lecturer\TeamController@report). --}}
@php
    $greenHead = 'bg-brand-tint [&>tr>th]:border-0 [&>tr>th]:py-3.5 [&>tr>th]:text-sm [&>tr>th]:font-semibold [&>tr>th]:text-brand-deep';
    $emptyCell = 'text-center !align-middle text-muted';
    $jenisLabel = ['mandiri' => 'Topik Mandiri', 'dosen' => 'Topik Dosen'];
    $roleLabel = ['pembimbing' => 'Tim Bimbingan', 'penguji' => 'Tim Uji'];
    $statusFilter = request()->has('status') ? request('status') : 'belum';
@endphp
<x-layouts.app title="Report">
    <x-page-head title="Report" lede="Pengumpulan dokumen tim yang Anda bimbing dan uji pada periode aktif." />

    <section x-data="bulkApproval" data-page-size="10" data-sort-scope @sorted="apply" class="panel overflow-hidden" aria-label="Report tim bimbingan dan uji">
        <div class="flex flex-wrap items-end gap-3 px-5 py-4 sm:px-6">
            <div class="min-w-[12rem] flex-1">
                <label class="field-label" for="cari-report">Cari</label>
                <div class="flex gap-2">
                    <input id="cari-report" type="search" class="input min-w-0 flex-1" placeholder="Nama tim, anggota, NIM, dokumen" autocomplete="off" @input="search">
                    <x-sort-by id="urut-report" default="tim" :options="['tim' => 'Tim', 'bimbingan' => 'Jumlah bimbingan', 'peer' => 'Peer review', 'kategori' => 'Kategori (Status dokumen)']" />
                </div>
            </div>
            <div class="w-full sm:w-auto"><label class="field-label" for="status-dokumen">Status dokumen</label>
                <select id="status-dokumen" name="status" data-filter="status" class="input" @change="filter">
                    <option value="">Semua</option>
                    <option value="belum" @selected($statusFilter === 'belum')>Belum mengumpulkan dokumen</option>
                    <option value="sudah" @selected($statusFilter === 'sudah')>Sudah mengumpulkan dokumen</option>
                </select></div>
        </div>

        @if ($rows->isEmpty())
            <x-empty title="Belum ada tim bimbingan atau tim uji" icon="user-group" />
        @else
            <x-scroll-pager freeze="1">
                <table class="data-table w-full min-w-[66rem] border-t border-rule [&_td]:align-top">
                    <thead class="{{ $greenHead }}">
                        <tr><th>Nama tim</th><th>Anggota</th><th>Dokumen</th><th>Jumlah bimbingan</th><th>Peer review</th><th><span class="sr-only">Aksi</span></th></tr>
                    </thead>
                    <tbody data-sort-list>
                        @foreach ($rows as $row)
                            @php
                                $team = $row['team'];
                                // Kartu detail mengikuti peran dosen di tim ini (pembimbing didahulukan bila keduanya)
                                $role = $row['roles']->first();
                                $peer = $team->peer_summary;
                                $enough = $team->approved_logbooks >= $minLogbooks;
                                $search = mb_strtolower(implode(' ', [$team->name, $team->members->map(fn ($m) => $m->user->name.' '.$m->user->nim)->implode(' '),
                                    $row['missing']->concat($row['submitted'])->pluck('name')->implode(' ')]));
                            @endphp
                            <tr x-data="registrationForm" data-team="{{ $team->id }}" data-search="{{ $search }}" data-filter-status="{{ $row['status'] }}"
                                data-sort-item data-sort-tim="{{ $team->name }}" data-sort-bimbingan="{{ $team->approved_logbooks }}" data-sort-peer="{{ $peer['done'] }}"
                                data-sort-kategori="{{ ['belum' => 'Belum', 'sudah' => 'Sudah'][$row['status']] ?? '' }}">
                                <td>
                                    <p class="font-medium text-ink">{{ $team->name }}</p>
                                    <p class="text-caption text-muted">{{ $row['roles']->map(fn ($r) => $roleLabel[$r])->implode(' & ') }}</p>
                                </td>
                                <td class="text-sm">
                                    <ul class="space-y-1">
                                        @foreach ($team->members as $member)
                                            <li class="text-ink">{{ $member->user->name }}@if ($member->is_leader) <span class="inline-block whitespace-nowrap rounded-md bg-brand-tint px-1.5 py-0.5 text-caption font-medium text-brand-deep">Ketua</span>@endif</li>
                                        @endforeach
                                    </ul>
                                </td>
                                @if ($row['status'] === '')
                                    <td class="{{ $emptyCell }}" title="Belum ada milestone dokumen yang dibuka">-</td>
                                @else
                                    <td class="text-sm">
                                        <ul class="space-y-2.5">
                                            @foreach ($row['missing'] as $m)
                                                @php $late = $m->due_at->isPast(); @endphp
                                                <li><span class="mr-1.5 font-medium text-ink">{{ $m->name }}</span><x-badge status="belum" label="Belum dikumpulkan" />
                                                    <p class="text-caption {{ $late ? 'text-bad-ink' : 'text-muted' }}">{{ $late ? 'Lewat deadline' : 'Deadline' }} {{ $m->due_at->translatedFormat('j M Y, H:i') }}</p></li>
                                            @endforeach
                                            @foreach ($row['submitted'] as $m)
                                                <li><span class="mr-1.5 font-medium text-ink">{{ $m->name }}</span><x-badge status="diterima" label="Sudah dikumpulkan" /></li>
                                            @endforeach
                                        </ul>
                                    </td>
                                @endif
                                <td class="whitespace-nowrap text-sm">
                                    <p class="tabular text-ink">{{ $team->approved_logbooks }}/{{ $minLogbooks }} sesi</p>
                                    <p class="mt-0.5 text-caption {{ $enough ? 'text-ok-ink' : 'text-muted' }}">{{ $enough ? 'Syarat minimal terpenuhi' : 'Belum memenuhi minimal' }}</p>
                                </td>
                                <td class="whitespace-nowrap text-sm">
                                    @if ($peer['total'] > 0 && $peer['done'] >= $peer['total'])<x-badge status="lengkap" label="Sudah lengkap" />@else<x-badge status="belum" label="Belum lengkap" />@endif
                                    <p class="mt-1 text-caption tabular text-muted">{{ $peer['done'] }}/{{ $peer['total'] }} anggota mengisi</p>
                                </td>
                                <td class="text-right !align-middle">
                                    <button type="button" class="btn btn-secondary btn-sm whitespace-nowrap" @click="open" :aria-expanded="expanded">Lihat detail<span class="sr-only"> {{ $team->name }}</span></button>
                                    @include('dosen._team-detail')
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-scroll-pager>
            <p x-show="empty" x-cloak class="border-t border-rule px-5 py-5 text-sm text-muted sm:px-6">Tidak ada tim yang cocok dengan pencarian atau filter.</p>
            <x-client-pager id="per-halaman-report" label="Halaman report tim" />
        @endif
    </section>
</x-layouts.app>
