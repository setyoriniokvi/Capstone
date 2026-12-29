{{-- Tombol Tambah + formulir modal (terbuka lagi bila simpan gagal validasi). Butuh $title, $open, $form (partial), $with. --}}
<div x-data="registrationForm" data-open="{{ $errors->any() && $open ? 'true' : 'false' }}">
    <button type="button" class="btn btn-primary" @click="open" :aria-expanded="expanded"><x-heroicon-o-plus class="h-5 w-5" />{{ $title }}</button>
    <x-modal width="sm:max-w-2xl">
        <x-slot:heading>{{ $title }}</x-slot:heading>
        @include($form, $with)
    </x-modal>
</div>
