/** Formulir registrasi tim. */
import Alpine from '../support/alpine';
import { focusDialog } from '../support/focus-dialog';

// Formulir di atas halaman (registrasi tim, registrasi topik): tersembunyi sampai tombolnya ditekan,
// terbuka bila ada error validasi (data-open="true"). Panel formulir diberi x-ref="panel".
Alpine.data('registrationForm', () => ({
    expanded: false,
    init() {
        this.expanded = this.$el.dataset.open === 'true';
        if (this.expanded && this.$el.dataset.reveal === 'true') this.reveal();
    },
    toggle() {
        this.expanded = !this.expanded;
        if (this.expanded) this.reveal();
    },
    open() {
        this.expanded = true;
        this.reveal();
    },
    close() {
        this.expanded = false;
    },
    get chevronClass() {
        return this.expanded ? 'rotate-180' : '';
    },
    reveal() {
        this.$nextTick(() => focusDialog(this.$root));
    },
}));

// Isian wajib di dalam <details> yang tertutup (baris ketua/anggota formulir registrasi) tidak dapat ditunjukkan
// browser saat validasi gagal — buka dulu baris tersebut. Event "invalid" tidak bubble, jadi didengar di fase capture.
document.addEventListener('invalid', (event) => {
    const section = event.target.closest?.('details:not([open])');
    if (section) section.open = true;
}, true);

// Judul baris ketua/anggota (formulir registrasi) mengikuti nama & NIM yang sedang diketik.
document.addEventListener('input', (event) => {
    if (!event.target.matches?.('[data-summary-source]')) return;
    const section = event.target.closest('details');
    const summary = section?.querySelector('[data-summary]');
    if (!summary) return;
    const value = (key) => section.querySelector(`[data-summary-source="${key}"]`)?.value.trim();
    summary.textContent = [value('name'), value('nim')].filter(Boolean).join(' · ') || 'Belum diisi';
    summary.classList.replace('text-bad-ink', 'text-muted');
});
