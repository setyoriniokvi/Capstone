{{-- Formulir log bimbingan Master Data. Tambah: pilih tim (sesi berikutnya otomatis). Butuh $logbook, $teams. --}}
@php
    $key = $logbook->exists ? (string) $logbook->id : 'baru';
    $mine = $errors->any() && old('_logbook') === $key;
    $val = fn (string $field, $default = null) => $mine ? old($field) : ($default ?? $logbook->{$field});
    $star = '<span class="text-bad-ink" aria-hidden="true"> *</span>';
@endphp
<form method="POST" action="{{ $logbook->exists ? route('admin.master-data.logbooks.update', $logbook) : route('admin.master-data.logbooks.store') }}" class="space-y-4">
    @csrf
    @if ($logbook->exists) @method('PUT') @endif
    <input type="hidden" name="_logbook" value="{{ $key }}">
    <div class="grid gap-4 sm:grid-cols-2">
        @unless ($logbook->exists)
            <div>
                <label class="field-label" for="md-log-team">Tim{!! $star !!}</label>
                <select id="md-log-team" name="team_id" class="input" required>
                    <option value="">Pilih tim</option>
                    @foreach ($teams as $t)<option value="{{ $t->id }}" @selected($mine && (string) old('team_id') === (string) $t->id)>{{ $t->name }}</option>@endforeach
                </select>
            </div>
        @endunless
        <div>
            <label class="field-label" for="md-log-date-{{ $key }}">Tanggal bimbingan{!! $star !!}</label>
            <input id="md-log-date-{{ $key }}" type="date" name="session_date" class="input" required value="{{ $val('session_date', $logbook->session_date?->format('Y-m-d')) }}">
            @if ($mine)@error('session_date')<p class="field-error">{{ $message }}</p>@enderror @endif
        </div>
        <div>
            <label class="field-label" for="md-log-status-{{ $key }}">Status{!! $star !!}</label>
            <select id="md-log-status-{{ $key }}" name="status" class="input">
                @foreach (\App\Models\Logbook::STATUSES as $k => $l)<option value="{{ $k }}" @selected($val('status') === $k)>{{ $l }}</option>@endforeach
            </select>
        </div>
    </div>
    <div>
        <label class="field-label" for="md-log-activity-{{ $key }}">Catatan bimbingan{!! $star !!}</label>
        <textarea id="md-log-activity-{{ $key }}" name="activity" rows="4" class="input" maxlength="3000" required>{{ $val('activity') }}</textarea>
        @if ($mine)@error('activity')<p class="field-error">{{ $message }}</p>@enderror @endif
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <label class="field-label" for="md-log-notes-{{ $key }}">Catatan tambahan</label>
            <textarea id="md-log-notes-{{ $key }}" name="notes" rows="3" class="input" maxlength="3000">{{ $val('notes') }}</textarea>
        </div>
        <div>
            <label class="field-label" for="md-log-feedback-{{ $key }}">Feedback dosen</label>
            <textarea id="md-log-feedback-{{ $key }}" name="feedback" rows="3" class="input" maxlength="3000">{{ $val('feedback') }}</textarea>
        </div>
    </div>
    <div class="flex justify-end gap-3 border-t border-rule pt-4">
        <button type="button" class="btn btn-ghost" @click="close">Batal</button>
        <button class="btn btn-primary" data-once>Simpan</button>
    </div>
</form>
