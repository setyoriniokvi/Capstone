/** Formulir kecil halaman pengaturan admin. */
import Alpine from '../support/alpine';

// Koneksi Google Drive: tampilkan isian sesuai mode yang dipilih (OAuth → Client ID/Secret; service account → file JSON).
Alpine.data('driveMode', () => ({
    mode: 'oauth',
    init() {
        this.sync();
    },
    sync() {
        this.mode = this.$refs.mode.value;
    },
    get isOauth() {
        return this.mode === 'oauth';
    },
    get isServiceAccount() {
        return this.mode === 'service_account';
    },
}));

// Uji Reminder (admin): tombol "Kirim pesan uji" aktif bila nomor WhatsApp atau email uji diisi (minimal salah satu).
Alpine.data('reminderTest', () => ({
    ready: false,
    init() {
        this.check();
    },
    check() {
        this.ready = ['phone', 'email'].some((ref) => (this.$refs[ref]?.value ?? '').trim() !== '');
    },
}));

// Tambah kuota dosen: pencarian dosen (proposerPicker di dalamnya) hanya aktif untuk cakupan "Dosen tertentu".
Alpine.data('quotaForm', () => ({
    scope: 'global',
    init() {
        this.scope = this.$el.dataset.scope || 'global';
    },
    change(event) {
        this.scope = event.target.value;
    },
    get isGlobal() {
        return this.scope !== 'dosen';
    },
    get isDosen() {
        return this.scope === 'dosen';
    },
    get disabledClass() {
        return this.isGlobal ? 'text-faint' : '';
    },
}));

// Modal "Ubah rumus" (kartu Cara nilai dihitung): isian angka tetap [data-fixed] hanya aktif bila pembagi = angka tetap.
Alpine.data('formulaDivisor', () => ({
    pick(event) {
        const input = this.$root.querySelector('[data-fixed]');
        if (input) input.disabled = event.target.value !== 'fixed';
    },
}));
