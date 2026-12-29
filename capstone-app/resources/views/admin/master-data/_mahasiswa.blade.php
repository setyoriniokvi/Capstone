{{-- Tab Mahasiswa: ubah memakai formulir Data Mahasiswa (admin/students/_form), hapus = akun & seluruh datanya. --}}
<x-scroll-pager freeze="2">
    <table class="{{ $table }} min-w-[56rem]">
        <thead class="{{ $head }}"><tr><th>NIM</th><th>Nama</th><th>Kelas</th><th>Tim</th><th>Status</th><th><span class="sr-only">Aksi</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $s)
                @php $membership = $s->memberships->first(); @endphp
                <tr>
                    <td class="code whitespace-nowrap">{{ $s->nim ?? '—' }}</td>
                    <td class="min-w-[12rem]"><p class="font-medium text-ink">{{ $s->name }}</p><p class="text-caption text-muted">{{ $s->email }}</p></td>
                    <td class="code whitespace-nowrap">{{ $s->class_name ?? '—' }}</td>
                    <td>{{ $membership?->team?->name ?? '—' }}</td>
                    <td><x-badge :status="$s->periodActive() ? 'aktif' : 'nonaktif'" :label="$s->periodActive() ? 'Aktif' : 'Nonaktif'" /></td>
                    <td>
                        <div class="flex justify-end gap-2">
                            @include('admin.master-data._edit', ['title' => 'Ubah mahasiswa · '.$s->name, 'open' => old('_student') === (string) $s->id, 'form' => 'admin.students._form', 'with' => ['student' => $s, 'returnMasterData' => true]])
                            @include('admin.master-data._delete', ['action' => route('admin.master-data.students.destroy', $s), 'name' => $s->name,
                                'warning' => "Hapus mahasiswa {$s->name}? Seluruh datanya ikut terhapus: keanggotaan tim, dokumen yang dimilikinya, log bimbingan yang dibuatnya, peer review, dan penyesuaian nilai. Bila mahasiswa ini juga terdaftar di periode lain, akunnya tetap ada dan hanya datanya di periode ini yang dihapus."])
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
