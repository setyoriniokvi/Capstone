{{-- Tombol Ubah + formulir modal untuk satu baris. Butuh $title, $open, $form (partial), $with; opsional $disabled (alasan). --}}
@if (! empty($disabled))
    <button type="button" class="btn btn-secondary btn-sm disabled:cursor-not-allowed disabled:opacity-50" disabled title="{{ $disabled }}"><x-heroicon-o-pencil-square class="h-4 w-4" />Ubah</button>
@else
    <div x-data="registrationForm" data-open="{{ $errors->any() && $open ? 'true' : 'false' }}">
        <button type="button" class="btn btn-secondary btn-sm" @click="open" :aria-expanded="expanded"><x-heroicon-o-pencil-square class="h-4 w-4" />Ubah</button>
        <x-modal width="sm:max-w-2xl">
            <x-slot:heading>{{ $title }}</x-slot:heading>
            @include($form, $with)
        </x-modal>
    </div>
@endif
