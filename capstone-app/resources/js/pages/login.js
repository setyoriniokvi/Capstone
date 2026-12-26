/** Kredit tim di halaman login: di layar sentuh, ketuk foto untuk membuka nama & peran, ketuk di luar untuk menutup. */
import Alpine from '../support/alpine';

// Safari di HP tidak memindahkan fokus saat bagian kosong halaman diketuk, jadi fokusnya diatur di sini
Alpine.data('loginCredits', () => ({
    open(event) {
        event.currentTarget.focus();
    },
    closeOutside(event) {
        const focused = document.activeElement;
        if (this.$root.contains(focused) && !this.$root.contains(event.target)) focused.blur();
    },
}));
