/** Panel lipat / pembuka modal, dan teks panjang yang dipotong. */
import Alpine from '../support/alpine';
import { focusDialog } from '../support/focus-dialog';

// Panel lipat sederhana; juga dipakai untuk membuka formulir modal (<x-modal>) per baris
Alpine.data('disclosure', () => ({
    expanded: false,
    toggle() {
        this.expanded = !this.expanded;
        if (this.expanded) this.$nextTick(() => focusDialog(this.$root));
    },
    close() {
        this.expanded = false;
    },
    get collapsed() {
        return !this.expanded;
    },
    get chevronClass() {
        return this.expanded ? 'rotate-180' : '';
    },
}));

// Teks panjang (poin rubrikasi): kalimat utama + "…"; tombol › membuka / menutup teks lengkap.
Alpine.data('clampText', () => ({
    open: false,
    toggle() {
        this.open = !this.open;
    },
    get closed() {
        return !this.open;
    },
    get label() {
        return this.open ? 'Sembunyikan sebagian teks' : 'Tampilkan semua teks';
    },
    get iconClass() {
        return this.open ? 'rotate-90' : '';
    },
}));
