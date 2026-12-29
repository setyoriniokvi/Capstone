/** Urutkan baris (<x-sort-by>). */
import Alpine from '../support/alpine';

// Dropdown "Urutkan" (komponen <x-sort-by>): urutkan anak [data-sort-item] dari setiap [data-sort-list] di dalam cakupan
// [data-sort-scope] terdekat menurut data-sort-<kunci>. Angka dibandingkan sebagai angka, teks secara alfabet (bahasa
// Indonesia, angka di dalam teks dibaca sebagai angka); nilai kosong selalu di akhir; nilai sama → urutan awal.
// Baris [data-sort-follow] tepat setelah item ikut pindah; baris lain tetap di bawah. Sel [data-sort-no] dinomori ulang.
const SORT_COLLATOR = new Intl.Collator('id', { numeric: true, sensitivity: 'base' });

// Menu tombol "Sort": posisi fixed tepat di bawah tombol (rata kanan; naik ke atas bila tidak muat) agar tidak terpotong
// kartu ber-overflow-hidden. Ditutup saat klik di luar, Escape, gulir, atau ubah ukuran jendela.
function placeSortMenu(button, menu) {
    const rect = button.getBoundingClientRect();
    const width = menu.offsetWidth || 224;
    const height = menu.offsetHeight;
    menu.style.left = `${Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8))}px`;
    const below = rect.bottom + 6;
    const fitsBelow = below + height <= window.innerHeight - 8;
    menu.style.top = `${fitsBelow || rect.top - height - 6 < 8 ? below : rect.top - height - 6}px`;
}

const sortMenuMethods = {
    toggleMenu() {
        this.open = !this.open;
        if (this.open) this.$nextTick(() => placeSortMenu(this.$refs.button, this.$refs.menu));
    },
    closeMenu() {
        this.open = false;
    },
};

// Mode server: pilihan berupa tautan (?urut=&arah=), komponen ini hanya membuka / menutup menu.
Alpine.data('sortMenu', () => ({
    open: false,
    ...sortMenuMethods,
}));

Alpine.data('sortBy', () => ({
    open: false,
    key: '',
    dir: 'asc',
    ...sortMenuMethods,
    init() {
        this.key = this.$el.dataset.default ?? '';
        this.dir = this.$el.dataset.dir === 'desc' ? 'desc' : 'asc';
        this.$nextTick(() => this.apply());
    },
    pickKey(event) {
        this.key = event.currentTarget.dataset.key;
        this.closeMenu();
        this.apply();
    },
    pickDir(event) {
        this.dir = event.currentTarget.dataset.dir;
        this.closeMenu();
        this.apply();
    },
    apply() {
        const target = this.$root.dataset.sortTarget;
        const scope = target ? document.querySelector(target) : this.$root.closest('[data-sort-scope]');
        if (!scope || this.key === '') return;
        const attr = `data-sort-${this.key}`;
        const sign = this.dir === 'desc' ? -1 : 1;
        scope.querySelectorAll('[data-sort-list]').forEach((list) => {
            if (list.closest('[data-sort-scope]') !== scope) return;
            const groups = [];
            const tail = [];
            let current = null;
            [...list.children].forEach((el) => {
                if (el.hasAttribute('data-sort-item')) {
                    if (el.dataset.sortOrigin === undefined) el.dataset.sortOrigin = String(groups.length);
                    current = [el];
                    groups.push(current);
                } else if (current && el.hasAttribute('data-sort-follow')) {
                    current.push(el);
                } else if (groups.length > 0) {
                    current = null;
                    tail.push(el);
                }
            });
            groups.sort((a, b) => {
                const va = (a[0].getAttribute(attr) ?? '').trim();
                const vb = (b[0].getAttribute(attr) ?? '').trim();
                let result;
                if (va === '' || vb === '') {
                    result = Number(va === '') - Number(vb === '');
                } else {
                    const na = Number(va);
                    const nb = Number(vb);
                    result = sign * (Number.isNaN(na) || Number.isNaN(nb) ? SORT_COLLATOR.compare(va, vb) : na - nb);
                }
                return result || Number(a[0].dataset.sortOrigin) - Number(b[0].dataset.sortOrigin);
            });
            const anchor = tail[0] ?? null;
            // Nomor urut hanya untuk baris yang tampil (baris tersaring disembunyikan dengan atribut hidden)
            let number = 0;
            groups.forEach((group) => {
                group.forEach((el) => list.insertBefore(el, anchor));
                if (!group[0].hidden) number += 1;
                group[0].querySelectorAll('[data-sort-no]').forEach((cell) => {
                    cell.textContent = String(number);
                });
            });
        });
        scope.dispatchEvent(new CustomEvent('sorted'));
    },
}));
