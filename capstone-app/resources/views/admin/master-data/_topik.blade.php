{{-- Tab Topik: topik dosen (formulir bank topik admin/topics/_lecturer-form, Alpine "topicForm"; langsung terbit) dan topik
     mandiri (admin/master-data/_independent-form: tambah = menunggu approval, ubah isi tanpa mengubah status). Hapus topik
     dosen = sama seperti Bank Topik (tim terdampak diberi notifikasi); hapus topik mandiri = topik final tim ikut dikosongkan. --}}
<div x-data="topicForm" data-add-label="Tambah ke bank topik"
     data-open="{{ $errors->any() && old('_form_action') ? 'true' : 'false' }}"
     data-store="{{ route('admin.lecturer-topics.store') }}"
     data-action="{{ old('_form_action', route('admin.lecturer-topics.store')) }}"
     data-editing="{{ old('_form_editing', '') }}">
    @include('admin.topics._lecturer-form', ['returnMasterData' => true])
    <div class="flex flex-wrap justify-end gap-2 border-t border-rule px-5 py-3 sm:px-6">
        <button type="button" class="btn btn-secondary btn-sm" @click="add"><x-heroicon-o-plus class="h-4 w-4" /> Tambah topik dosen</button>
        <div x-data="registrationForm" data-open="{{ $errors->any() && old('_topic') === 'baru' ? 'true' : 'false' }}">
            <button type="button" class="btn btn-secondary btn-sm" @click="open" :aria-expanded="expanded"><x-heroicon-o-plus class="h-4 w-4" /> Tambah topik mandiri</button>
            <x-modal width="sm:max-w-2xl">
                <x-slot:heading>Tambah topik mandiri</x-slot:heading>
                @include('admin.master-data._independent-form', ['topic' => new \App\Models\Topic(['source' => 'mandiri'])])
            </x-modal>
        </div>
    </div>
    <x-scroll-pager freeze="1">
        <table class="{{ $table }} min-w-[60rem]">
            <thead class="{{ $head }}"><tr><th>Judul topik</th><th>Jenis</th><th>Tim / dosen pengusul</th><th>Objek</th><th>Status</th><th><span class="sr-only">Aksi</span></th></tr></thead>
            <tbody>
                @foreach ($rows as $topic)
                    @php $isLecturer = $topic->source === 'dosen'; @endphp
                    <tr>
                        <td class="min-w-[16rem] font-medium text-ink">{{ $topic->title }}</td>
                        <td><span class="{{ $chip }}">{{ $isLecturer ? 'Topik Dosen' : 'Topik Mandiri' }}</span></td>
                        <td>{{ $isLecturer ? ($topic->proposers->pluck('name')->implode(', ') ?: $topic->lecturer?->name) : $topic->team?->name }}</td>
                        <td>{{ $topic->object ?: '—' }}</td>
                        <td><x-badge :status="$topic->status" /></td>
                        <td>
                            <div class="flex justify-end gap-2">
                                @if ($isLecturer)
                                    <button type="button" class="btn btn-secondary btn-sm" @click="edit"
                                            data-topic="{{ json_encode(['action' => route('admin.lecturer-topics.update', $topic), 'title' => $topic->title, 'description' => $topic->description, 'competencies' => $topic->competencies, 'prodi' => $topic->prodi_codes ?? [], 'specializations' => $topic->specializations ?? [], 'object' => $topic->object, 'quota' => $topic->quota, 'lecturer' => $topic->lecturer_id, 'primary' => null, 'proposers' => $topic->proposers->pluck('id')->reject(fn ($id) => $id === $topic->lecturer_id)->values()]) }}">
                                        <x-heroicon-o-pencil-square class="h-4 w-4" />Ubah
                                    </button>
                                @else
                                    @include('admin.master-data._edit', ['title' => 'Ubah topik mandiri · '.$topic->team?->name, 'open' => old('_topic') === (string) $topic->id, 'form' => 'admin.master-data._independent-form', 'with' => ['topic' => $topic]])
                                @endif
                                @include('admin.master-data._delete', ['action' => route('admin.master-data.topics.destroy', $topic), 'name' => $topic->title,
                                    'warning' => $isLecturer
                                        ? "Hapus topik dosen “{$topic->title}”? Lamaran tim pada topik ini ikut terhapus dan tim yang memakainya sebagai topik final diberi notifikasi."
                                        : "Hapus topik mandiri “{$topic->title}”? Topik final tim yang memakai topik ini ikut dikosongkan."])
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-scroll-pager>
</div>
