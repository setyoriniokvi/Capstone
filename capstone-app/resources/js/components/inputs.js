/** Perilaku isian umum: tampilkan password, kirim otomatis saat pilihan berubah. */
import Alpine from '../support/alpine';

// Tombol mata pada field password
Alpine.data('passwordToggle', () => ({
    visible: false,
    toggle() {
        this.visible = !this.visible;
    },
    get hidden() {
        return !this.visible;
    },
    get inputType() {
        return this.visible ? 'text' : 'password';
    },
    get label() {
        return this.visible ? 'Sembunyikan password' : 'Tampilkan password';
    },
    get pressed() {
        return this.visible ? 'true' : 'false';
    },
}));

// Form filter yang langsung dikirim saat pilihan dropdown berubah (@change="submit")
Alpine.data('autoSubmit', () => ({
    submit() {
        if (this.$root.requestSubmit) this.$root.requestSubmit();
        else this.$root.submit();
    },
}));
