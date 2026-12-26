/** Animasi loading antar halaman. */

/*
 * Loading antar halaman (<x-page-loader />): tampil saat tautan internal diklik atau form dikirim,
 * setelah jeda singkat agar halaman yang cepat tidak berkedip. Dikecualikan: tautan unduhan (download),
 * tab baru, tautan #anchor, klik dengan tombol pengubah, dan elemen ber-data-no-loader.
 * Handler submit ini didaftarkan setelah handler konfirmasi, jadi form yang ditahan dialog tidak memicunya.
 */
const pageLoader = document.getElementById('page-loader');

const pageLoaderText = pageLoader?.querySelector('[data-page-loader-text]');

let pageLoaderTimer;

// Form yang sebenarnya hanya berpindah halaman (masuk / keluar akun, ganti / buka / keluar dashboard periode): animasi saja, tanpa teks.
const NAVIGATION_FORM = /\/(login|logout|periode-saya\/\d+|periode\/\d+\/masuk|periode-keluar)$/;

/** Teks di bawah animasi loading menurut jenis form yang dikirim; '' = pindah halaman biasa (tanpa teks). */
function loaderTextFor(form) {
    if (form.dataset.loaderText) {
        return form.dataset.loaderText;
    }
    const method = (form.querySelector('input[name="_method"]')?.value || form.getAttribute('method') || 'GET').toUpperCase();
    const path = new URL(form.action || window.location.href, window.location.href).pathname;
    if (method === 'GET' || NAVIGATION_FORM.test(path)) {
        return '';
    }
    if (method === 'DELETE') {
        return 'Sedang menghapus…';
    }
    if (/\/impor\//.test(path)) {
        return 'Sedang mengimpor…';
    }
    return 'Sedang menyimpan…';
}

function showPageLoader(text = '') {
    if (!pageLoader) {
        return;
    }
    if (pageLoaderText) {
        pageLoaderText.textContent = text;
        pageLoaderText.hidden = !text;
    }
    clearTimeout(pageLoaderTimer);
    pageLoaderTimer = setTimeout(() => {
        pageLoader.classList.add('is-active');
        pageLoader.setAttribute('aria-hidden', 'false');
    }, 250);
}

function hidePageLoader() {
    if (!pageLoader) {
        return;
    }
    clearTimeout(pageLoaderTimer);
    pageLoader.classList.remove('is-active');
    pageLoader.setAttribute('aria-hidden', 'true');
}

document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    const link = event.target.closest('a[href]');
    if (!link || link.hasAttribute('download') || 'noLoader' in link.dataset || (link.target && link.target !== '_self')) {
        return;
    }
    if (link.getAttribute('href').startsWith('#')) {
        return;
    }
    const url = new URL(link.href, window.location.href);
    if (url.origin !== window.location.origin) {
        return;
    }
    // Hanya pindah anchor di halaman yang sama
    if (url.pathname === window.location.pathname && url.search === window.location.search && url.hash) {
        return;
    }
    showPageLoader();
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (event.defaultPrevented || 'noLoader' in form.dataset || (form.target && form.target !== '_self')) {
        return;
    }
    showPageLoader(loaderTextFor(form));
});

// Kembali lewat tombol Back (bfcache): halaman dipulihkan apa adanya, jadi loader harus disembunyikan.
window.addEventListener('pageshow', hidePageLoader);
