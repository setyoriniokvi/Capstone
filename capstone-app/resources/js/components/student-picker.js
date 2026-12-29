/** Pemilih anggota tim (mahasiswa yang belum bertim). */
import Alpine from '../support/alpine';

/*
 * Invite anggota pada Registrasi Tim di Tim Saya: dropdown mahasiswa yang belum bertim, bisa dicari dengan nama/NIM/email.
 * Daftar dibaca dari <script type="application/json" id="data-mahasiswa">; mahasiswa yang sudah dipilih di baris lain
 * disembunyikan. Memilih mahasiswa mengisi peminatan & daerah asal dari datanya dan memperbarui judul baris.
 */
Alpine.store('picked', {});

Alpine.data('studentPicker', () => ({
    options: [],
    query: '',
    open: false,
    selectedId: '',
    selectedLabel: '',
    row: '',
    init() {
        this.options = JSON.parse(document.getElementById('data-mahasiswa')?.textContent ?? '[]');
        this.row = this.$el.dataset.row;
        const found = this.options.find((o) => String(o.id) === this.$el.dataset.selected);
        if (found) this.select(found, false);
    },
    get results() {
        const q = this.query.trim().toLowerCase();
        const picked = Alpine.store('picked');
        const taken = Object.keys(picked).filter((row) => row !== this.row).map((row) => picked[row]);
        return this.options
            .filter((o) => !taken.includes(String(o.id)))
            .filter((o) => !q || o.name.toLowerCase().includes(q) || o.nim.includes(q) || (o.email ?? '').toLowerCase().includes(q))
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
        const option = this.options.find((o) => String(o.id) === event.currentTarget.dataset.id);
        if (option) this.select(option, true);
    },
    select(option, fill) {
        this.selectedId = String(option.id);
        this.selectedLabel = `${option.name} · ${option.nim} · ${option.email}`;
        this.query = '';
        this.open = false;
        Alpine.store('picked')[this.row] = this.selectedId;
        const section = this.$el.closest('details');
        const summary = section?.querySelector('[data-summary]');
        if (summary) {
            summary.textContent = `${option.name} · ${option.nim}`;
            summary.classList.replace('text-bad-ink', 'text-muted');
        }
        if (fill && section) {
            const field = (name) => section.querySelector(`[name$="[${name}]"]`);
            if (field('specialization')) field('specialization').value = option.specialization ?? '';
            if (field('class_name') && option.class_name) field('class_name').value = option.class_name;
            if (option.region) section.querySelector('[data-region-picker]')?.dispatchEvent(new CustomEvent('region-fill', { detail: option.region }));
        }
    },
    clear() {
        this.selectedId = '';
        this.selectedLabel = '';
        delete Alpine.store('picked')[this.row];
        const summary = this.$el.closest('details')?.querySelector('[data-summary]');
        if (summary) summary.textContent = 'Belum diisi';
        this.$nextTick(() => this.$refs.search?.focus());
    },
}));
