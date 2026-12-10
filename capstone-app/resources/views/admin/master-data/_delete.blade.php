{{-- Tombol Hapus Master Data: dialog peringatan (data terkait ikut terhapus) + wajib mengetik "Hapus <nama>" (confirm_text,
     diperiksa juga di server). Butuh $action, $name, $warning. --}}
<form method="POST" action="{{ $action }}" data-confirm="{{ $warning }} Tindakan ini tidak dapat dibatalkan." data-confirm-label="Hapus"
      data-confirm-type="Hapus {{ $name }}" data-confirm-type-field="confirm_text">
    @csrf @method('DELETE')
    <button class="btn btn-ghost btn-sm text-bad-ink hover:bg-bad-tint"><x-heroicon-o-trash class="h-4 w-4" />Hapus<span class="sr-only"> {{ $name }}</span></button>
</form>
