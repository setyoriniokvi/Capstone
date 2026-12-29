{{-- Tab Peer Review (hanya dilihat): per penilai → yang dinilai, rata-rata skor seluruh aspek. --}}
<x-scroll-pager freeze="1">
    <table class="{{ $table }} min-w-[52rem]">
        <thead class="{{ $head }}"><tr><th>Tim</th><th>Penilai</th><th>Dinilai</th><th class="text-center">Aspek dinilai</th><th class="text-center">Rata-rata skor</th><th>Waktu</th></tr></thead>
        <tbody>
            @foreach ($rows as $r)
                <tr>
                    <td class="font-medium text-ink">{{ $r->team?->name }}</td>
                    <td>{{ $r->reviewer?->name }}</td>
                    <td>{{ $r->reviewee?->name }}</td>
                    <td class="text-center tabular">{{ $r->aspects }}</td>
                    <td class="text-center tabular">{{ number_format($r->average, 2, ',', '') }}</td>
                    <td class="whitespace-nowrap tabular">{{ $date($r->at) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
