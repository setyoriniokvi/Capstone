{{-- Log Perubahan Data (MasterDataLogger): setiap data mahasiswa / dosen yang dibuat, diubah, atau dihapus — waktu, data,
     kejadian, rincian sebelum → sesudah, dan pelakunya. Butuh $changeLog (paginator, parameter berawalan log_). --}}
@php
    $head = 'bg-brand-tint [&>tr>th]:border-0 [&>tr>th]:py-3.5 [&>tr>th]:text-sm [&>tr>th]:font-semibold [&>tr>th]:text-brand-deep';
    $show = fn ($v) => $v === null || $v === '' ? '—' : (is_array($v) ? implode(', ', $v) : (is_bool($v) ? ($v ? 'Ya' : 'Tidak') : (string) $v));
    $chip = 'whitespace-nowrap rounded-md border border-rule bg-sunken px-2 py-0.5 text-caption font-medium text-muted';
@endphp
<x-process-card card="log" title="Log Perubahan Data" :paginator="$changeLog" unit="perubahan" default="tanggal"
                :sorts="['tanggal' => 'Waktu', 'data' => 'Data', 'kategori' => 'Jenis data']"
                :filters="['kejadian' => ['label' => 'Kejadian', 'options' => \App\Models\MasterDataLog::EVENTS]]"
                placeholder="Nama, NIM / kode, jenis data, pelaku" empty="Belum ada perubahan data yang tercatat.">
    <table class="data-table w-full min-w-[60rem] border-t border-rule [&_td]:align-top [&_td]:text-sm [&_tbody_tr:hover_td]:bg-transparent">
        <thead class="{{ $head }}"><tr><th>Waktu</th><th>Data</th><th>Kejadian</th><th>Sebelum → sesudah</th><th>Oleh</th></tr></thead>
        <tbody>
            @foreach ($changeLog as $log)
                <tr>
                    <td class="whitespace-nowrap tabular">{{ $log->created_at?->translatedFormat('j M Y, H:i') ?? '—' }}</td>
                    <td class="min-w-[12rem]"><p class="font-medium text-ink">{{ $log->subject_label }}</p><p class="text-caption text-muted">{{ $log->entity }}@if ($log->description) · {{ $log->description }}@endif</p></td>
                    <td><span class="{{ $chip }}">{{ $log->eventLabel() }}</span></td>
                    <td class="min-w-[18rem]">
                        @if ($log->changes)
                            <ul class="space-y-0.5">
                                @foreach ($log->changes as $change)
                                    <li><span class="text-muted">{{ $change['label'] ?? $change['field'] }}:</span>
                                        @if ($log->event !== 'created')<span class="text-bad-ink line-through decoration-1">{{ $show($change['before'] ?? null) }}</span> → @endif<span class="text-ink">{{ $show($change['after'] ?? null) }}</span></li>
                                @endforeach
                            </ul>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td class="min-w-[9rem]">{{ $log->actor_label ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-process-card>
