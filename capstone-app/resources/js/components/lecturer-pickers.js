/** Pemilih dosen dengan pencarian: pengusul topik (banyak), pengusul utama, dan plot dosen. */
import Alpine from '../support/alpine';

// Dosen pengusul topik (multi-pilih): cari dosen lain menurut nama / NIP / peminatan dari #data-dosen.
// Daftar terpilih diisi ulang oleh topicForm lewat event "proposers-set" (detail = { ids, primary }); pengusul utama
// (bila yang mengedit pengusul bersama) tampil tetap dan tidak dapat dihapus.
Alpine.data('proposerPicker', () => ({
    options: [],
    selected: [],
    primary: null,
    query: '',
    open: false,
    init() {
        this.options = JSON.parse(document.getElementById('data-dosen')?.textContent ?? '[]');
        this.selected = (this.$el.dataset.selected ?? '').split(',').filter(Boolean);
        const { primaryId, primaryName } = this.$el.dataset;
        this.primary = primaryId ? { id: primaryId, name: primaryName } : null;
    },
    load(event) {
        this.selected = (event.detail?.ids ?? []).map(String);
        this.primary = event.detail?.primary ? { id: String(event.detail.primary.id), name: event.detail.primary.name } : null;
        this.query = '';
        this.open = false;
    },
    // Formulir admin: pengusul utama yang dipilih tidak boleh sekaligus menjadi pengusul bersama.
    exclude(event) {
        const id = event.detail ? String(event.detail) : '';
        this.primary = id ? { id, name: '' } : null;
        this.selected = this.selected.filter((s) => s !== id);
    },
    get hasPrimary() {
        return this.primary !== null;
    },
    get primaryName() {
        return this.primary?.name ?? '';
    },
    get selfLabel() {
        return this.primary ? '· Anda' : '· Anda, pengusul utama';
    },
    get chosen() {
        return this.selected
            .map((id) => this.options.find((o) => String(o.id) === id))
            .filter(Boolean)
            .map((o) => ({ ...o, removeLabel: `Hapus ${o.name} dari pengusul` }));
    },
    get results() {
        const q = this.query.trim().toLowerCase();
        return this.options
            .filter((o) => !this.selected.includes(String(o.id)) && String(o.id) !== this.primary?.id)
            .filter((o) => !q || o.name.toLowerCase().includes(q) || o.nip.includes(q) || o.code.toLowerCase().includes(q) || o.specialization.toLowerCase().includes(q))
            .slice(0, 8);
    },
    get noResults() {
        return this.results.length === 0;
    },
    get expanded() {
        return this.open ? 'true' : 'false';
    },
    show() {
        this.open = true;
    },
    hide() {
        this.open = false;
    },
    search(event) {
        this.query = event.target.value;
        this.open = true;
    },
    choose(event) {
        const id = event.currentTarget.dataset.id;
        if (!this.selected.includes(id)) this.selected.push(id);
        this.query = '';
        this.open = false;
        this.$nextTick(() => this.$refs.search?.focus());
    },
    remove(event) {
        const id = event.currentTarget.dataset.id;
        this.selected = this.selected.filter((s) => s !== id);
    },
}));

// Dosen pengusul utama (formulir topik dosen admin): satu dosen, dicari menurut nama / NIP / kode / peminatan dari
// #data-dosen. Diisi ulang oleh topicForm lewat event "primary-set"; pilihannya diumumkan lewat "primary-chosen".
Alpine.data('lecturerPicker', () => ({
    options: [],
    query: '',
    open: false,
    selectedId: '',
    selectedLabel: '',
    init() {
        this.options = JSON.parse(document.getElementById('data-dosen')?.textContent ?? '[]');
        this.set(this.$el.dataset.selected ?? '');
    },
    load(event) {
        this.set(String(event.detail ?? ''));
    },
    set(id) {
        const option = this.options.find((o) => String(o.id) === String(id));
        this.selectedId = option ? String(option.id) : '';
        this.selectedLabel = option ? [option.name, option.nip, option.specialization].filter(Boolean).join(' · ') : '';
        this.query = '';
        this.open = false;
        window.dispatchEvent(new CustomEvent('primary-chosen', { detail: this.selectedId }));
    },
    get results() {
        const q = this.query.trim().toLowerCase();
        return this.options
            .filter((o) => !q || o.name.toLowerCase().includes(q) || o.nip.includes(q) || o.code.toLowerCase().includes(q) || o.specialization.toLowerCase().includes(q))
            .slice(0, 8);
    },
    get noResults() {
        return this.results.length === 0;
    },
    get hasSelection() {
        return this.selectedId !== '';
    },
    get noSelection() {
        return this.selectedId === '';
    },
    get expanded() {
        return this.open ? 'true' : 'false';
    },
    show() {
        this.open = true;
    },
    hide() {
        this.open = false;
    },
    search(event) {
        this.query = event.target.value;
        this.open = true;
    },
    choose(event) {
        this.set(event.currentTarget.dataset.id);
    },
    clear() {
        this.set('');
        this.$nextTick(() => this.$refs.search?.focus());
    },
}));

// Pilih satu dosen dengan pencarian nama (modal Plot dosen). Opsi dirender server: [data-option] berisi data-id,
// data-name (nama asli) dan data-search (teks kecil); opsi nonaktif memakai atribut disabled. Nilai terpilih dikirim
// lewat input tersembunyi name="lecturer_id". Awal: data-selected & data-selected-name pada akar komponen.
Alpine.data('plotLecturerPicker', () => ({
    open: false,
    query: '',
    selected: '',
    selectedName: '',
    noResults: false,
    init() {
        this.selected = this.$el.dataset.selected ?? '';
        this.selectedName = this.$el.dataset.selectedName ?? '';
    },
    toggle() {
        this.open = !this.open;
        if (this.open) this.$nextTick(() => this.$refs.search.focus());
    },
    hide() {
        this.open = false;
    },
    search(event) {
        this.query = event.target.value.trim().toLowerCase();
        let visible = 0;
        this.$root.querySelectorAll('[data-option]').forEach((option) => {
            option.hidden = this.query !== '' && !option.dataset.search.includes(this.query);
            if (!option.hidden) visible += 1;
        });
        this.noResults = visible === 0;
    },
    choose(event) {
        const option = event.currentTarget;
        this.selected = option.dataset.id;
        this.selectedName = option.dataset.name;
        this.open = false;
    },
    isChosen(id) {
        return this.selected === String(id);
    },
    get buttonLabel() {
        return this.selectedName || 'Pilih dosen';
    },
    get nothingChosen() {
        return this.selected === '';
    },
}));
