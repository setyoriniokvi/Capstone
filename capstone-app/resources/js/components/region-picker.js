/** Pemilih daerah asal (kabupaten / kota). */
import Alpine from '../support/alpine';

// Daerah asal (registrasi akun & tim): pilih satu kabupaten/kota dari #data-wilayah ([nama, provinsi], urut abjad).
// Cari per kata pada nama & provinsi ("kab bandung", "jawa barat"); Enter memilih hasil teratas. Nilai dikirim lewat
// input tersembunyi; studentPicker mengisinya lewat event "region-fill" (detail = nama); nama di luar daftar = isian manual.
let regionOptions = null;

Alpine.data('regionPicker', () => ({
    options: [],
    query: '',
    open: false,
    selected: '',
    // Diketik manual (kabupaten/kota tidak ada di daftar): pilihan "Gunakan ..." muncul saat pencarian kosong
    manual: false,
    init() {
        regionOptions ??= JSON.parse(document.getElementById('data-wilayah')?.textContent ?? '[]')
            .map(([name, province]) => ({ name, province, search: `${name} ${province}`.toLowerCase() }));
        this.options = regionOptions;
        // Nilai tersimpan (old() / data mahasiswa) boleh di luar daftar = isian manual sebelumnya
        this.pick(this.$el.dataset.selected ?? '', true);
    },
    get results() {
        const words = this.query.trim().toLowerCase().split(/\s+/).filter(Boolean);
        return words.length ? this.options.filter((o) => words.every((w) => o.search.includes(w))) : this.options;
    },
    get noResults() {
        return this.results.length === 0;
    },
    get hasSelection() {
        return this.selected !== '';
    },
    get noSelection() {
        return this.selected === '';
    },
    get expanded() {
        return this.open ? 'true' : 'false';
    },
    get selectedLabel() {
        const option = this.options.find((o) => o.name === this.selected);
        return option ? `${option.name}, ${option.province}` : this.selected;
    },
    get typed() {
        return this.query.trim().replace(/\s+/g, ' ');
    },
    get canUseTyped() {
        return this.noResults && this.typed.length >= 3;
    },
    get typedLabel() {
        return `Gunakan "${this.typed}"`;
    },
    useTyped() {
        if (!this.canUseTyped) return;
        this.selected = this.typed;
        this.manual = true;
        this.query = '';
        this.open = false;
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
        this.pick(event.currentTarget.dataset.name);
    },
    chooseFirst() {
        if (this.results.length) this.pick(this.results[0].name);
        else this.useTyped();
    },
    fill(event) {
        this.pick(event.detail ?? '', true);
    },
    // allowManual: nilai di luar daftar diterima sebagai isian manual (nilai tersimpan / data mahasiswa)
    pick(name, allowManual = false) {
        const listed = this.options.some((o) => o.name === name);
        if (!listed && !(allowManual && String(name).trim() !== '')) return;
        this.selected = name;
        this.manual = !listed;
        this.query = '';
        this.open = false;
    },
    clear() {
        this.selected = '';
        this.manual = false;
        this.open = true;
        this.$nextTick(() => this.$refs.search?.focus());
    },
}));
