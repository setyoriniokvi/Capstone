/** Tabel lebar (<x-scroll-pager>): geser ke samping dan bekukan kolom. */
import Alpine from '../support/alpine';

// Tabel lebar yang digeser ke samping: tombol < / > menggeser sekitar satu layar (x-ref="scroller").
// Tombol hanya tampil bila masih ada sisi yang bisa dituju.
// Bekukan kolom (semua x-scroll-pager, layar ≥ sm): kotak centang "Bekukan kolom" tampil bila tabel bisa digeser ke
// samping; mencentangnya membuka popup pilihan kolom → Bekukan. Kolom terpilih dibuat sticky di kiri, berurutan rapat
// (kolom yang tidak dipilih ikut tergeser di bawahnya). Kolom dipetakan memakai colspan / rowspan; lebar kolom diukur
// dari tata letak tabel saat tidak dibekukan. freeze="N" = pilihan awal N kolom pertama.
const FREEZE_WIDE = window.matchMedia('(min-width: 640px)');

// Latar sel beku harus pekat agar isi kolom yang digeser tidak tembus: pakai latar sel / baris / bagian tabel pertama
// yang pekat (latar transparan sebagian dilewati), bawaan warna surface.
function colorAlpha(color) {
    const m = color.match(/\/\s*([\d.]+)(%?)\s*\)$/) || color.match(/^rgba\([^)]*,\s*([\d.]+)(%?)\s*\)$/);
    if (!m) return color === 'transparent' ? 0 : 1;
    return Number(m[1]) / (m[2] ? 100 : 1);
}

function opaqueBackground(cell, stop) {
    for (let el = cell; el && el !== stop; el = el.parentElement) {
        const color = getComputedStyle(el).backgroundColor;
        if (color && colorAlpha(color) >= 1) return color;
    }
    return 'var(--color-surface)';
}

// Peta sel tabel: tiap sel beserta kolom awal & lebar span-nya (colspan / rowspan diperhitungkan per bagian tabel)
function tableGrid(table) {
    const cells = [];
    [table.tHead, ...table.tBodies, table.tFoot].filter(Boolean).forEach((section) => {
        const taken = [];
        [...section.rows].forEach((row, r) => {
            let col = 0;
            [...row.cells].forEach((cell) => {
                while (taken[r]?.[col]) col += 1;
                const span = Math.max(1, cell.colSpan || 1);
                const rows = Math.max(1, cell.rowSpan || 1);
                for (let rr = r; rr < r + rows; rr += 1) {
                    taken[rr] ??= [];
                    for (let cc = col; cc < col + span; cc += 1) taken[rr][cc] = true;
                }
                cells.push({ cell, col, span, head: section === table.tHead });
                col += span;
            });
        });
    });
    return cells;
}

// Nama kolom untuk popup: teks judul (judul bertingkat digabung "·"); kolom tanpa teks → kotak centang / nomor kolom
function tableColumns(table) {
    const grid = tableGrid(table);
    const count = grid.reduce((max, { col, span }) => Math.max(max, col + span), 0);
    const names = Array.from({ length: count }, () => []);
    grid.filter(({ head }) => head).forEach(({ cell, col, span }) => {
        const text = cell.textContent.replace(/\s+/g, ' ').trim();
        for (let c = col; c < col + span; c += 1) if (text && !names[c].includes(text)) names[c].push(text);
    });
    return names.map((parts, index) => {
        if (parts.length) return { index, label: parts.join(' · ') };
        const box = grid.find(({ col, span }) => col === index && span === 1)?.cell.querySelector('input[type=checkbox]');
        return { index, label: box ? 'Kotak centang' : `Kolom ${index + 1}` };
    });
}

const FREEZE_PREFIX = 'capstone.bekukan.v2:';

Alpine.data('scrollPager', () => ({
    canLeft: false,
    canRight: false,
    overflows: false,
    freezeWide: FREEZE_WIDE.matches,
    frozenOn: false,
    frozenCols: [],
    freezeOpen: false,
    freezeColumns: [],
    freezeKey: '',
    init() {
        const preset = Number(this.$el.dataset.freeze) || 0;
        const index = [...document.querySelectorAll('[data-scroll-pager]')].indexOf(this.$el);
        this.freezeKey = `${FREEZE_PREFIX}${location.pathname}:${index}`;
        // Pilihan tersimpan (on + kolom); bawaan: freeze="N" → N kolom pertama langsung dibekukan
        this.frozenCols = Array.from({ length: preset }, (_, i) => i);
        this.frozenOn = preset > 0;
        try {
            const saved = JSON.parse(localStorage.getItem(this.freezeKey) || 'null');
            if (saved && Array.isArray(saved.cols)) {
                this.frozenCols = saved.cols.map(Number).filter((n) => Number.isInteger(n) && n >= 0);
                this.frozenOn = Boolean(saved.on) && this.frozenCols.length > 0;
            }
        } catch {
            // penyimpanan tidak tersedia / rusak: pakai bawaan
        }
        this.update();
        this.$nextTick(() => this.applyFreeze());
        FREEZE_WIDE.addEventListener('change', () => {
            this.freezeWide = FREEZE_WIDE.matches;
            this.applyFreeze();
        });
        const observer = new ResizeObserver(() => {
            this.update();
            this.applyFreeze();
        });
        observer.observe(this.$refs.scroller);
        const table = this.$refs.scroller.querySelector('table');
        if (table) observer.observe(table);
    },
    get showFreezeBar() {
        return this.freezeWide && this.overflows;
    },
    get frozenSummary() {
        return `${this.frozenCols.length} kolom dibekukan`;
    },
    get noneChosen() {
        return !this.freezeColumns.some((column) => column.checked);
    },
    // Centang → popup pilih kolom (centang baru menyala setelah Bekukan); hapus centang → lepas kolom beku
    toggleFreeze() {
        if (this.frozenOn) {
            this.frozenOn = false;
            this.saveFreeze();
            this.applyFreeze();
        } else {
            this.openFreeze();
        }
    },
    openFreeze() {
        const table = this.$refs.scroller.querySelector('table');
        if (!table) return;
        // Belum pernah memilih: kolom pertama tercentang sebagai saran
        const chosen = new Set(this.frozenCols.length ? this.frozenCols : [0]);
        this.freezeColumns = tableColumns(table).map((column) => ({ ...column, checked: chosen.has(column.index) }));
        this.freezeOpen = true;
    },
    closeFreeze() {
        this.freezeOpen = false;
    },
    pickColumn(event) {
        const index = Number(event.target.value);
        this.freezeColumns = this.freezeColumns.map((column) => (column.index === index ? { ...column, checked: event.target.checked } : column));
    },
    applyChoice() {
        this.frozenCols = this.freezeColumns.filter((column) => column.checked).map((column) => column.index);
        this.frozenOn = this.frozenCols.length > 0;
        this.freezeOpen = false;
        this.saveFreeze();
        this.applyFreeze();
    },
    saveFreeze() {
        try {
            localStorage.setItem(this.freezeKey, JSON.stringify({ on: this.frozenOn, cols: this.frozenCols }));
        } catch {
            // penyimpanan tidak tersedia: pilihan berlaku sampai halaman dimuat ulang
        }
    },
    applyFreeze() {
        const table = this.$refs.scroller.querySelector('table');
        if (!table) return;
        table.querySelectorAll('.freeze-cell').forEach((cell) => {
            cell.classList.remove('freeze-cell', 'freeze-edge');
            cell.style.removeProperty('left');
            cell.style.removeProperty('--freeze-bg');
        });
        const chosen = new Set(this.frozenCols);
        const on = this.frozenOn && chosen.size > 0 && FREEZE_WIDE.matches;
        // border-separate saat dibekukan: garis tiap sel ikut membeku (border-collapse = garis milik tabel, isi tembus)
        table.classList.toggle('freeze-table', on);
        if (!on) return;
        // Ukur dulu semua (tanpa sticky), baru terapkan — agar tidak memicu tata letak berulang.
        // Lebar kolom dari sel yang hanya menempati satu kolom; posisi kiri = jumlah lebar kolom beku di sebelah kirinya.
        const grid = tableGrid(table);
        const width = [];
        grid.forEach(({ cell, col, span }) => {
            if (span === 1 && width[col] === undefined) width[col] = cell.offsetWidth;
        });
        const last = Math.max(...chosen);
        const offset = (col) => [...chosen].filter((c) => c < col).reduce((sum, c) => sum + (width[c] ?? 0), 0);
        const cells = grid
            .filter(({ col, span }) => Array.from({ length: span }, (_, i) => col + i).every((c) => chosen.has(c)))
            .map(({ cell, col, span }) => ({ cell, edge: col + span - 1 === last, left: offset(col), bg: opaqueBackground(cell, table.parentElement) }));
        cells.forEach(({ cell, edge, left, bg }) => {
            cell.classList.add('freeze-cell');
            cell.classList.toggle('freeze-edge', edge);
            cell.style.left = `${left}px`;
            cell.style.setProperty('--freeze-bg', bg);
        });
    },
    update() {
        const el = this.$refs.scroller;
        this.canLeft = el.scrollLeft > 1;
        this.canRight = el.scrollLeft + el.clientWidth < el.scrollWidth - 1;
        this.overflows = el.scrollWidth > el.clientWidth + 1;
    },
    // Geser sekitar satu layar tabel ke kiri / kanan
    left() {
        this.$refs.scroller.scrollBy({ left: -this.step(), behavior: 'smooth' });
    },
    right() {
        this.$refs.scroller.scrollBy({ left: this.step(), behavior: 'smooth' });
    },
    step() {
        return Math.max(160, this.$refs.scroller.clientWidth * 0.8);
    },
}));
