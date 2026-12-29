{{-- Formulir tim Master Data: nama, ketua & anggota (pilihan: anggota tim ini + mahasiswa aktif yang belum bertim),
     pembimbing & penguji (opsional, dosen berbeda). Butuh $team, $students, $teamSize, $lecturers. --}}
@php
    $key = $team->exists ? (string) $team->id : 'baru';
    $mine = $errors->any() && old('_team') === $key;
    $members = $team->exists ? $team->members->sortByDesc('is_leader') : collect();
    $current = $members->pluck('user_id')->values();
    $choices = $members->pluck('user')->filter()->merge($students)->unique('id')->sortBy('name');
    $supervisor = $mine ? old('supervisor_id') : $team->supervisor?->lecturer_id;
    $examiner = $mine ? old('examiner_id') : $team->examiner?->lecturer_id;
    $star = '<span class="text-bad-ink" aria-hidden="true"> *</span>';
@endphp
<form method="POST" action="{{ $team->exists ? route('admin.master-data.teams.update', $team) : route('admin.master-data.teams.store') }}" class="space-y-4">
    @csrf
    @if ($team->exists) @method('PUT') @endif
    <input type="hidden" name="_team" value="{{ $key }}">
    <div>
        <label class="field-label" for="md-team-name-{{ $key }}">Nama tim{!! $star !!}</label>
        <input id="md-team-name-{{ $key }}" name="name" class="input" value="{{ $mine ? old('name') : $team->name }}" required maxlength="100">
        @if ($mine)@error('name')<p class="field-error">{{ $message }}</p>@enderror @endif
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
        @for ($i = 0; $i < $teamSize['max']; $i++)
            @php $selected = $mine ? old("members.$i") : $current->get($i); $required = $i < $teamSize['min']; @endphp
            <div>
                <label class="field-label" for="md-member-{{ $key }}-{{ $i }}">{{ $i === 0 ? 'Ketua' : 'Anggota '.($i + 1) }}{!! $required ? $star : ' <span class="font-normal text-muted">(bila ada)</span>' !!}</label>
                <select id="md-member-{{ $key }}-{{ $i }}" name="members[{{ $i }}]" class="input" @required($required)>
                    <option value="">Pilih mahasiswa</option>
                    @foreach ($choices as $student)
                        <option value="{{ $student->id }}" @selected((string) $selected === (string) $student->id)>{{ $student->nim }} - {{ $student->name }}</option>
                    @endforeach
                </select>
                @if ($mine)@error("members.$i")<p class="field-error">{{ $message }}</p>@enderror @endif
            </div>
        @endfor
    </div>
    @if ($mine)@error('members')<p class="field-error">{{ $message }}</p>@enderror @endif
    <div class="grid gap-4 sm:grid-cols-2">
        @foreach (['supervisor_id' => ['Dosen pembimbing', $supervisor], 'examiner_id' => ['Dosen penguji', $examiner]] as $field => [$label, $value])
            <div>
                <label class="field-label" for="md-{{ $field }}-{{ $key }}">{{ $label }} <span class="font-normal text-muted">(opsional)</span></label>
                <select id="md-{{ $field }}-{{ $key }}" name="{{ $field }}" class="input">
                    <option value="">Belum ditetapkan</option>
                    @foreach ($lecturers as $lecturer)
                        <option value="{{ $lecturer->id }}" @selected((string) $value === (string) $lecturer->id)>{{ $lecturer->name }}</option>
                    @endforeach
                </select>
                @if ($mine)@error($field)<p class="field-error">{{ $message }}</p>@enderror @endif
            </div>
        @endforeach
    </div>
    <p class="field-hint">Tim baru berstatus menunggu validasi di Approval Registrasi Tim. Anggota yang dikeluarkan beserta KHS-nya dihapus dari tim. Dosen yang baru ditetapkan menerima notifikasi.</p>
    <div class="flex justify-end gap-3 border-t border-rule pt-4">
        <button type="button" class="btn btn-ghost" @click="close">Batal</button>
        <button class="btn btn-primary" data-once>Simpan</button>
    </div>
</form>
