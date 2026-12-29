{{-- Formulir topik mandiri Master Data. Tambah: pilih tim (registrasi diterima), masuk Approval Topik (menunggu).
     Ubah: judul, deskripsi, objek, detail objek (status tidak berubah). Butuh $topic, $teamsWithoutTopic. --}}
@php
    $key = $topic->exists ? (string) $topic->id : 'baru';
    $mine = $errors->any() && old('_topic') === $key;
    $val = fn (string $field) => $mine ? old($field) : $topic->{$field};
    $star = '<span class="text-bad-ink" aria-hidden="true"> *</span>';
@endphp
<form method="POST" action="{{ $topic->exists ? route('admin.master-data.topics.update', $topic) : route('admin.master-data.topics.store') }}" class="space-y-4">
    @csrf
    @if ($topic->exists) @method('PUT') @endif
    <input type="hidden" name="_topic" value="{{ $key }}">
    @unless ($topic->exists)
        <div>
            <label class="field-label" for="md-topic-team">Tim{!! $star !!}</label>
            <select id="md-topic-team" name="team_id" class="input" required>
                <option value="">Pilih tim</option>
                @foreach ($teamsWithoutTopic as $t)<option value="{{ $t->id }}" @selected($mine && (string) old('team_id') === (string) $t->id)>{{ $t->name }}</option>@endforeach
            </select>
            <p class="field-hint">Hanya tim yang registrasinya sudah diterima. Topik mandiri tim yang sudah ada akan diganti dan kembali menunggu approval.</p>
            @if ($mine)@error('team_id')<p class="field-error">{{ $message }}</p>@enderror @endif
        </div>
    @endunless
    <div>
        <label class="field-label" for="md-topic-title-{{ $key }}">Judul topik{!! $star !!}</label>
        <input id="md-topic-title-{{ $key }}" name="title" class="input" maxlength="255" required value="{{ $val('title') }}">
        @if ($mine)@error('title')<p class="field-error">{{ $message }}</p>@enderror @endif
    </div>
    <div>
        <label class="field-label" for="md-topic-desc-{{ $key }}">Deskripsi{!! $star !!}</label>
        <textarea id="md-topic-desc-{{ $key }}" name="description" rows="4" class="input" maxlength="5000" required>{{ $val('description') }}</textarea>
        @if ($mine)@error('description')<p class="field-error">{{ $message }}</p>@enderror @endif
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <label class="field-label" for="md-topic-object-{{ $key }}">Objek capstone</label>
            <input id="md-topic-object-{{ $key }}" name="object" class="input" maxlength="255" value="{{ $val('object') }}">
        </div>
        <div>
            <label class="field-label" for="md-topic-detail-{{ $key }}">Detail objek</label>
            <input id="md-topic-detail-{{ $key }}" name="object_detail" class="input" maxlength="2000" value="{{ $val('object_detail') }}">
        </div>
    </div>
    <div class="flex justify-end gap-3 border-t border-rule pt-4">
        <button type="button" class="btn btn-ghost" @click="close">Batal</button>
        <button class="btn btn-primary" data-once>Simpan</button>
    </div>
</form>
