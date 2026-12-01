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

    // Inisialisasi banner sukses toast (auto-dismiss 4 detik & tombol tutup manual)
    document.querySelectorAll('.alert-toast').forEach(function (toastEl) {
        initToastBanner(toastEl);
    });
});

function dismissToastBanner(toastEl) {
    if (!toastEl || toastEl.dataset.dismissed === '1') return;
    toastEl.dataset.dismissed = '1';
    if (toastEl._autoTimer) {
        clearTimeout(toastEl._autoTimer);
    }
    toastEl.classList.add('toast-hiding');
    setTimeout(function () {
        if (toastEl.parentNode) {
            toastEl.parentNode.removeChild(toastEl);
        }
    }, 360);
}

function initToastBanner(toastEl) {
    if (!toastEl) return;
    const duration = parseInt(toastEl.getAttribute('data-auto-dismiss') || '4000', 10);
    const closeBtn = toastEl.querySelector('.alert-toast-close');

    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            dismissToastBanner(toastEl);
        });
    }

    if (duration > 0) {
        toastEl._autoTimer = setTimeout(function () {
            dismissToastBanner(toastEl);
        }, duration);
    }
}

window.showSuccessToast = function (message, durationMs) {
    const existing = document.querySelectorAll('.alert-toast[data-dynamic-toast="1"]');
    existing.forEach(function (el) {
        if (el.parentNode) el.parentNode.removeChild(el);
    });

    const toast = document.createElement('div');
    toast.className = 'alert alert-success alert-toast';
    toast.setAttribute('role', 'status');
    toast.setAttribute('aria-live', 'polite');
    toast.setAttribute('data-auto-dismiss', String(durationMs || 4000));
    toast.setAttribute('data-dynamic-toast', '1');

    const iconSpan = document.createElement('span');
    iconSpan.className = 'alert-toast-icon';
    iconSpan.innerHTML = '<svg class="app-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>';

    const textDiv = document.createElement('div');
    textDiv.className = 'alert-toast-text';
    textDiv.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'alert-toast-close';
    closeBtn.setAttribute('aria-label', 'Tutup notifikasi');
    closeBtn.title = 'Tutup';
    closeBtn.innerHTML = '<svg class="app-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';

    toast.appendChild(iconSpan);
    toast.appendChild(textDiv);
    toast.appendChild(closeBtn);
    document.body.appendChild(toast);

    initToastBanner(toast);
    return toast;
};
