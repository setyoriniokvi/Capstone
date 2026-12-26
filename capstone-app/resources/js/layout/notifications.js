/** Popover topbar dan lonceng notifikasi. */
import Alpine from '../support/alpine';

// Popover (menu notifikasi): tutup saat klik di luar atau tombol Escape
Alpine.data('popover', () => ({
    open: false,
    toggle() {
        this.open = !this.open;
    },
    close() {
        this.open = false;
    },
    get expanded() {
        return this.open ? 'true' : 'false';
    },
    get chevronClass() {
        return this.open ? 'rotate-180' : '';
    },
}));

// Lonceng notifikasi: popover + "Tandai semua dibaca" optimistis — tampilan langsung diperbarui, lalu disimpan
// di latar belakang. Bila penyimpanan gagal, formulir dikirim biasa sebagai cadangan.
Alpine.data('notificationMenu', () => ({
    open: false,
    unread: 0,
    init() {
        this.unread = Number(this.$el.dataset.unread ?? 0);
    },
    toggle() {
        this.open = !this.open;
    },
    close() {
        this.open = false;
    },
    get expanded() {
        return this.open ? 'true' : 'false';
    },
    get hasUnread() {
        return this.unread > 0;
    },
    get noUnread() {
        return this.unread === 0;
    },
    get bellLabel() {
        return this.unread ? `Notifikasi, ${this.unread} belum dibaca` : 'Notifikasi';
    },
    markAll(event) {
        event.preventDefault();
        const form = event.target;
        this.unread = 0;
        this.$root.querySelectorAll('[data-unread-dot]').forEach((dot) => {
            dot.classList.remove('bg-bad', 'bg-warn', 'bg-brand');
            dot.classList.add('border-2', 'border-rule-strong');
            dot.removeAttribute('data-unread-dot');
        });
        this.$root.querySelectorAll('[data-unread-label]').forEach((label) => label.remove());

        fetch(form.action, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': form.elements._token.value, Accept: 'application/json' },
            credentials: 'same-origin',
        }).then((response) => {
            if (!response.ok) form.submit();
        }).catch(() => form.submit());
    },
}));
