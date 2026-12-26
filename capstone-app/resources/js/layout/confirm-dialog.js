/** Pengaman pengiriman formulir: dialog konfirmasi (data-confirm) dan cegah kirim dua kali (data-once). */
import Alpine from '../support/alpine';

/*
 * Konfirmasi aksi destruktif. Cukup beri atribut pada form:
 *   <form ... data-confirm="Hapus dokumen ini?" data-confirm-label="Hapus">
 * Dialognya satu untuk seluruh halaman: <x-confirm-dialog /> di layout.
 */
// tone: "danger" (bawaan, tombol merah — hapus/tolak) atau "positive" (tombol hijau — terima/setujui), via data-confirm-tone
// notes: data-confirm-notes="nama_field" → kolom catatan opsional, nilainya dikirim sebagai field tersebut (label: data-confirm-notes-label)
// ketik: data-confirm-type="teks" → tombol aktif setelah teks itu diketik persis; nilainya dikirim sebagai data-confirm-type-field
Alpine.store('confirm', { open: false, message: '', label: 'Hapus', tone: 'danger', notes: null, notesLabel: '', typeText: null, typeField: null, form: null, submitter: null });

Alpine.data('confirmDialog', () => ({
    typed: '',
    init() {
        this.$watch('open', (open) => {
            if (!open) return;
            this.$refs.notes.value = '';
            this.$refs.typed.value = '';
            this.typed = '';
            this.$nextTick(() => {
                if (this.withTyping) this.$refs.typed.focus();
                else (this.withNotes ? this.$refs.notes : this.$refs.cancel).focus();
            });
        });
    },
    typing(event) {
        this.typed = event.target.value;
    },
    get withTyping() {
        return Boolean(Alpine.store('confirm').typeText);
    },
    get typeText() {
        return Alpine.store('confirm').typeText ?? '';
    },
    get blocked() {
        return this.withTyping && this.typed.trim() !== this.typeText;
    },
    get withNotes() {
        return Boolean(Alpine.store('confirm').notes);
    },
    get notesLabel() {
        return Alpine.store('confirm').notesLabel;
    },
    get open() {
        return Alpine.store('confirm').open;
    },
    get message() {
        return Alpine.store('confirm').message;
    },
    get label() {
        return Alpine.store('confirm').label;
    },
    get acceptClass() {
        return Alpine.store('confirm').tone === 'positive' ? 'btn-primary' : 'btn-danger';
    },
    cancel() {
        const store = Alpine.store('confirm');
        store.open = false;
        store.submitter?.focus();
        store.form = null;
    },
    accept() {
        if (this.blocked) return;
        const { form, submitter, notes, typeField } = Alpine.store('confirm');
        Alpine.store('confirm').open = false;
        if (typeField) {
            const field = form.elements[typeField] ?? form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: typeField }));
            field.value = this.typed.trim();
        }
        if (notes) {
            const field = form.elements[notes] ?? form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: notes }));
            field.value = this.$refs.notes.value.trim();
        }
        form.dataset.confirmed = 'true';
        // requestSubmit belum ada di iOS 14 (NFR) — fallback ke submit() biasa
        if (form.requestSubmit) {
            form.requestSubmit(submitter ?? null);
        } else {
            form.submit();
        }
    },
}));

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!form.dataset.confirm || form.dataset.confirmed === 'true') {
        return;
    }
    event.preventDefault();
    Object.assign(Alpine.store('confirm'), {
        open: true,
        message: form.dataset.confirm,
        label: form.dataset.confirmLabel ?? 'Hapus',
        tone: form.dataset.confirmTone ?? 'danger',
        notes: form.dataset.confirmNotes ?? null,
        notesLabel: form.dataset.confirmNotesLabel ?? 'Catatan (opsional)',
        typeText: form.dataset.confirmType ?? null,
        typeField: form.dataset.confirmTypeField ?? null,
        form,
        submitter: event.submitter ?? null,
    });
});

// Tombol submit yang menandai sedang memproses agar tidak dikirim dua kali
document.addEventListener('submit', (event) => {
    if (event.defaultPrevented) {
        return;
    }
    const button = event.target.querySelector('button[type=submit][data-once]');
    if (button) {
        button.dataset.loading = 'true';
        button.setAttribute('aria-disabled', 'true');
    }
});
