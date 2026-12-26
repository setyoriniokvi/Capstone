/** Formulir periode: milestone, folder Drive, dan draf periode baru. */
import Alpine from '../support/alpine';

// Form milestone admin: jenis Dokumen (jenis dokumen + tipe file) atau Lainnya (tahapan); isian jenis lain dinonaktifkan.
Alpine.data('milestoneCategory', () => ({
    category: 'dokumen',
    init() {
        this.category = this.$el.dataset.category || 'dokumen';
    },
    change(event) {
        this.category = event.target.value;
    },
    get isDocument() {
        return this.category === 'dokumen';
    },
    get isOther() {
        return this.category !== 'dokumen';
    },
}));

/*
 * Periode baru (admin/periods/form, belum tersimpan): semua isian disusun di browser lalu dikirim sekaligus dengan
 * tombol "Buat Periode". Tanggal mulai & selesai terisi → Timeline muncul dan milestone dapat ditambah (modal);
 * milestone berjenis Dokumen → tersedia sebagai pilihan Folder Google Drive Database. Milestone dikirim sebagai JSON
 * (input draft_milestones), folder sebagai drive_folders[<kunci draf>]. Daftar & timeline digambar ulang lewat DOM
 * (build CSP Alpine tidak mengevaluasi ekspresi bebas). Tabel jadwal penilaian memakai set komponen bawaan.
 */
const DRAFT_DATE = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

const DRAFT_DAY = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

function draftEscape(text) {
    const span = document.createElement('span');
    span.textContent = text ?? '';
    return span.innerHTML;
}

function draftDay(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value ?? '')) return null;
    const [y, m, d] = value.split('-').map(Number);
    return new Date(y, m - 1, d);
}

Alpine.data('periodDraft', () => ({
    starts: null,
    ends: null,
    milestones: [],
    editing: null,
    expanded: false,
    seq: 0,
    labels: {},
    init() {
        this.labels = JSON.parse(this.$el.dataset.labels || '{}');
        try {
            this.milestones = JSON.parse(this.$el.dataset.oldMilestones || '[]');
        } catch {
            this.milestones = [];
        }
        this.seq = this.milestones.reduce((max, m) => Math.max(max, Number(String(m.key).replace(/\D/g, '')) || 0), 0);
        this.readDates();
        this.pickSource();
        let folders = {};
        try {
            folders = JSON.parse(this.$el.dataset.oldFolders || '{}');
        } catch {
            folders = {};
        }
        this.render(folders);
    },
    readDates() {
        this.starts = draftDay(this.$root.querySelector('#starts_on')?.value);
        this.ends = draftDay(this.$root.querySelector('#ends_on')?.value);
    },
    dates() {
        this.readDates();
        this.renderTimeline();
        this.renderList();
    },
    get hasRange() {
        return Boolean(this.starts && this.ends && this.ends > this.starts);
    },
    get noRange() {
        return !this.hasRange;
    },
    get weeks() {
        if (!this.hasRange) return 0;
        const days = Math.round((this.ends - this.starts) / 86400000);
        return Math.max(1, Math.ceil((days + 1) / 7));
    },
    get rangeLabel() {
        return this.hasRange ? `${DRAFT_DAY.format(this.starts)} – ${DRAFT_DAY.format(this.ends)}` : '';
    },
    get milestoneCount() {
        return `${this.milestones.length} milestone`;
    },
    get milestoneHeading() {
        return this.editing === null ? 'Tambah milestone' : 'Ubah milestone';
    },
    weekOf(value) {
        const due = new Date(value);
        if (!this.hasRange || Number.isNaN(due.getTime())) return null;
        const days = (due - this.starts) / 86400000;
        return Math.min(this.weeks, Math.max(1, Math.floor(days / 7) + 1));
    },

    // Jadwal bentuk penilaian data master bawaan (tbody data-source=""): atur input aktif / nonaktif sesuai tanda hapus.
    // (Dulu ada pilihan sumber data master; kini selalu bawaan — tanpa #master_source nilainya "".)
    pickSource() {
        const select = this.$root.querySelector('#master_source');
        const value = select ? select.value : '';
        this.$root.querySelectorAll('[data-source]').forEach((group) => {
            const own = group.dataset.source === value;
            group.hidden = !own;
            group.querySelectorAll('input').forEach((input) => {
                // Baris yang ditandai dihapus: jadwalnya tidak dikirim, tanda removed_components[] dikirim (dan sebaliknya)
                const removed = input.closest('tr')?.dataset.removed === 'true';
                input.disabled = !own || (input.hasAttribute('data-removed-flag') ? !removed : removed);
            });
        });
    },

    // Modal milestone (x-modal memakai expanded & close dari komponen ini)
    open() {
        this.expanded = true;
        const form = this.form();
        requestAnimationFrame(() => form?.querySelector('input[name=name]')?.focus({ preventScroll: true }));
    },
    close() {
        this.expanded = false;
    },
    form() {
        return this.$root.querySelector('[data-draft-milestone]');
    },
    newMilestone() {
        if (this.noRange) return;
        this.editing = null;
        this.fill({ category: 'dokumen', allowed_types: [], max_size_mb: 10 });
        this.open();
    },
    fill(m) {
        const form = this.form();
        form.reset();
        const set = (name, value) => {
            if (form.elements[name]) form.elements[name].value = value ?? '';
        };
        set('name', m.name);
        set('starts_at', m.starts_at);
        set('due_at', m.due_at);
        set('description', m.description);
        const category = form.elements.category;
        category.value = m.category || 'dokumen';
        category.dispatchEvent(new Event('change', { bubbles: true }));
        if (m.document_type) set('document_type', m.document_type);
        set('max_size_mb', m.max_size_mb ?? 10);
        if (m.kind && m.kind !== 'dokumen') set('kind', m.kind);
        form.querySelectorAll('input[name="allowed_types[]"]').forEach((box) => {
            box.checked = (m.allowed_types ?? []).includes(box.value);
            box.setCustomValidity('');
        });
        form.elements.due_at.setCustomValidity('');
    },
    saveMilestone(event) {
        const form = event.target;
        const value = (name) => (form.elements[name]?.value ?? '').trim();
        const category = value('category') || 'dokumen';
        const types = [...form.querySelectorAll('input[name="allowed_types[]"]:checked')].map((box) => box.value);
        const boxes = form.querySelectorAll('input[name="allowed_types[]"]');
        boxes.forEach((box) => box.setCustomValidity(''));
        if (category === 'dokumen' && types.length === 0 && boxes[0]) boxes[0].setCustomValidity('Pilih minimal satu tipe file.');
        const due = form.elements.due_at;
        due.setCustomValidity(value('starts_at') && value('due_at') && value('due_at') <= value('starts_at') ? 'Deadline harus setelah waktu dibuka.' : '');
        if (!form.reportValidity()) return;

        const milestone = {
            key: this.editing === null ? `d${++this.seq}` : this.milestones[this.editing].key,
            name: value('name'),
            category,
            kind: category === 'dokumen' ? 'dokumen' : value('kind'),
            document_type: category === 'dokumen' ? value('document_type') : null,
            allowed_types: category === 'dokumen' ? types : [],
            max_size_mb: category === 'dokumen' ? Number(value('max_size_mb')) || 10 : null,
            starts_at: value('starts_at'),
            due_at: value('due_at'),
            description: value('description'),
        };
        if (this.editing === null) this.milestones.push(milestone);
        else this.milestones.splice(this.editing, 1, milestone);
        this.milestones.sort((a, b) => a.due_at.localeCompare(b.due_at));
        this.editing = null;
        this.close();
        this.render();
    },
    listClick(event) {
        const button = event.target.closest('[data-action]');
        if (!button) return;
        const index = Number(button.dataset.index);
        if (button.dataset.action === 'edit') {
            this.editing = index;
            this.fill(this.milestones[index]);
            this.open();
        } else {
            this.milestones.splice(index, 1);
            this.render();
        }
    },

    render(folders = null) {
        const input = this.$root.querySelector('input[name=draft_milestones]');
        if (input) input.value = JSON.stringify(this.milestones);
        this.renderList();
        this.renderTimeline();
        this.syncFolders(folders);
    },
    describe(m) {
        const category = this.labels.categories?.[m.category] ?? m.category;
        const detail = m.category === 'dokumen'
            ? `${this.labels.documents?.[m.document_type] ?? m.document_type} (${(m.allowed_types ?? []).map((t) => this.labels.files?.[t] ?? t).join(', ')} · maks. ${m.max_size_mb ?? 10} MB)`
            : (this.labels.kinds?.[m.kind] ?? m.kind);
        const start = new Date(m.starts_at);
        const due = new Date(m.due_at);
        return { category, detail, range: `${DRAFT_DATE.format(start)} → ${DRAFT_DATE.format(due)}` };
    },
    renderList() {
        const list = this.$root.querySelector('[data-draft-list]');
        if (!list) return;
        list.hidden = this.milestones.length === 0;
        list.innerHTML = this.milestones.map((m, index) => {
            const info = this.describe(m);
            const week = this.weekOf(m.due_at);
            return `<li class="px-4 py-3 sm:px-6"><div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span class="w-14 shrink-0 tabular text-sm text-muted">${week ? `Mg ${week}` : '—'}</span>
                <div class="min-w-0 flex-1"><p class="font-medium">${draftEscape(m.name)}</p>
                <p class="text-sm text-muted"><span class="mr-1 rounded-md border border-rule bg-sunken px-1.5 py-0.5 text-caption font-medium">${draftEscape(info.category)}</span> ${draftEscape(info.detail)} · ${draftEscape(info.range)}</p></div>
                <button type="button" class="btn btn-secondary btn-sm" data-action="edit" data-index="${index}">Ubah</button>
                <button type="button" class="btn btn-ghost btn-sm text-bad-ink" data-action="remove" data-index="${index}" aria-label="Hapus ${draftEscape(m.name)}">Hapus</button>
            </div></li>`;
        }).join('');
    },
    renderTimeline() {
        const list = this.$root.querySelector('[data-draft-timeline]');
        if (!list || !this.hasRange) return;
        const weeks = this.weeks;
        const icon = this.$root.querySelector('template[data-doc-icon]')?.innerHTML ?? '';
        const byWeek = {};
        this.milestones.forEach((m) => {
            const week = this.weekOf(m.due_at);
            if (week) (byWeek[week] ??= []).push(m);
        });
        list.style.gridTemplateColumns = `repeat(${weeks}, minmax(0, 1fr))`;
        list.setAttribute('aria-label', `Timeline ${weeks} minggu`);
        let html = '';
        for (let w = 1; w <= weeks; w += 1) {
            const items = byWeek[w] ?? [];
            const start = new Date(this.starts.getTime() + (w - 1) * 7 * 86400000);
            const end = new Date(start.getTime() + 6 * 86400000);
            const tip = [`Minggu ${w} (${DRAFT_DAY.format(start)} – ${DRAFT_DAY.format(end)})`, ...items.map((m) => `• ${m.name} · deadline ${DRAFT_DATE.format(new Date(m.due_at))}`)].join('\n');
            html += `<li class="relative flex flex-col items-center" title="${draftEscape(tip)}">
                <span class="relative flex h-8 w-full items-center justify-center sm:h-9" aria-hidden="true">
                    ${w > 1 ? '<span class="absolute left-0 right-1/2 top-1/2 h-[3px] -translate-y-1/2 bg-rule-strong"></span>' : ''}
                    ${w < weeks ? '<span class="absolute left-1/2 right-0 top-1/2 h-[3px] -translate-y-1/2 bg-rule-strong"></span>' : ''}
                    <span class="relative grid h-3.5 w-3.5 shrink-0 place-items-center rounded-full border-2 sm:h-5 sm:w-5 ${items.length ? 'border-brand bg-brand-tint text-brand-deep' : 'border-rule-strong bg-surface text-muted'}">${items.length ? icon : ''}</span>
                </span>
                <span class="mt-1.5 tabular text-[0.6875rem] text-muted sm:text-caption">${w}<span class="sr-only">${items.length ? `, ${items.length} milestone` : ''}</span></span>
            </li>`;
        }
        list.innerHTML = html;
    },
    // Baris Folder Google Drive Database mengikuti milestone dokumen draf (kunci draf, label = nama milestone).
    syncFolders(values = null) {
        const box = this.$root.querySelector('[data-folder-rows]');
        const template = this.$root.querySelector('template[data-folder-template]');
        if (!box || !template) return;
        const documents = this.milestones.filter((m) => m.category === 'dokumen');
        const keys = documents.map((m) => m.key);
        box.querySelectorAll('[data-folder-row]').forEach((row) => {
            if (!keys.includes(row.dataset.key)) row.remove();
        });
        documents.forEach((m) => {
            let row = box.querySelector(`[data-folder-row][data-key="${m.key}"]`);
            if (!row) {
                row = template.content.firstElementChild.cloneNode(true);
                row.dataset.key = m.key;
                const input = row.querySelector('input');
                input.name = `drive_folders[${m.key}]`;
                input.id = `drive_folders.${m.key}`;
                row.querySelector('label').htmlFor = input.id;
                const value = values?.[m.key] ?? '';
                input.value = value;
                row.hidden = value === '';
                box.appendChild(row);
            }
            row.dataset.label = m.name;
            row.querySelector('[data-folder-label]').textContent = m.name;
        });
        window.dispatchEvent(new CustomEvent('drive-rows-changed'));
    },
}));

/*
 * Folder Google Drive Database (periode baru & ubah periode): satu baris per milestone dokumen, disembunyikan bila
 * belum diisi. Tombol "Tambah Folder" membuka modal: pilih milestone dokumen (dropdown) + tautan folder → Simpan
 * menampilkan barisnya; "Hapus" mengosongkan tautan dan menyembunyikan barisnya lagi (tersimpan kosong = dokumen
 * milestone itu tidak disinkronkan ke Drive). Folder tersimpan ke database bersama tombol Simpan/Buat Periode.
 */
Alpine.data('driveFolders', () => ({
    total: 0,
    shown: 0,
    available: 0,
    expanded: false,
    init() {
        this.refresh();
    },
    rows() {
        return [...this.$root.querySelectorAll('[data-folder-row]')];
    },
    refresh() {
        const rows = this.rows();
        const select = this.$refs.pick;
        const current = select.value;
        select.innerHTML = '';
        rows.filter((row) => row.hidden).forEach((row) => {
            select.appendChild(new Option(row.dataset.label, row.dataset.key));
        });
        if ([...select.options].some((option) => option.value === current)) select.value = current;
        this.total = rows.length;
        this.shown = rows.filter((row) => !row.hidden).length;
        this.available = select.options.length;
        if (this.available === 0) this.expanded = false;
    },
    get cannotAdd() {
        return this.available === 0;
    },
    get addTitle() {
        if (this.total === 0) return 'Tambahkan milestone berjenis Dokumen terlebih dahulu';
        return this.available === 0 ? 'Semua milestone dokumen sudah punya folder' : '';
    },
    open() {
        if (this.cannotAdd) return;
        this.$refs.url.value = '';
        this.$refs.pick.selectedIndex = 0;
        this.expanded = true;
        requestAnimationFrame(() => this.$refs.pick.focus({ preventScroll: true }));
    },
    close() {
        this.expanded = false;
    },
    save() {
        const row = this.rows().find((item) => item.dataset.key === this.$refs.pick.value);
        if (!row) return;
        row.querySelector('input').value = this.$refs.url.value.trim();
        row.hidden = false;
        this.close();
        this.refresh();
    },
    get noMilestones() {
        return this.total === 0;
    },
    get noFolders() {
        return this.total > 0 && this.shown === 0;
    },
    get hasFolders() {
        return this.shown > 0;
    },
    remove(event) {
        const row = event.target.closest('[data-folder-row]');
        row.querySelector('input').value = '';
        row.hidden = true;
        this.refresh();
    },
}));

/*
 * Periode baru: bentuk penilaian dosen tambahan (selain bawaan data master) disusun di browser dan dikirim sebagai
 * JSON (input draft_components): nama, penilai, dibuka & deadline (opsional).
 */
Alpine.data('draftComponents', () => ({
    items: [],
    expanded: false,
    init() {
        try {
            this.items = JSON.parse(this.$el.dataset.old || '[]');
        } catch {
            this.items = [];
        }
        this.render();
    },
    open() {
        const form = this.$root.querySelector('[data-draft-component]');
        form.reset();
        // Pilihan Jenis dokumen = jenis dokumen milestone draf (input draft_milestones milik periodDraft)
        let milestones = [];
        try {
            milestones = JSON.parse(document.querySelector('input[name=draft_milestones]')?.value || '[]');
        } catch {
            milestones = [];
        }
        const labels = JSON.parse(this.$root.dataset.documents || '{}');
        const used = new Set(milestones.filter((m) => m.category === 'dokumen' && m.document_type).map((m) => m.document_type));
        const types = Object.keys(labels).filter((type) => used.has(type));
        form.querySelector('[data-draft-doc-types]').innerHTML = types.map((type) => `<label class="flex min-h-[44px] items-center gap-3 text-sm text-ink">
            <input type="checkbox" class="checkbox" name="document_types[]" value="${draftEscape(type)}"> ${draftEscape(labels[type] ?? type)}</label>`).join('');
        form.querySelector('[data-draft-doc-empty]').hidden = types.length > 0;
        this.expanded = true;
        requestAnimationFrame(() => form.querySelector('input[name=label]')?.focus({ preventScroll: true }));
    },
    close() {
        this.expanded = false;
    },
    save(event) {
        const form = event.target;
        const value = (name) => (form.elements[name]?.value ?? '').trim();
        const roles = [...form.querySelectorAll('input[name="roles[]"]:checked')].map((box) => box.value);
        const boxes = form.querySelectorAll('input[name="roles[]"]');
        boxes.forEach((box) => box.setCustomValidity(''));
        if (roles.length === 0 && boxes[0]) boxes[0].setCustomValidity('Pilih minimal satu penilai.');
        const due = form.elements.due_at;
        const opens = value('opens_at');
        const dueAt = value('due_at');
        due.setCustomValidity((opens === '') !== (dueAt === '') ? 'Isi waktu dibuka dan deadline, atau kosongkan keduanya.'
            : (opens && dueAt <= opens ? 'Deadline penilaian harus setelah waktu dibuka.' : ''));
        if (!form.reportValidity()) return;
        const documentTypes = [...form.querySelectorAll('input[name="document_types[]"]:checked')].map((box) => box.value);
        this.items.push({ label: value('label'), roles, document_types: documentTypes, opens_at: opens, due_at: dueAt });
        this.close();
        this.render();
    },
    // Baris bentuk penilaian hasil salinan: Hapus ⇄ Batalkan hapus (dihapus dari periode baru saat Simpan)
    toggleCopied(event) {
        const button = event.currentTarget;
        const row = button.closest('tr');
        const removed = row.dataset.removed !== 'true';
        row.dataset.removed = removed ? 'true' : 'false';
        row.classList.toggle('opacity-60', removed);
        row.querySelector('[data-copied-label]')?.classList.toggle('line-through', removed);
        row.querySelectorAll('input').forEach((input) => {
            input.disabled = input.hasAttribute('data-removed-flag') ? !removed : removed;
        });
        button.classList.toggle('text-bad-ink', !removed);
        button.querySelector('[data-copied-action]').textContent = removed ? 'Batalkan hapus' : 'Hapus';
    },
    listClick(event) {
        const button = event.target.closest('[data-action=remove]');
        if (!button) return;
        this.items.splice(Number(button.dataset.index), 1);
        this.render();
    },
    render() {
        this.$root.querySelector('input[name=draft_components]').value = JSON.stringify(this.items);
        const body = this.$root.querySelector('[data-draft-components]');
        const roleLabels = JSON.parse(this.$root.dataset.roles || '{}');
        const docLabels = JSON.parse(this.$root.dataset.documents || '{}');
        const when = (value) => (value ? DRAFT_DATE.format(new Date(value)) : 'Belum diatur');
        body.innerHTML = this.items.map((item, index) => `<tr>
            <td class="font-medium">${draftEscape(item.label)} <span class="ml-1 rounded-md border border-rule bg-sunken px-1.5 py-0.5 text-caption font-medium text-muted">Baru</span></td>
            <td class="text-muted">${draftEscape(item.roles.map((r) => roleLabels[r] ?? r).join(' & '))}</td>
            <td class="text-muted">${draftEscape((item.document_types ?? []).map((t) => docLabels[t] ?? t).join(', ') || '—')}</td>
            <td class="tabular ${item.opens_at ? 'text-ink' : 'text-muted'}">${draftEscape(when(item.opens_at))}</td>
            <td class="tabular ${item.due_at ? 'text-ink' : 'text-muted'}">${draftEscape(when(item.due_at))}</td>
            <td><div class="flex justify-end"><button type="button" class="btn btn-ghost btn-sm text-bad-ink" data-action="remove" data-index="${index}">Hapus</button></div></td>
        </tr>`).join('');
    },
}));
