{{-- Tab Log Bimbingan: tambah (atas nama tim), ubah isi & status, hapus. --}}
<x-scroll-pager freeze="2">
    <table class="{{ $table }} min-w-[60rem]">
        <thead class="{{ $head }}"><tr><th>Tim</th><th class="text-center">Sesi</th><th>Tanggal</th><th>Catatan bimbingan</th><th>Status</th><th><span class="sr-only">Aksi</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $log)
                <tr>
                    <td class="font-medium text-ink">{{ $log->team?->name }}</td>
                    <td class="text-center tabular">{{ $log->session_no }}</td>
                    <td class="whitespace-nowrap tabular">{{ $date($log->session_date, 'j M Y') }}</td>
                    <td class="min-w-[18rem]">{{ \Illuminate\Support\Str::limit($log->activity, 160) }}</td>
                    <td><x-badge :status="$log->status" /></td>
                    <td>
                        <div class="flex justify-end gap-2">
                            @include('admin.master-data._edit', ['title' => 'Ubah '.$log->displayName(), 'open' => old('_logbook') === (string) $log->id, 'form' => 'admin.master-data._logbook-form', 'with' => ['logbook' => $log]])
                            @include('admin.master-data._delete', ['action' => route('admin.master-data.logbooks.destroy', $log), 'name' => $log->displayName(),
                                'warning' => 'Hapus '.$log->displayName().'? Riwayat perubahan log ini ikut terhapus.'])
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
