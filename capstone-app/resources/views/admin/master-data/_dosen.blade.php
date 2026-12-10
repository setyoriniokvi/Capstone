{{-- Tab Dosen: ubah memakai formulir Data Dosen (admin/lecturers/_form), hapus = akun & seluruh datanya. --}}
<x-scroll-pager freeze="2">
    <table class="{{ $table }} min-w-[52rem]">
        <thead class="{{ $head }}"><tr><th>Kode</th><th>Nama</th><th>Peminatan</th><th>Status</th><th><span class="sr-only">Aksi</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $l)
                <tr>
                    <td class="code whitespace-nowrap">{{ $l->lecturerProfile?->lecturer_code ?? '—' }}</td>
                    <td class="min-w-[12rem]"><p class="font-medium text-ink">{{ $l->name }}</p><p class="text-caption text-muted">{{ $l->email }}</p></td>
                    <td>{{ $l->lecturerProfile?->specialization ?? '—' }}</td>
                    <td><x-badge :status="$l->periodActive() ? 'aktif' : 'nonaktif'" :label="$l->periodActive() ? 'Aktif' : 'Nonaktif'" /></td>
                    <td>
                        <div class="flex justify-end gap-2">
                            @include('admin.master-data._edit', ['title' => 'Ubah dosen · '.$l->name, 'open' => old('_lecturer') === (string) $l->id, 'form' => 'admin.lecturers._form',
                                'with' => ['lecturer' => $l, 'profile' => $l->lecturerProfile ?? new \App\Models\LecturerProfile, 'returnMasterData' => true]])
                            @include('admin.master-data._delete', ['action' => route('admin.master-data.lecturers.destroy', $l), 'name' => $l->name,
                                'warning' => "Hapus dosen {$l->name}? Seluruh datanya ikut terhapus: penilaian yang diisinya, topik dosen yang diusulkannya, penetapan pembimbing / penguji (plotting), kuota, dan profil dosen. Bila dosen ini juga terdaftar di periode lain, akunnya tetap ada dan hanya datanya di periode ini yang dihapus."])
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
