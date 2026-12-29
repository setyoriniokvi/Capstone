{{-- Tab Dokumen: unggah atas nama tim (tanpa batas jadwal; dokumen yang sudah ada → revisi baru), ubah status review &
     feedback, Lihat / Unduh revisi terbaru, hapus permanen (semua revisi, juga di Google Drive bila tersinkron). --}}
<x-scroll-pager freeze="2">
    <table class="{{ $table }} min-w-[64rem]">
        <thead class="{{ $head }}"><tr><th>Tim</th><th>Dokumen</th><th class="text-center">Revisi</th><th>Diunggah</th><th>Status</th><th><span class="sr-only">Aksi</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $doc)
                @php $file = $doc->versions->first(); $docName = $doc->displayName(); @endphp
                <tr>
                    <td class="font-medium text-ink">{{ $doc->team?->name }}</td>
                    <td class="min-w-[12rem]"><p class="text-ink">{{ $doc->milestone?->name ?? $doc->typeLabel() }}</p>@if ($file)<p class="break-all text-caption text-muted">{{ $file->stored_name }}</p>@endif</td>
                    <td class="text-center tabular">{{ $file?->revision_no ?? '—' }}</td>
                    <td class="whitespace-nowrap tabular">{{ $date($file?->created_at) }}</td>
                    <td>
                        <x-badge :status="$doc->state === 'aktif' ? ($doc->review_status ?? 'dikumpulkan') : 'nonaktif'" :label="$doc->state === 'aktif' ? (\App\Models\Document::REVIEW_STATUSES[$doc->review_status] ?? 'Dikumpulkan') : 'Di Trash'" />
                    </td>
                    <td>
                        <div class="flex flex-wrap justify-end gap-2">
                            @if ($file && $doc->state === 'aktif')
                                <a href="{{ route('documents.download', $file) }}" target="_blank" rel="noopener" class="btn btn-secondary btn-sm"><x-heroicon-o-eye class="h-4 w-4" />Lihat</a>
                                <a download href="{{ route('documents.download', $file) }}" class="btn btn-secondary btn-sm"><x-heroicon-o-arrow-down-tray class="h-4 w-4" />Unduh</a>
                            @else
                                <button type="button" class="btn btn-secondary btn-sm disabled:cursor-not-allowed disabled:opacity-50" disabled title="Belum ada file"><x-heroicon-o-eye class="h-4 w-4" />Lihat</button>
                                <button type="button" class="btn btn-secondary btn-sm disabled:cursor-not-allowed disabled:opacity-50" disabled title="Belum ada file"><x-heroicon-o-arrow-down-tray class="h-4 w-4" />Unduh</button>
                            @endif
                            @include('admin.master-data._edit', ['title' => 'Ubah '.$docName, 'open' => old('_document') === (string) $doc->id, 'form' => 'admin.master-data._document-form', 'with' => ['document' => $doc]])
                            @include('admin.master-data._delete', ['action' => route('admin.master-data.documents.destroy', $doc), 'name' => $docName,
                                'warning' => "Hapus {$docName}? Semua revisi file ikut terhapus permanen, termasuk file di Google Drive bila sudah tersinkron."])
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
