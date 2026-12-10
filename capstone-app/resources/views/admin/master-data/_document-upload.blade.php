{{-- Unggah dokumen atas nama tim (Master Data): tidak dibatasi jadwal milestone; tipe & ukuran file mengikuti milestone.
     Tim yang sudah punya dokumen pada milestone itu → menjadi revisi baru. Butuh $teams, $milestones. --}}
@php $mine = $errors->any() && old('_document') === 'baru'; @endphp
<form method="POST" action="{{ route('admin.master-data.documents.store') }}" enctype="multipart/form-data" class="space-y-4">
    @csrf
    <input type="hidden" name="_document" value="baru">
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <label class="field-label" for="md-doc-team">Tim<span class="text-bad-ink" aria-hidden="true"> *</span></label>
            <select id="md-doc-team" name="team_id" class="input" required>
                <option value="">Pilih tim</option>
                @foreach ($teams as $t)<option value="{{ $t->id }}" @selected($mine && (string) old('team_id') === (string) $t->id)>{{ $t->name }}</option>@endforeach
            </select>
            @if ($mine)@error('team_id')<p class="field-error">{{ $message }}</p>@enderror @endif
        </div>
        <div>
            <label class="field-label" for="md-doc-milestone">Milestone dokumen<span class="text-bad-ink" aria-hidden="true"> *</span></label>
            <select id="md-doc-milestone" name="milestone_id" class="input" required>
                <option value="">Pilih milestone</option>
                @foreach ($milestones as $m)<option value="{{ $m->id }}" @selected($mine && (string) old('milestone_id') === (string) $m->id)>{{ $m->name }} ({{ $m->fileTypesLabel() }} · maks. {{ $m->maxSizeMb() }} MB)</option>@endforeach
            </select>
        </div>
    </div>
    <div>
        <label class="field-label" for="md-doc-file">File<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <input id="md-doc-file" type="file" name="file" class="input" required>
        @if ($mine)@error('file')<p class="field-error">{{ $message }}</p>@enderror @endif
    </div>
    <div class="flex justify-end gap-3 border-t border-rule pt-4">
        <button type="button" class="btn btn-ghost" @click="close">Batal</button>
        <button class="btn btn-primary" data-once>Unggah</button>
    </div>
</form>
