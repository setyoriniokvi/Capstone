{{-- Tab Tim: nama, ketua & anggota, pembimbing, penguji (admin/master-data/_team-form); hapus = tim & seluruh datanya. --}}
<x-scroll-pager freeze="1">
    <table class="{{ $table }} min-w-[64rem]">
        <thead class="{{ $head }}"><tr><th>Nama tim</th><th>Anggota</th><th>Status registrasi</th><th>Pembimbing</th><th>Penguji</th><th><span class="sr-only">Aksi</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $t)
                <tr>
                    <td class="font-medium text-ink">{{ $t->name }}</td>
                    <td class="min-w-[14rem]">
                        @foreach ($t->members as $m)
                            <p>{{ $m->user?->name }} <span class="code text-caption text-muted">{{ $m->user?->nim }}</span>@if ($m->is_leader) <span class="{{ $chip }}">Ketua</span>@endif</p>
                        @endforeach
                    </td>
                    <td><x-badge :status="$t->status" /></td>
                    <td>{{ $t->supervisor?->lecturer?->name ?? '—' }}</td>
                    <td>{{ $t->examiner?->lecturer?->name ?? '—' }}</td>
                    <td>
                        <div class="flex justify-end gap-2">
                            @include('admin.master-data._edit', ['title' => 'Ubah tim · '.$t->name, 'open' => old('_team') === (string) $t->id, 'form' => 'admin.master-data._team-form', 'with' => ['team' => $t]])
                            @include('admin.master-data._delete', ['action' => route('admin.master-data.teams.destroy', $t), 'name' => $t->name,
                                'warning' => "Hapus {$t->name}? Seluruh data tim ikut terhapus: anggota, topik mandiri, dokumen, log bimbingan, penilaian, dan peer review. Akun mahasiswa tetap ada."])
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-scroll-pager>
