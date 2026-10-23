<?php
/**
 * Halaman Logout Pengguna
 * Menghancurkan session aktif dan menghapus cookie otentikasi
 * StokTrack - Sistem Manajemen Inventaris
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';

initSession();

// Jika diakses melalui POST, verifikasi token CSRF bila tersedia
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    if ($csrfToken !== null && !verifyCsrfToken($csrfToken)) {
        // Jika token CSRF ada tapi tidak cocok
        setFlash('error', 'Permintaan logout tidak sah.');
        redirect('index.php');
    }
}

// Hapus data pengguna dari session dan kadaluwarsakan cookie
clearAuthUser();

// Mulai sesi baru yang bersih untuk menyimpan flash info logout
initSession();
setFlash('info', 'Anda telah berhasil keluar dari sistem.');
redirect('login.php');
