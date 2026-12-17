{{-- Penilaian dosen: kolom cari nama tim (langsung di browser, Alpine "tableSearch": satu baris ber-data-search per tim),
     di bawahnya tab per bentuk penilaian yang menjadi wewenang dosen (angka = tim yang belum lengkap dinilai; ?komponen=).
     Kartu tab aktif: judul bentuk penilaian + jendela penilaian, lalu daftar tim — Tim · Anggota · Jenis topik · Peran · Status · Nilai (total penilaian final dosen ini) · tombol Nilai.
     Kartu menu utama: tabel pas selebar kartu — kolom persen, judul putih bergaris bawah, teks membungkus — tanpa scroll samping. --}}
@php
    $jenisLabel = ['mandiri' => 'Topik Mandiri', 'dosen' => 'Topik Dosen'];
    $label = fn (string $component) => config("capstone.components.{$component}.label");
    $num = fn ($v) => number_format((float) $v, 2, ',', '');
@endphp
<x-layouts.app title="Penilaian">
    <x-page-head title="Penilaian berbasis rubrik">
        <x-slot:actions>
            @if (in_array('pembimbing', auth()->user()->lecturerRoles(), true))
                {{-- Pembimbing: penyesuaian nilai akhir mahasiswa bimbingan --}}
                <a href="{{ route('dosen.adjustments.index') }}" class="btn btn-secondary"><x-heroicon-o-adjustments-horizontal class="h-5 w-5" />Penyesuaian Nilai</a>
            @endif
            {{-- Semua dosen: popup pilih kelas → unduh nilai seluruh mahasiswa kelas itu (format template iGadis) --}}
            <div x-data="disclosure">
                <button type="button" class="btn btn-secondary" @click="toggle" :aria-expanded="expanded"><x-heroicon-o-arrow-down-tray class="h-5 w-5" />Ekspor iGadis</button>
                <x-modal width="sm:max-w-md">
                    <x-slot:heading>Ekspor nilai iGadis</x-slot:heading>
                    @if ($igadisClasses->isEmpty())
                        <p class="text-sm text-muted">Belum ada mahasiswa berkelas pada tim yang diterima di periode ini.</p>
                    @else
                        <form method="GET" action="{{ route('dosen.recap.export') }}" class="space-y-4">
                            <input type="hidden" name="mode" value="igadis">
                            <x-field label="Kelas" name="kelas" required hint="Nilai seluruh mahasiswa kelas ini diunduh dalam format template iGadis. Nilai yang belum lengkap dikosongkan.">
                                <select id="kelas" name="kelas" class="input" required>
                                    <option value="" selected disabled>Pilih kelas</option>
                                    @foreach ($igadisClasses as $option)<option value="{{ $option }}">{{ $option }}</option>@endforeach
                                </select>
                            </x-field>
                            <div class="flex justify-end gap-3 border-t border-rule pt-4">
                                <button type="button" class="btn btn-ghost" @click="close">Batal</button>
                                <button class="btn btn-primary"><x-heroicon-o-arrow-down-tray class="h-5 w-5" />Ekspor</button>
                            </div>
                        </form>
                    @endif
                </x-modal>
            </div>
        </x-slot:actions>
    </x-page-head>
    @error('export')<p class="mb-4 rounded-lg border border-bad-line bg-bad-tint px-4 py-3 text-sm text-bad-ink" role="alert">{{ $message }}</p>@enderror

    @if ($components->isEmpty())
        <section class="panel"><x-empty title="Belum ada tim untuk dinilai" icon="pencil-square">Tim muncul setelah admin melakukan plotting.</x-empty></section>
    @else
    <div x-data="tableSearch">
        <form method="GET" action="{{ route('dosen.assessments.index') }}" @submit.prevent="apply" class="mb-4" role="search">
            <input type="hidden" name="komponen" value="{{ $active }}">
            <div class="flex gap-2">
                <div class="relative min-w-0 flex-1">
                    <x-heroicon-o-magnifying-glass class="pointer-events-none absolute left-4 top-1/2 h-5 w-5 -translate-y-1/2 text-muted" />
                    <label for="cari-penilaian" class="sr-only">Cari nama tim</label>
                    <input id="cari-penilaian" x-ref="query" type="search" name="q" value="{{ request('q') }}" @input="search" class="input min-h-[48px] rounded-xl pl-12" placeholder="Cari nama tim" autocomplete="off">
                </div>
                <x-sort-by tall target="#daftar-penilaian" id="urut-penilaian" default="tim" :options="['tim' => 'Tim', 'terbaru' => 'Tanggal', 'nilai' => 'Nilai', 'kategori' => 'Kategori (Status penilaian)']" />
            </div>
        </form>

        {{-- Tab bentuk penilaian: sama lebar, memenuhi kartu --}}
        <section class="panel mb-6 p-2" aria-label="Bentuk penilaian">
            <nav class="flex flex-wrap gap-1">
                @foreach ($components as $component)
                    <a href="{{ route('dosen.assessments.index', ['komponen' => $component]) }}" @if ($active === $component) aria-current="page" @endif
                       class="flex min-h-[44px] flex-1 items-center justify-center gap-2 rounded-lg px-4 text-center text-sm font-medium {{ $active === $component ? 'bg-brand-tint text-brand-deep' : 'text-muted hover:bg-sunken hover:text-ink' }}">
                        {{ $label($component) }}
                        @if ($pendingCounts[$component] ?? 0)<span class="rounded-full bg-bad-ink px-2 text-caption font-semibold leading-5 text-white tabular" title="{{ $pendingCounts[$component] }} tim belum lengkap dinilai">{{ $pendingCounts[$component] }}</span>@endif
                    </a>
                @endforeach
            </nav>
        </section>

        <section id="daftar-penilaian" data-sort-scope class="panel overflow-hidden" aria-labelledby="judul-komponen">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-5 py-4 sm:px-6">
                <h2 id="judul-komponen" class="text-lg font-semibold text-ink">{{ $label($active) }}</h2>
                @if ($window)
                    <p class="text-sm {{ $window->isOpen() && ! $window->isOverdue() ? 'text-ok-ink' : ($window->isOverdue() ? 'text-warn-ink' : 'text-muted') }}">
                        {{ $window->statusLabel() }} · {{ $window->opens_at->translatedFormat('j M') }} – {{ $window->due_at->translatedFormat('j M Y, H:i') }}
                    </p>
                @else
                    <p class="text-sm text-muted">Jendela penilaian belum diatur</p>
                @endif
            </div>
            <table class="data-table min-w-0 w-full table-fixed border-t border-rule [&_tbody_tr:hover_td]:bg-transparent [&_td]:break-words [&_th]:whitespace-normal">
                {{-- Layar < md: kolom Anggota, Jenis Topik, Peran, Status disembunyikan; isinya tampil di bawah nama tim --}}
                <colgroup><col class="md:w-[16%]"><col class="max-md:hidden md:w-[22%]"><col class="max-md:hidden md:w-[13%]"><col class="max-md:hidden md:w-[12%]"><col class="max-md:hidden md:w-[14%]"><col class="w-[5.5rem] md:w-[11%]"><col class="w-[5rem] md:w-[12%]"></colgroup>
                <thead>
                    <tr class="[&>th]:border-b [&>th]:border-rule [&>th]:py-4 [&>th]:text-base [&>th]:font-semibold [&>th]:text-ink">
                        <th>Tim</th><th class="max-md:hidden">Anggota</th><th class="max-md:hidden">Jenis Topik</th><th class="max-md:hidden">Peran</th><th class="max-md:hidden">Status</th><th class="!text-center">Nilai</th><th><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody data-sort-list>
                    @foreach ($rows as $row)
                        @php $team = $row['team']; @endphp
                        <tr data-sort-item data-sort-tim="{{ $team->name }}" data-sort-terbaru="{{ $team->created_at?->timestamp }}" data-sort-nilai="{{ $scores[$team->id] ?? '' }}" data-sort-kategori="{{ $row['done'] ? 'Sudah dinilai' : 'Belum dinilai' }}" data-search="{{ mb_strtolower($team->name) }}" class="[&>td]:py-4 [&>td]:align-top">
                            <td>
                                <p class="font-semibold text-ink">{{ $team->name }}</p>
                                <div class="mt-2 space-y-2 md:hidden">
                                    <ul class="space-y-1">
                                        @foreach ($team->members as $member)
                                            <li class="text-sm text-ink">{{ $member->user->name }} @if ($member->is_leader)<span class="inline-block whitespace-nowrap rounded-md bg-brand-tint px-1.5 py-0.5 text-caption font-medium text-brand-deep">Ketua</span>@endif</li>
                                        @endforeach
                                    </ul>
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @if ($team->finalTopic)<span class="rounded border border-rule bg-sunken px-1.5 py-0.5 text-caption font-medium text-muted">{{ $jenisLabel[$team->finalTopic->source] ?? ucfirst($team->finalTopic->source) }}</span>@endif
                                        <span class="text-caption capitalize text-muted">{{ $row['role'] }}</span>
                                    </div>
                                    @if ($row['done'])<x-badge status="final" label="Sudah dinilai" />@else<x-badge status="belum" label="Belum dinilai" />@endif
                                </div>
                            </td>
                            <td class="max-md:hidden">
                                <ul class="space-y-1">
                                    @foreach ($team->members as $member)
                                        <li class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm">
                                            <span class="text-ink">{{ $member->user->name }}</span>
                                            @if ($member->is_leader)<span class="rounded-md bg-brand-tint px-1.5 py-0.5 text-caption font-medium text-brand-deep inline-block whitespace-nowrap">Ketua</span>@endif
                                        </li>
                                    @endforeach
                                </ul>
                            </td>
                            <td class="max-md:hidden">
                                @if ($team->finalTopic)
                                    <span class="rounded border border-rule bg-sunken px-1.5 py-0.5 text-caption font-medium text-muted">{{ $jenisLabel[$team->finalTopic->source] ?? ucfirst($team->finalTopic->source) }}</span>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td class="max-md:hidden capitalize text-ink">{{ $row['role'] }}</td>
                            <td class="max-md:hidden">@if ($row['done'])<x-badge status="final" label="Sudah dinilai" />@else<x-badge status="belum" label="Belum dinilai" />@endif</td>
                            {{-- Rata tengah, dan setinggi tombol Nilai di sebelahnya agar sejajar --}}
                            <td class="tabular">
                                <div class="flex min-h-[36px] flex-wrap items-center justify-center">
                                    @if (isset($scores[$team->id]))
                                        <span class="font-semibold text-ink">{{ $num($scores[$team->id]) }}</span><span class="whitespace-nowrap text-sm text-muted">&nbsp;/ 100</span>
                                    @else
                                        <span class="text-muted">-</span>
                                    @endif
                                </div>
                            </td>
                            <td class="text-center"><a href="{{ route('dosen.assessments.edit', [$team, $active]) }}" class="btn btn-secondary btn-sm w-full max-w-[8rem]">Nilai<span class="sr-only"> {{ $label($active) }} {{ $team->name }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div x-show="empty" x-cloak>
                <x-empty title="Tidak ada tim yang cocok" icon="pencil-square">Ubah kata kunci pencarian.</x-empty>
            </div>
        </section>
    </div>
    @endif
</x-layouts.app>
