// Filter dropdown langsung di browser (tanpa memuat ulang): <select data-filter="peran" name="peran" @change="filter">
// menyaring baris yang ber-data-filter-peran (nilai dipisah "|"); pilihan kosong = semua. Pilihan ikut ditulis ke URL
// (history.replaceState) agar tetap terpakai saat halaman dimuat ulang atau dibagikan.
export function filterChecks(root) {
    // Dropdown di dalam komponen filter bersarang ([data-filter-own], mis. modal Detail) hanya milik komponen itu
    return [...root.querySelectorAll('[data-filter]')]
        .filter((el) => { const own = el.closest('[data-filter-own]'); return !own || own === root; })
        .filter((el) => el.value !== '')
        .map((el) => [`filter${el.dataset.filter.charAt(0).toUpperCase()}${el.dataset.filter.slice(1)}`, el.value]);
}

export function passesFilters(row, checks) {
    return checks.every(([key, value]) => (row.dataset[key] ?? '').split('|').includes(value));
}

export function rememberFilter(el) {
    if (!el.name) return;
    const url = new URL(window.location.href);
    if (el.value !== '') url.searchParams.set(el.name, el.value);
    else url.searchParams.delete(el.name);
    window.history.replaceState(window.history.state, '', url);
}
