/** Formulir penilaian dosen. */
import Alpine from '../support/alpine';

// Tabel penilaian dosen: centang indikator (satu per satu, semua indikator satu CLO lewat centang baris judul CLO, atau
// semua) untuk menilainya sekaligus. Jenis centang (data-kind): both = skenario 1 (interval + lisan sekaligus),
// doc / oral = skenario 2 (kolom Dokumen & Lisan dicentang terpisah). Nilai pada baris tercentang PALING ATAS yang aktif;
// dropdown baris tercentang lainnya mati (kelas score-mirror, tetap terkirim) dan mengikuti nilainya — interval dibatasi
// data-max tiap indikator. Baris yang tidak dicentang dinilai sendiri. Skenario 1 (data-mode="sequential"): CLO berikutnya
// terkunci sampai CLO sebelumnya lengkap. Submit Final aktif bila semua indikator terisi (indikator lisan dengan
// interval > 0 wajib lisan). data-locked = sebelum jendela penilaian dibuka / admin (lihat saja).
const HINT_KEY = 'capstone.penilaian.info-centang';

Alpine.data('scoreSheet', () => ({
    missing: 0,
    locked: false,
    // Simpan otomatis sebagai draft: setiap perubahan interval / lisan dikirim ±0,6 dtk setelah berhenti mengubah,
    // dan dikirim seketika (keepalive) bila halaman ditinggalkan sebelum sempat tersimpan.
    autosave: false,
    saveState: 'idle', // idle | pending | saving | saved | error
    savedAt: '',
    wasFinal: false,
    dirty: false,
    timer: null,
    inFlight: false,
    // Pop-up info saat dosen pertama kali mencentang >= 2 baris (sekali per halaman; "Jangan tampilkan lagi" diingat
    // per browser di localStorage)
    hintOpen: false,
    hintShown: false,
    init() {
        this.locked = this.$el.dataset.locked === 'true';
        this.autosave = this.$el.dataset.autosave === 'true';
        this.savedAt = this.$el.dataset.savedAt || '';
        if (this.savedAt) this.saveState = 'saved';
        this.sync();
        const form = document.getElementById('nilai-form');
        if (form) {
            // Simpan Final mengirim semua isian sendiri: batalkan simpan otomatis yang tertunda
            form.addEventListener('submit', () => {
                clearTimeout(this.timer);
                this.dirty = false;
            });
        }
        window.addEventListener('pagehide', () => {
            if (this.dirty) this.save(true);
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden' && this.dirty) this.save(true);
        });
    },
    schedule() {
        if (!this.autosave) return;
        this.dirty = true;
        this.saveState = 'pending';
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.save(false), 600);
    },
    async save(leaving) {
        const form = document.getElementById('nilai-form');
        if (!form || !this.dirty) return;
        if (this.inFlight && !leaving) {
            // Sedang mengirim: kirim ulang setelah selesai agar perubahan terakhir ikut tersimpan
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.save(false), 400);
            return;
        }
        clearTimeout(this.timer);
        this.dirty = false;
        this.inFlight = true;
        this.saveState = 'saving';
        const body = new FormData(form);
        body.set('mode', 'draft');
        body.set('autosave', '1');
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                keepalive: leaving,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok) throw new Error(String(response.status));
            this.applySaved(await response.json());
        } catch {
            this.dirty = true;
            this.saveState = 'error';
        } finally {
            this.inFlight = false;
        }
    },
    applySaved(data) {
        if (data.status === 'none') {
            this.saveState = 'idle';
            return;
        }
        this.savedAt = data.saved_at || '';
        this.wasFinal = this.wasFinal || Boolean(data.was_final);
        this.saveState = this.dirty ? 'pending' : 'saved';
        const scored = new Set((data.scored || []).map(String));
        // Baris hijau = indikator yang sudah tersimpan nilainya; progres & status di judul halaman ikut diperbarui
        this.$root.querySelectorAll('tr[data-clo]').forEach((row) => {
            const select = row.querySelector('[data-interval]');
            if (!select) return;
            const on = scored.has(select.dataset.interval);
            row.classList.toggle('bg-ok-tint', on);
            row.toggleAttribute('data-scored', on);
        });
        const count = this.$root.querySelector('[data-scored-count]');
        if (count) count.textContent = String(scored.size);
        const bar = this.$root.querySelector('#nilai-form [role="progressbar"]');
        if (bar) {
            bar.setAttribute('aria-valuenow', String(Math.min(scored.size, data.total)));
            const fill = bar.firstElementChild;
            if (fill) fill.style.width = `${data.total > 0 ? Math.round((scored.size / data.total) * 100) : 0}%`;
        }
        document.querySelectorAll('[data-status-badge]').forEach((badge) => {
            badge.hidden = badge.dataset.statusBadge !== (data.status === 'final' ? 'final' : 'belum');
        });
    },
    get saveLabel() {
        if (!this.autosave) return 'Penilaian dikunci';
        if (this.saveState === 'pending' || this.saveState === 'saving') return 'Menyimpan draft…';
        if (this.saveState === 'error') return 'Gagal menyimpan otomatis, periksa koneksi lalu ubah isian lagi';
        if (this.saveState === 'saved') {
            return `Draft tersimpan otomatis${this.savedAt ? ` pukul ${this.savedAt}` : ''}${this.wasFinal ? ', klik Submit Final lagi agar terlihat mahasiswa' : ''}`;
        }
        return 'Perubahan tersimpan otomatis sebagai draft';
    },
    get saveTone() {
        if (this.saveState === 'error') return 'text-bad-ink';
        if (this.saveState === 'saved') return 'text-ok-ink';
        return 'text-muted';
    },
    boxes(selector = '[data-select-row]') {
        return [...this.$root.querySelectorAll(selector)];
    },
    change(event) {
        const target = event.target;
        // Centang semua / satu CLO berlaku untuk jenis centangnya: both (skenario 1), doc / oral (skenario 2)
        const kind = target.dataset.kind || 'both';
        if (target.matches('[data-select-all]')) {
            this.boxes(`[data-select-row][data-kind="${kind}"]`).filter((box) => !box.disabled).forEach((box) => { box.checked = target.checked; });
        }
        if (target.dataset.selectGroup !== undefined) {
            this.boxes(`[data-select-row][data-kind="${kind}"][data-clo="${target.dataset.selectGroup}"]`).filter((box) => !box.disabled)
                .forEach((box) => { box.checked = target.checked; });
        }
        this.sync();
        if (target.checked && target.matches('[data-select-row], [data-select-group], [data-select-all]')) this.maybeHint();
        // Perubahan interval / pemahaman lisan, atau centang yang membuat baris mengikuti nilai baris lain → simpan otomatis
        if (target.matches('[data-interval], [data-oral], [data-select-row], [data-select-group], [data-select-all]')) this.schedule();
    },
    maybeHint() {
        if (this.hintShown || this.locked) return;
        try {
            if (localStorage.getItem(HINT_KEY) === '1') return;
        } catch {
            // penyimpanan tidak tersedia: tetap tampilkan sekali per halaman
        }
        const kinds = [...new Set(this.boxes().map((box) => box.dataset.kind || 'both'))];
        const many = kinds.some((kind) => this.boxes(`[data-select-row][data-kind="${kind}"]`).filter((box) => box.checked && !box.disabled).length >= 2);
        if (!many) return;
        this.hintShown = true;
        this.hintOpen = true;
        this.$nextTick(() => this.$refs.hintOk?.focus());
    },
    closeHint() {
        if (this.$refs.hintMute?.checked) {
            try {
                localStorage.setItem(HINT_KEY, '1');
            } catch {
                // penyimpanan tidak tersedia
            }
        }
        this.hintOpen = false;
    },
    mirror(selects, value, clamp) {
        selects.forEach((select) => {
            select.value = clamp && value !== '' ? String(Math.min(Number(value), Number(select.dataset.max))) : value;
        });
    },
    lock(select, on) {
        if (!select) return;
        select.classList.toggle('score-mirror', on);
        select.tabIndex = on ? -1 : 0;
        if (on) select.setAttribute('aria-disabled', 'true'); else select.removeAttribute('aria-disabled');
    },
    interval(id) {
        return this.$root.querySelector(`[data-interval="${id}"]`);
    },
    oral(id) {
        return this.$root.querySelector(`[data-oral="${id}"]`);
    },
    // Indikator lengkap: interval terisi, dan lisan terisi bila indikatornya berlisan (interval 0 = tanpa lisan)
    filled(id) {
        const select = this.interval(id);
        const o = this.oral(id);
        return Boolean(select) && select.value !== '' && (!o || select.value === '0' || o.value !== '');
    },
    sync() {
        this.boxes('[data-interval]').forEach((select) => this.lock(select, false));
        this.boxes('[data-oral]').forEach((select) => this.lock(select, false));
        const kinds = [...new Set(this.boxes().map((box) => box.dataset.kind || 'both'))];
        kinds.forEach((kind) => {
            const rows = this.boxes(`[data-select-row][data-kind="${kind}"]`);
            const checked = rows.filter((box) => box.checked && !box.disabled).map((box) => box.value);
            // Baris tercentang paling atas = sumber nilai; baris tercentang lainnya mati & mengikuti nilainya
            if (kind !== 'oral' && checked.length) {
                checked.slice(1).forEach((id) => this.lock(this.interval(id), true));
                this.mirror(checked.slice(1).map((id) => this.interval(id)), this.interval(checked[0]).value, true);
            }
            if (kind !== 'doc') {
                const orals = checked.filter((id) => this.oral(id));
                if (orals.length) {
                    orals.slice(1).forEach((id) => this.lock(this.oral(id), true));
                    this.mirror(orals.slice(1).map((id) => this.oral(id)), this.oral(orals[0]).value, false);
                }
            }
            // Centang baris judul CLO & centang semua: penuh / sebagian
            this.boxes(`[data-select-group][data-kind="${kind}"]`).forEach((group) => {
                const own = rows.filter((box) => box.dataset.clo === group.dataset.selectGroup);
                const on = own.filter((box) => box.checked).length;
                group.checked = on > 0 && on === own.length;
                group.indeterminate = on > 0 && on < own.length;
            });
            const all = this.$root.querySelector(`[data-select-all][data-kind="${kind}"]`);
            if (all) {
                const on = rows.filter((box) => box.checked).length;
                all.checked = on > 0 && on === rows.length;
                all.indeterminate = on > 0 && on < rows.length;
            }
        });
        if (this.$root.dataset.mode === 'sequential' && !this.locked) this.sequence();

        this.missing = this.boxes('[data-interval]').filter((select) => !this.filled(select.dataset.interval)).length;
    },
    // Skenario 1: CLO dinilai berurutan — CLO berikutnya terkunci (dropdown & centang mati) sampai semua indikator
    // CLO sebelumnya terisi. Dropdown yang mati tidak ikut terkirim, sehingga nilai tersimpannya tidak berubah.
    sequence() {
        let blocked = false;
        this.boxes('tbody[data-group]').forEach((group) => {
            const rows = [...group.querySelectorAll('tr[data-clo]')];
            group.querySelectorAll('[data-select-row], [data-select-group], [data-interval], [data-oral]').forEach((el) => {
                el.disabled = blocked;
                if (blocked && el.type === 'checkbox') el.checked = false;
            });
            group.querySelector('[data-group-lock]')?.toggleAttribute('hidden', !blocked);
            rows.forEach((row) => row.classList.toggle('opacity-60', blocked));
            if (!blocked && !rows.every((row) => this.filled(row.querySelector('[data-interval]')?.dataset.interval))) blocked = true;
        });
    },
    get finalLocked() {
        return this.locked || this.missing > 0;
    },
    get finalTitle() {
        return this.missing > 0 ? `Masih ${this.missing} indikator belum diisi` : 'Simpan sebagai nilai final';
    },
}));
