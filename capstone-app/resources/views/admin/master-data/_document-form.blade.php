{{-- Ubah dokumen Master Data: status review + feedback. Butuh $document. --}}
@php
    $key = (string) $document->id;
    $mine = $errors->any() && old('_document') === $key;
@endphp
<form method="POST" action="{{ route('admin.master-data.documents.update', $document) }}" class="space-y-4">
    @csrf @method('PUT')
    <input type="hidden" name="_document" value="{{ $key }}">
    <div>
        <label class="field-label" for="md-doc-status-{{ $key }}">Status review<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <select id="md-doc-status-{{ $key }}" name="review_status" class="input">
            @foreach (\App\Models\Document::REVIEW_STATUSES as $k => $l)
                <option value="{{ $k }}" @selected(($mine ? old('review_status') : ($document->review_status ?? 'dikumpulkan')) === $k)>{{ $l }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="field-label" for="md-doc-feedback-{{ $key }}">Feedback</label>
        <textarea id="md-doc-feedback-{{ $key }}" name="feedback" rows="4" class="input" maxlength="3000">{{ $mine ? old('feedback') : $document->feedback }}</textarea>
        @if ($mine)@error('feedback')<p class="field-error">{{ $message }}</p>@enderror @endif
    </div>
    <div class="flex justify-end gap-3 border-t border-rule pt-4">
        <button type="button" class="btn btn-ghost" @click="close">Batal</button>
        <button class="btn btn-primary" data-once>Simpan</button>
    </div>
</form>
