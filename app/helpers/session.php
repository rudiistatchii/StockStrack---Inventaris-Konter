<?php
/**
 * Helper Manajemen Session yang Aman
 * 
 * Mencegah session hijacking, session fixation, dan serangan XSS/CSRF
 * dengan konfigurasi cookie session yang ketat.
 */

defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(dirname(__DIR__)));

/**
 * Inisialisasi Session dengan Parameter Cookie Aman
 */
function initSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // Konfigurasi parameter cookie sebelum session_start
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
               || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);

    session_set_cookie_params([
        'lifetime' => 0,              // Berakhir saat browser ditutup
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,        // True jika menggunakan protokol HTTPS
        'httponly' => true,            // Mencegah JavaScript mengakses cookie session (Anti-XSS)
        'samesite' => 'Lax'            // Proteksi CSRF dari pengalihan pihak ketiga
    ]);

    // Gunakan strict mode untuk mencegah session fixation
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_start();
}

/**
 * Simpan pesan flash (pesan sementara yang muncul satu kali)
 *
 * @param string $type success | error | warning | info
 * @param string $message
 */
function setFlash(string $type, string $message): void
{
    initSession();
    $_SESSION['flash'][$type] = $message;
}

/**
 * Ambil dan hapus pesan flash
 *
 * @param string $type
 * @return string|null
 */
function getFlash(string $type): ?string
{
    initSession();
    if (isset($_SESSION['flash'][$type])) {
        $message = $_SESSION['flash'][$type];
        unset($_SESSION['flash'][$type]);
        return $message;
    }
    return null;
}

/**
 * Cek apakah ada pesan flash tertentu
 *
 * @param string $type
 * @return bool
 */
function hasFlash(string $type): bool
{
    initSession();
    return isset($_SESSION['flash'][$type]);
}

/**
 * Cek apakah user sedang login
 *
 * @return bool
 */
function isLoggedIn(): bool
{
    initSession();
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

/**
 * Cek apakah user yang sedang login adalah Super Admin (Pemilik Toko)
 *
 * @return bool
 */
function isSuperAdmin(): bool
{
    initSession();
    return isLoggedIn() && (($_SESSION['role'] ?? '') === 'superadmin');
}

/**
 * Cek apakah user yang sedang login memiliki hak akses manajerial (Super Admin atau Admin)
 *
 * @return bool
 */
function isAdmin(): bool
{
    initSession();
    return isLoggedIn() && in_array($_SESSION['role'] ?? '', ['superadmin', 'admin'], true);
}

/**
 * Dapatkan data user yang sedang login
 *
 * @return array|null
 */
function getCurrentUser(): ?array
{
    initSession();
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id_pengguna'  => $_SESSION['user_id'],
        'username'     => $_SESSION['username'] ?? '',
        'nama_lengkap' => $_SESSION['nama_lengkap'] ?? '',
        'role'         => $_SESSION['role'] ?? 'admin'
    ];
}

/**
 * Set user login ke dalam session
 *
 * @param array $user Data baris dari tabel pengguna
 */
function setAuthUser(array $user): void
{
    initSession();
    // Regenerasi session ID untuk mencegah session fixation setelah login sukses
    session_regenerate_id(true);
    $_SESSION['user_id']      = $user['id_pengguna'];
    $_SESSION['username']     = $user['username'];
    $_SESSION['nama_lengkap'] = $user['nama_lengkap'];
    $_SESSION['role']         = $user['role'] ?? 'admin';
}

/**
 * Logout dan hancurkan session
 */
function clearAuthUser(): void
{
    initSession();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
}

/**
 * Dapatkan atau buat token CSRF acak yang disimpan dalam session
 *
 * @return string
 */
function getCsrfToken(): string
{
    initSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validasi token CSRF menggunakan hash_equals() untuk mencegah timing attack
 *
 * @param string|null $token Token yang dikirim dari form / request
 * @return bool
 */
function verifyCsrfToken(?string $token): bool
{
    initSession();
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], (string) $token);
}

/**
 * Helper menghasilkan input hidden CSRF token untuk form HTML
 *
 * @return string Tag input HTML
 */
function csrfField(): string
{
    $token = htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * Regenerasi token CSRF setelah aksi sensitif
 *
 * @return string Token CSRF baru
 */
function regenerateCsrfToken(): string
{
    initSession();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
