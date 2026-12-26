/** Kerangka halaman: sidebar (buka / tutup) dan posisi gulirnya. */
import Alpine from '../support/alpine';

// Sidebar navigasi: laci di layar sempit, bisa disembunyikan/ditampilkan di desktop
const desktopQuery = window.matchMedia('(min-width: 768px)');

// Sidebar: "open" / "collapsed" pilihan pengguna berlaku di semua ukuran layar (disimpan di cookie); "auto" = belum
// pernah memilih (tampil di layar >= 768px, tersembunyi di layar sempit). Sidebar yang tampil mendorong konten (app.css).
Alpine.data('shell', () => ({
    state: 'auto',
    desktop: true,
    init() {
        this.state = this.$el.dataset.sidebar || 'auto';
        this.desktop = desktopQuery.matches;
        desktopQuery.addEventListener('change', (event) => {
            this.desktop = event.matches;
        });
    },
    get visible() {
        return this.state === 'open' || (this.state === 'auto' && this.desktop);
    },
    setState(state) {
        this.state = state;
        // Cookie dibaca layout Blade agar halaman berikutnya langsung dirender dengan status yang sama.
        document.cookie = `sidebar=${state}; path=/; max-age=31536000; SameSite=Lax`;
    },
    toggleSidebar() {
        this.setState(this.visible ? 'collapsed' : 'open');
    },
    get sidebarState() {
        return this.state;
    },
    get sidebarExpanded() {
        return String(this.visible);
    },
    get sidebarLabel() {
        return this.visible ? 'Sembunyikan menu' : 'Tampilkan menu';
    },
    // Topbar di atas foto banner dashboard: transparan di puncak halaman, berlatar setelah digulir.
    scrolled: false,
    trackScroll() {
        this.scrolled = window.scrollY > 8;
    },
    get topbarClass() {
        return this.scrolled ? 'is-scrolled' : '';
    },
}));

// Posisi gulir menu sidebar dipertahankan antarhalaman: disimpan di sini saat menggulir / meninggalkan halaman, dipulihkan
// oleh skrip kecil tepat setelah <nav> di layout (sebelum halaman tampil, tanpa lompatan).
const sidebarScroll = document.querySelector('[data-sidebar-scroll]');

if (sidebarScroll) {
    const remember = () => {
        try {
            sessionStorage.setItem('sidebar-scroll', String(sidebarScroll.scrollTop));
        } catch {
            // penyimpanan diblokir browser: abaikan
        }
    };
    sidebarScroll.addEventListener('scroll', remember, { passive: true });
    window.addEventListener('pagehide', remember);
}
