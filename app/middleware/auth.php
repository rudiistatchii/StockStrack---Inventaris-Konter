<?php
/**
 * Middleware Autentikasi Pengguna
 * 
 * Memastikan proteksi rute halaman sebelum pengguna mengakses fitur privat.
 */

defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(dirname(__DIR__)));

require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';

/**
 * Wajibkan Pengguna Sudah Login
 * Jika belum login, simpan flash message dan alihkan ke halaman login.
 *
 * @param string $loginUrl URL halaman login
 */
function requireAuth(string $loginUrl = 'login.php'): void
{
    initSession();
    if (!isLoggedIn()) {
        setFlash('warning', 'Sesi Anda belum aktif. Silakan login terlebih dahulu.');
        redirect($loginUrl);
    }
}

/**
 * Wajibkan Pengguna Belum Login (Guest Only)
 * Digunakan untuk halaman login agar user yang sudah login langsung dialihkan ke dashboard.
 *
 * @param string $dashboardUrl URL halaman setelah login
 */
function requireGuest(string $dashboardUrl = 'index.php'): void
{
    initSession();
    if (isLoggedIn()) {
        redirect($dashboardUrl);
    }
}
