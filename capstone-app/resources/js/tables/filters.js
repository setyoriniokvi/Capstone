/** Cari & saring baris tabel / daftar langsung di browser. */
import Alpine from '../support/alpine';
import { filterChecks, passesFilters, rememberFilter } from '../support/row-filters';

// Daftar yang semua barisnya sudah dimuat: cari (data-search) + dropdown [data-filter] langsung di browser.
// Baris = [data-filter-item]; "empty" dipakai pesan "tidak ada yang cocok".
Alpine.data('listFilter', () => ({
    query: '',
    count: 0,
    empty: false,
    init() {
        const input = this.$root.querySelector('[data-filter-search]');
        this.query = (input?.value ?? '').trim().toLowerCase();
        this.apply();
    },
    search(event) {
        this.query = event.target.value.trim().toLowerCase();
        this.apply();
    },
    filter(event) {
        rememberFilter(event.target);
        this.apply();
    },
    apply() {
        const checks = filterChecks(this.$root);
        const rows = [...this.$root.querySelectorAll('[data-filter-item]')];
        let visible = 0;
        rows.forEach((row) => {
            row.hidden = (this.query !== '' && !(row.dataset.search ?? '').includes(this.query)) || !passesFilters(row, checks);
            if (!row.hidden) visible += 1;
            row.querySelectorAll('[data-sort-no]').forEach((cell) => {
                cell.textContent = String(visible);
            });
        });
        // Kelompok (mis. per tanggal deadline) disembunyikan bila tidak ada baris yang tampil
        this.$root.querySelectorAll('[data-filter-section]').forEach((section) => {
            section.hidden = !section.querySelector('[data-filter-item]:not([hidden])');
        });
        this.count = visible;
        this.empty = visible === 0 && rows.length > 0;
    },
}));

// Tabel Plotting (tim & dosen): cari + satu tombol "Filter" berisi kotak centang beberapa kelompok — langsung di browser.
// Dalam satu kelompok centang digabung "atau", antar kelompok "dan". Baris [data-row] membawa data-search (teks kecil)
// dan satu atribut data per kelompok (nilai dipisah "|"); kotak centang [data-filter-group] menyebut nama atribut itu
// dalam bentuk dataset (mis. data-filter-group="quotaSource" ↔ data-quota-source pada baris). Komponen boleh bersarang
// (mis. daftar tim di modal Detail Plottingan di dalam tabel dosen): tiap komponen hanya mengurus elemen yang
// [data-table-filter] terdekatnya adalah akarnya sendiri (atribut itu wajib ditulis di markup akar komponen).
Alpine.data('tableFilter', () => ({
    query: '',
    picked: {},
    menuOpen: false,
    active: 0,
    count: 0,
    empty: false,
    init() {
        this.apply();
    },
    owned(selector) {
        return [...this.$root.querySelectorAll(selector)].filter((el) => el.closest('[data-table-filter]') === this.$root);
    },
    search(event) {
        this.query = event.target.value.trim().toLowerCase();
        this.apply();
    },
    toggleMenu() {
        this.menuOpen = !this.menuOpen;
    },
    closeMenu() {
        this.menuOpen = false;
    },
    pick() {
        const picked = {};
        this.owned('[data-filter-group]:checked').forEach((box) => {
            (picked[box.dataset.filterGroup] ??= []).push(box.value);
        });
        this.picked = picked;
        this.active = Object.values(picked).reduce((total, values) => total + values.length, 0);
        this.apply();
    },
    reset() {
        this.owned('[data-filter-group]').forEach((box) => {
            box.checked = false;
        });
        this.pick();
    },
    get hasActive() {
        return this.active > 0;
    },
    apply() {
        const groups = Object.entries(this.picked);
        const rows = this.owned('[data-row]');
        let visible = 0;
        rows.forEach((row) => {
            row.hidden = (this.query !== '' && !row.dataset.search.includes(this.query))
                || groups.some(([group, values]) => !values.some((value) => (row.dataset[group] ?? '').split('|').includes(value)));
            if (!row.hidden) visible += 1;
        });
        this.count = visible;
        this.empty = visible === 0 && rows.length > 0;
    },
}));

// Cari + filter kategori langsung di browser untuk baris ber-data-search (teks kecil) & data-category (Penilaian dosen).
Alpine.data('tableSearch', () => ({
    query: '',
    category: '',
    empty: false,
    init() {
        this.query = (this.$refs.query?.value ?? '').trim().toLowerCase();
        this.category = this.$refs.category?.value ?? '';
        this.apply();
    },
    search(event) {
        this.query = event.target.value.trim().toLowerCase();
        this.apply();
    },
    pick(event) {
        this.category = event.target.value;
        this.apply();
    },
    apply() {
        const rows = this.$root.querySelectorAll('[data-search]');
        let visible = 0;
        rows.forEach((row) => {
            row.hidden = (this.query !== '' && !row.dataset.search.includes(this.query))
                || (this.category !== '' && row.dataset.category !== this.category);
            if (!row.hidden) visible += 1;
        });
        this.empty = rows.length > 0 && visible === 0;
    },
}));

// Tab "Log Bimbingan" dosen: cari langsung di browser; satu <tbody data-search> per tim (nama tim, tanggal, catatan,
// dan feedback seluruh sesinya) disembunyikan bila tidak cocok.
Alpine.data('logSearch', () => ({
    empty: false,
    search(event) {
        const query = event.target.value.trim().toLowerCase();
        let visible = 0;
        this.$root.querySelectorAll('tbody[data-search]').forEach((group) => {
            group.hidden = query !== '' && !group.dataset.search.includes(query);
            if (!group.hidden) visible += 1;
        });
        this.empty = visible === 0;
    },
}));

// Kartu To Do: sembunyikan tindakan dengan deadline lebih dari N hari ke depan (data-due-days); tanpa deadline/terlambat selalu tampil.
Alpine.data('todoFilter', () => ({
    range: 7,
    empty: false,
    init() {
        this.range = Number(this.$el.dataset.range) || 7;
        this.apply();
    },
    change(event) {
        this.range = Number(event.target.value);
        this.apply();
    },
    apply() {
        let visible = 0;
        this.$root.querySelectorAll('[data-due-days]').forEach((item) => {
            const days = item.dataset.dueDays;
            item.hidden = days !== '' && Number(days) > this.range;
            if (!item.hidden) visible += 1;
        });
        this.empty = visible === 0;
    },
}));

// Daftar dosen di Kuota Dosen: cari kode/nama (data-search) + filter peminatan (data-category) langsung di browser,
// area gulir setinggi 10,5 baris (baris ke-11 terlihat setengah) dan tombol panah ke bawah bila baris tampil > 10.
Alpine.data('peekTable', () => ({
    query: '',
    category: '',
    empty: false,
    overflow: false,
    atEnd: false,
    init() {
        this.apply();
        window.addEventListener('resize', () => this.measure());
    },
    search(event) {
        this.query = event.target.value.trim().toLowerCase();
        this.apply();
    },
    pick(event) {
        this.category = event.target.value;
        this.apply();
    },
    apply() {
        const rows = this.$root.querySelectorAll('[data-search]');
        let visible = 0;
        rows.forEach((row) => {
            row.hidden = (this.query !== '' && !row.dataset.search.includes(this.query))
                || (this.category !== '' && row.dataset.category !== this.category);
            if (!row.hidden) visible += 1;
        });
        this.empty = rows.length > 0 && visible === 0;
        this.$nextTick(() => this.measure());
    },
    measure() {
        const box = this.$refs.rows;
        if (!box) return;
        const rows = [...box.querySelectorAll('[data-search]')].filter((row) => !row.hidden);
        this.overflow = rows.length > 10;
        box.style.maxHeight = this.overflow ? `${rows[10].offsetTop + rows[10].offsetHeight / 2}px` : '';
        this.track();
    },
    track() {
        const box = this.$refs.rows;
        this.atEnd = box.scrollTop + box.clientHeight >= box.scrollHeight - 2;
    },
    get showArrow() {
        return this.overflow && !this.atEnd;
    },
    down() {
        const box = this.$refs.rows;
        box.scrollBy({ top: box.clientHeight * 0.8, behavior: 'smooth' });
    },
}));
