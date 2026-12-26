/** Kotak centang baris dan tindakan massal. */
import Alpine from '../support/alpine';
import { filterChecks, passesFilters, rememberFilter } from '../support/row-filters';

// Setujui sekaligus (Approval Bimbingan & Approval Registrasi Tim): filter per tim opsional + kotak
// centang per baris untuk "Setujui pilihan". "Pilih semua" hanya mencentang baris yang tampil; baris yang tersembunyi
// oleh filter otomatis tidak dipilih. Baris: [data-team]; kotak centang: [data-select-row] & [data-select-all].
Alpine.data('bulkApproval', () => ({
    value: '',
    count: 0,
    empty: false,
    selected: 0,
    allSelected: false,
    // Saring langsung di browser tanpa memuat ulang: teks cari (data-search) dan syarat screening (data-requirement).
    query: '',
    requirement: '',
    // Halaman (opsional, bila akar ber-data-page-size): baris hasil saring dibagi per halaman; 0 = tampilkan semua.
    // Baris di halaman lain disembunyikan & tidak ikut dipilih, jadi "Pilih semua" hanya untuk halaman yang tampil.
    perPage: 0,
    page: 1,
    matches: 0,
    init() {
        this.perPage = Number(this.$el.dataset.pageSize ?? 0);
        this.apply();
    },
    setPerPage(event) {
        this.perPage = Number(event.target.value);
        this.page = 1;
        this.apply();
    },
    prevPage() {
        if (this.page > 1) this.goTo(this.page - 1);
    },
    nextPage() {
        if (this.page < this.pages) this.goTo(this.page + 1);
    },
    pickPage(event) {
        this.goTo(Number(event.currentTarget.dataset.page));
    },
    goTo(page) {
        this.page = page;
        this.apply();
    },
    get pages() {
        return this.perPage > 0 ? Math.max(1, Math.ceil(this.matches / this.perPage)) : 1;
    },
    get pageList() {
        return Array.from({ length: this.pages }, (_, i) => i + 1);
    },
    get onFirstPage() {
        return this.page <= 1;
    },
    get onLastPage() {
        return this.page >= this.pages;
    },
    change(event) {
        this.value = event.target.value;
        this.apply();
    },
    search(event) {
        this.query = event.target.value.trim().toLowerCase();
        this.apply();
    },
    filterRequirement(event) {
        this.requirement = event.target.value;
        this.apply();
    },
    // Dropdown [data-filter] (mis. Peran, Status) langsung di browser
    filter(event) {
        rememberFilter(event.target);
        this.page = 1;
        this.apply();
    },
    apply() {
        const rows = [...this.$root.querySelectorAll('[data-team]')];
        const checks = filterChecks(this.$root);
        const matched = rows.filter((row) => !((this.value !== '' && row.dataset.team !== this.value)
            || (this.query !== '' && !(row.dataset.search ?? '').includes(this.query))
            || (this.requirement !== '' && row.dataset.requirement !== this.requirement)
            || !passesFilters(row, checks)));
        this.matches = matched.length;
        this.page = Math.min(Math.max(1, this.page), this.pages);
        const start = (this.page - 1) * this.perPage;
        const onPage = new Set(this.perPage > 0 ? matched.slice(start, start + this.perPage) : matched);
        let visible = 0;
        rows.forEach((row) => {
            row.hidden = !onPage.has(row);
            // Baris tanpa kotak centang (mis. rekap nilai, dosen yang penilaiannya sudah lengkap) tetap dibagi per halaman.
            const box = row.querySelector('[data-select-row]');
            if (row.hidden && box) box.checked = false;
            if (!row.hidden) visible += 1;
        });
        this.count = visible;
        this.empty = this.matches === 0 && rows.length > 0;
        this.sync();
    },
    pick(event) {
        if (event.target.matches('[data-select-all]')) {
            this.visibleBoxes().forEach((box) => {
                box.checked = event.target.checked;
            });
        }
        this.sync();
    },
    visibleBoxes() {
        return [...this.$root.querySelectorAll('[data-select-row]')].filter((box) => !box.closest('tr').hidden && !box.disabled);
    },
    sync() {
        const boxes = this.visibleBoxes();
        this.selected = boxes.filter((box) => box.checked).length;
        this.allSelected = boxes.length > 0 && this.selected === boxes.length;
        const all = this.$root.querySelector('[data-select-all]');
        if (all) all.indeterminate = this.selected > 0 && !this.allSelected;
    },
    get noneSelected() {
        return this.selected === 0;
    },
}));

// Log Sinkronisasi Drive: centang baris + pilih semua (halaman ini). "Unggah ulang" aktif hanya bila ada baris
// terpilih yang berstatus Gagal / Menunggu ([data-retryable]); baris lain boleh ikut tercentang, server mengabaikannya.
Alpine.data('driveRetry', () => ({
    retryable: 0,
    allSelected: false,
    init() {
        this.sync();
    },
    pick(event) {
        if (event.target.matches('[data-select-all]')) {
            this.boxes().forEach((box) => {
                box.checked = event.target.checked;
            });
        }
        this.sync();
    },
    boxes() {
        return [...this.$root.querySelectorAll('[data-select-row]')];
    },
    sync() {
        const boxes = this.boxes();
        const checked = boxes.filter((box) => box.checked);
        this.retryable = checked.filter((box) => box.matches('[data-retryable]')).length;
        this.allSelected = boxes.length > 0 && checked.length === boxes.length;
        const all = this.$root.querySelector('[data-select-all]');
        if (all) all.indeterminate = checked.length > 0 && !this.allSelected;
    },
    get nothingToRetry() {
        return this.retryable === 0;
    },
}));

// Tabel dengan kotak centang per baris: Rubrik Dokumen / Rubrik Lisan ("Edit Pilihan" & "Hapus Pilihan") dan
// formulir penilaian dosen (indikator yang dicentang dinilai sekaligus lewat "Simpan penilaian").
// Kotak centang baris: [data-select-row] (value = id); "pilih semua": [data-select-all]. isSelected(id) dipakai modal
// Edit Pilihan untuk menampilkan isian baris terpilih saja (isian baris lain dinonaktifkan agar tidak terkirim).
Alpine.data('rowSelection', () => ({
    ids: [],
    // Kolom terpilih (opsional): kotak centang [data-select-col] di judul kolom, mis. bentuk penilaian di tabel Indikator.
    cols: [],
    init() {
        this.sync();
    },
    // Boleh bersarang (mis. kartu rumus di dalam halaman Indikator): hanya kotak centang yang [data-row-selection]
    // terdekatnya adalah akar komponen ini (atribut itu wajib ditulis di markup akar).
    owned(selector) {
        return [...this.$root.querySelectorAll(selector)].filter((el) => el.closest('[data-row-selection]') === this.$root);
    },
    pick(event) {
        if (event.target.matches('[data-select-all]')) {
            this.owned('[data-select-row]').forEach((box) => {
                box.checked = event.target.checked;
            });
        }
        this.sync();
    },
    sync() {
        const boxes = this.owned('[data-select-row]');
        this.ids = boxes.filter((box) => box.checked).map((box) => box.value);
        this.cols = this.owned('[data-select-col]:checked').map((box) => box.value);
        const all = this.owned('[data-select-all]')[0];
        if (all) all.checked = boxes.length > 0 && this.ids.length === boxes.length;
    },
    isSelected(id) {
        return this.ids.includes(String(id));
    },
    isColSelected(key) {
        return this.cols.includes(String(key));
    },
    get count() {
        return this.ids.length + this.cols.length;
    },
    get noneSelected() {
        return this.ids.length === 0 && this.cols.length === 0;
    },
}));
