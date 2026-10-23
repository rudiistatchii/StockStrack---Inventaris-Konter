/**
 * StokTrack Base JavaScript
 * Sidebar Toggle, State Persistence & Responsive Backdrop
 */
document.addEventListener('DOMContentLoaded', function () {
    const layout = document.querySelector('.app-layout');
    const toggleBtn = document.getElementById('sidebarToggle');
    const closeBtn = document.getElementById('sidebarCloseBtn');
    const backdrop = document.getElementById('sidebarBackdrop');

    if (!layout || !toggleBtn) return;

    const STORAGE_KEY = 'stoktrack_sidebar_collapsed';

    // Pulihkan status collapsed pada desktop jika sebelumnya ditutup oleh user
    if (window.innerWidth >= 992) {
        try {
            const isCollapsed = localStorage.getItem(STORAGE_KEY) === 'true';
            if (isCollapsed) {
                layout.classList.add('sidebar-collapsed');
            }
        } catch (e) {
            // Abaikan jika localStorage tidak diizinkan di browser
        }
    }

    function toggleSidebar() {
        if (window.innerWidth < 992) {
            // Mode Mobile / Tablet (< 992px): Buka/Tutup drawer dengan backdrop
            layout.classList.toggle('sidebar-mobile-open');
        } else {
            // Mode Desktop: Tutup/Buka sidebar samping
            layout.classList.toggle('sidebar-collapsed');
            const isCollapsed = layout.classList.contains('sidebar-collapsed');
            try {
                localStorage.setItem(STORAGE_KEY, isCollapsed ? 'true' : 'false');
            } catch (e) {}
        }
    }

    function closeSidebarMobile() {
        layout.classList.remove('sidebar-mobile-open');
    }

    // Event listener tombol toggle di topbar
    toggleBtn.addEventListener('click', function (e) {
        e.preventDefault();
        toggleSidebar();
    });

    // Event listener tombol silang di header sidebar
    if (closeBtn) {
        closeBtn.addEventListener('click', function (e) {
            e.preventDefault();
            if (window.innerWidth < 992) {
                closeSidebarMobile();
            } else {
                layout.classList.add('sidebar-collapsed');
                try {
                    localStorage.setItem(STORAGE_KEY, 'true');
                } catch (e) {}
            }
        });
    }

    // Klik backdrop gelap pada mobile untuk menutup sidebar
    if (backdrop) {
        backdrop.addEventListener('click', closeSidebarMobile);
    }

    // Tutup drawer mobile saat menekan tombol Escape
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && layout.classList.contains('sidebar-mobile-open')) {
            closeSidebarMobile();
        }
    });

    // Otomatis tutup drawer mobile saat link navigasi diklik
    const navLinks = document.querySelectorAll('.sidebar-nav a.nav-item');
    navLinks.forEach(function (link) {
        link.addEventListener('click', function () {
            if (window.innerWidth < 992) {
                closeSidebarMobile();
            }
        });
    });

    // Tangani perubahan ukuran jendela (resize)
    window.addEventListener('resize', function () {
        if (window.innerWidth >= 992) {
            layout.classList.remove('sidebar-mobile-open');
        }
    });
});
