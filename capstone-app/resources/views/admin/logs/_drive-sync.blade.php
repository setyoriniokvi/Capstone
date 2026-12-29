{{-- Tab Log Sinkronisasi Drive di menu Log. Data: $versions, $counts, $driveEnabled, $documentService. --}}
{{-- Cari · Sort · Status (dropdown, beserta jumlahnya) di atas tabel; "Tampilkan [10] data" + ‹ 1 2 3 › di bawah.
     Centang per baris + pilih semua, lalu "Unggah ulang": hanya baris Gagal / Menunggu yang diproses (Alpine "driveRetry"). --}}
<section id="sinkronisasi" x-data="driveRetry" class="panel scroll-mt-6" aria-labelledby="drive-sinkron">
    <div class="panel-head">
        <h2 id="drive-sinkron" class="panel-title">Sinkronisasi Google Drive</h2>
        {{-- Kotak centang tabel terhubung lewat atribut form="unggah-ulang" (baris tabel punya formulir sendiri) --}}
        <form id="unggah-ulang" method="POST" action="{{ route('admin.documents.retry-many') }}">
            @csrf
            <button type="submit" class="btn btn-primary disabled:cursor-not-allowed disabled:opacity-50" data-once
                    @if ($driveEnabled) :disabled="nothingToRetry" title="Pilih dokumen berstatus Gagal atau Menunggu" @else disabled title="Integrasi Google Drive belum diaktifkan" @endif><x-heroicon-o-arrow-path class="h-5 w-5" />Unggah ulang</button>
        </form>
    </div>
    <div class="px-5 py-4 sm:px-6">
        <x-filter-bar :action="route('admin.logs.index').'#sinkronisasi'">
            <input type="hidden" name="tab" value="drive">
            <div class="min-w-[12rem] flex-1">
                <label class="field-label" for="q">Cari</label>
                <div class="flex gap-2">
                    <input id="q" name="q" value="{{ request('q') }}" class="input min-w-0 flex-1" placeholder="Nama file, pemilik, tim">
                    <x-sort-by mode="server" id="urut-dokumen" fragment="sinkronisasi" default="diunggah" dir="desc" :options="['diunggah' => 'Diunggah', 'nama' => 'Pemilik', 'tim' => 'Tim', 'kategori' => 'Kategori (Status)']" />
                </div>
            </div>
            <div>
                <label class="field-label" for="status">Status</label>
                <select id="status" name="status" class="input">
                    @foreach (['' => 'Semua', 'menunggu' => 'Menunggu', 'proses' => 'Proses', 'berhasil' => 'Berhasil', 'gagal' => 'Gagal', 'dilewati' => 'Dilewati'] as $k => $l)
                        <option value="{{ $k }}" @selected((string) request('status') === $k)>{{ $l }}{{ $k !== '' ? ' ('.($counts[$k] ?? 0).')' : ' ('.$counts->sum().')' }}</option>
                    @endforeach
                </select>
            </div>
        </x-filter-bar>
    </div>
    @if ($versions->isEmpty())
        <x-empty :title="request()->hasAny(['q', 'status']) ? 'Tidak ada dokumen yang cocok' : 'Belum ada dokumen'" icon="cloud-arrow-up" />
    @else
        <x-scroll-pager>
            <table class="data-table">
                <thead><tr><th class="w-12"><input type="checkbox" class="checkbox" data-select-all :checked="allSelected" @change="pick" aria-label="Pilih semua dokumen di halaman ini"></th><th>Diunggah</th><th>Pemilik</th><th>Tim</th><th>Dokumen</th><th>Revisi</th><th>Aksi Drive</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    @foreach ($versions as $v)
                        @php
                            $doc = $v->document;
                            // Revisi lama yang sudah tertimpa revisi lebih baru di Drive tidak disimpan lagi (server hanya transit).
                            $available = $documentService->source($v) !== null;
                        @endphp
                        <tr>
                            <td><input type="checkbox" class="checkbox" form="unggah-ulang" name="version_ids[]" value="{{ $v->id }}" data-select-row @if ($v->canRetrySync()) data-retryable @endif @change="pick" aria-label="Pilih {{ $v->stored_name }}"></td>
                            <td class="whitespace-nowrap text-sm">{{ $v->created_at->translatedFormat('j M H:i') }}</td>
                            <td><p class="font-medium">{{ $doc->owner->name }}</p><p class="text-caption text-muted">{{ $doc->owner_email }}</p></td>
                            <td>{{ $doc->team->name }}</td>
                            <td class="text-sm">@if ($available)<a download class="link" href="{{ route('documents.download', $v) }}">{{ $doc->typeLabel() }}</a>@else<span class="text-muted" title="Sudah ditimpa revisi yang lebih baru">{{ $doc->typeLabel() }} · tertimpa</span>@endif<p class="text-caption text-muted">{{ $v->stored_name }}</p></td>
                            <td class="tabular">r{{ $v->revision_no }}</td>
                            <td class="text-sm">{{ $v->sync_action === 'update' ? 'Perbarui file' : 'Buat file' }}@if ($doc->drive_file_id)<p class="code text-caption text-muted">{{ \Illuminate\Support\Str::limit($doc->drive_file_id, 14) }}</p>@endif</td>
                            <td><x-badge :status="$v->sync_status" />@if ($v->sync_error)<p class="mt-1 max-w-[16rem] text-caption text-muted">{{ $v->sync_error }}</p>@endif<p class="text-caption text-muted">{{ $v->sync_attempts }} percobaan</p></td>
                            <td class="text-right">
                                @if ($doc->state === 'trash')
                                    <form method="POST" action="{{ route('admin.documents.destroy', $doc) }}" data-confirm="Hapus permanen dokumen ini? Tindakan ini tidak dapat dibatalkan." data-confirm-label="Hapus permanen">@csrf @method('DELETE')<button class="btn btn-ghost btn-sm text-bad-ink">Hapus permanen</button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-scroll-pager>
    @endif
    <x-server-pager :paginator="$versions" id="per-halaman-dokumen" label="Halaman sinkronisasi dokumen" fragment="sinkronisasi" />
</section>
