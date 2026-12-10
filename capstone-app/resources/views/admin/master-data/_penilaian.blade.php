{{-- Tab Penilaian (hanya dilihat): penilaian dosen per tim & bentuk penilaian; Lihat = halaman penilaian (lihat saja). --}}
<x-scroll-pager freeze="1">
    <table class="{{ $table }} min-w-[56rem]">
        <thead class="{{ $head }}"><tr><th>Tim</th><th>Bentuk penilaian</th><th>Penilai</th><th>Status</th><th>Diperbarui</th><th><span class="sr-only">Aksi</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $a)
                <tr>
                    <td class="font-medium text-ink">{{ $a->team?->name }}</td>
                    <td>{{ config("capstone.components.{$a->component}.label", $a->component) }}</td>
                    <td><p class="text-ink">{{ $a->assessor?->name }}</p><p class="text-caption text-muted">{{ ucfirst($a->assessor_role) }}</p></td>
                    <td><x-badge :status="$a->status === 'final' ? 'final' : 'draft'" :label="$a->status === 'final' ? 'Final' : 'Draft'" /></td>
                    <td class="whitespace-nowrap tabular">{{ $date($a->updated_at) }}</td>
                    <td class="text-right">
                        @if ($a->team && config("capstone.components.{$a->component}"))
                            <a href="{{ route('admin.monitoring.assessment', [$a->team, $a->component, 'penilai' => $a->assessor_role]) }}" class="btn btn-secondary btn-sm"><x-heroicon-o-eye class="h-4 w-4" />Lihat</a>
                        @else
                            <button type="button" class="btn btn-secondary btn-sm disabled:cursor-not-allowed disabled:opacity-50" disabled title="Bentuk penilaian sudah tidak ada"><x-heroicon-o-eye class="h-4 w-4" />Lihat</button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
