/** Formulir topik dosen dan pengajuan topik. */
import Alpine from '../support/alpine';
import { focusDialog } from '../support/focus-dialog';

/*
 * Formulir tambah/edit topik dosen di atas halaman, tanpa memuat ulang:
 * add() mengosongkan formulir (aksi = simpan baru), edit(event) mengisinya dari data-topic tombol Edit (aksi = PUT).
 */
Alpine.data('topicForm', () => ({
    expanded: false,
    editing: false,
    action: '',
    store: '',
    addLabel: 'Kirim ke admin',
    init() {
        this.store = this.$el.dataset.store;
        this.action = this.$el.dataset.action || this.store;
        this.addLabel = this.$el.dataset.addLabel || 'Kirim ke admin';
        this.editing = this.$el.dataset.editing === '1';
        this.expanded = this.$el.dataset.open === 'true';
        if (this.expanded) this.reveal();
    },
    get method() {
        return this.editing ? 'PUT' : 'POST';
    },
    get editingFlag() {
        return this.editing ? '1' : '';
    },
    get heading() {
        return this.editing ? 'Edit topik' : 'Tambah topik';
    },
    get submitLabel() {
        return this.editing ? 'Simpan perubahan' : this.addLabel;
    },
    add() {
        this.fill({ action: this.store, title: '', description: '', competencies: '', prodi: [], specializations: [], object: '', quota: 1, lecturer: '', proposers: [], primary: null }, false);
    },
    edit(event) {
        this.fill(JSON.parse(event.currentTarget.dataset.topic), true);
    },
    fill(topic, editing) {
        this.editing = editing;
        this.action = topic.action;
        const form = this.$refs.panel;
        ['title', 'description', 'competencies', 'object', 'quota'].forEach((key) => {
            form.elements[key].value = topic[key] ?? '';
        });
        form.querySelectorAll('input[name="prodi_codes[]"]').forEach((box) => {
            box.checked = (topic.prodi ?? []).includes(box.value);
        });
        form.querySelectorAll('input[name="specializations[]"]').forEach((box) => {
            box.checked = (topic.specializations ?? []).includes(box.value);
        });
        window.dispatchEvent(new CustomEvent('proposers-set', { detail: { ids: topic.proposers ?? [], primary: topic.primary ?? null } }));
        // Formulir admin: dosen pengusul utama dipilih lewat pencarian (lecturerPicker); setelah proposers-set agar
        // pengusul utama dikecualikan dari pilihan pengusul bersama.
        if (form.elements.lecturer_id) window.dispatchEvent(new CustomEvent('primary-set', { detail: topic.lecturer ?? '' }));
        form.querySelectorAll('.field-error').forEach((el) => el.remove());
        this.expanded = true;
        this.reveal();
    },
    close() {
        this.expanded = false;
    },
    reveal() {
        this.$nextTick(() => focusDialog(this.$root));
    },
}));

// Formulir pengajuan topik dosen di atas halaman; tombol "Ajukan" tiap kartu membawa data-action & data-title.
Alpine.data('applyForm', () => ({
    expanded: false,
    action: '',
    title: '',
    init() {
        this.expanded = this.$el.dataset.open === 'true';
        this.action = this.$el.dataset.action ?? '';
        this.title = this.$el.dataset.title ?? '';
    },
    pick(event) {
        this.action = event.currentTarget.dataset.action;
        this.title = event.currentTarget.dataset.title;
        this.expanded = true;
        this.$nextTick(() => focusDialog(this.$root));
    },
    close() {
        this.expanded = false;
    },
}));
