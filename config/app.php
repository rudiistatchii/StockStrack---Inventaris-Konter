<?php
/**
 * Konfigurasi Utama Aplikasi StokTrack
 * 
 * Mengatur lingkungan (environment), zona waktu, dan penanganan error.
 * File ini berada di luar folder publik demi keamanan.
 */

// Cegah akses langsung jika script diakses tanpa bootstrap yang tepat
defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(__DIR__));

// Lingkungan aplikasi: 'development' atau 'production'
// 'development': error dicatat di log dan pesan ramah ditampilkan saat debug
// 'production' : pengujian/diagnostik dinonaktifkan dan pesan error disamarkan sepenuhnya
define('APP_ENV', 'development');

// Informasi Aplikasi
define('APP_NAME', 'StokTrack');
define('APP_VERSION', '1.0.0');
define('APP_AUTHOR', 'Firman');

// Zona Waktu Default (WIB / Waktu Indonesia Barat)
date_default_timezone_set('Asia/Jakarta');

/**
 * Pengaturan Penanganan Error yang Aman
 * 
 * Jangan menampilkan detail error/stack trace/kredensial ke layar browser pengguna!
 * Semua error dicatat ke error log server.
 */
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Tentukan lokasi file log khusus aplikasi
$logDir = STOKTRACK_ROOT . '/storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
ini_set('error_log', $logDir . '/app_error.log');

/**
 * Custom Error & Exception Handler
 * Mencegah kebocoran path server, query SQL, dan password ke pengguna akhir.
 */
set_exception_handler(function (Throwable $exception) {
    // Catat detail lengkap ke file log server untuk kebutuhan debugging programmer
    error_log(sprintf(
        "[%s] Uncaught Exception: %s in %s:%d\nStack trace:\n%s",
        date('Y-m-d H:i:s'),
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine(),
        $exception->getTraceAsString()
    ));

    // Bersihkan buffer output jika ada konten parsial yang sudah dikirim
    if (ob_get_level() > 0) {
        ob_clean();
    }

    http_response_code(500);

    // Tampilkan pesan yang ramah dan aman kepada pengguna
    $errorFile = STOKTRACK_ROOT . '/views/errors/500.php';
    if (file_exists($errorFile)) {
        require $errorFile;
    } else {
        echo "<!DOCTYPE html><html><head><meta charset='utf-8'><title>500 - Kesalahan Sistem</title></head>";
        echo "<body style='font-family:sans-serif;text-align:center;padding:50px;'>";
        echo "<h2>Terjadi Kesalahan pada Sistem</h2>";
        echo "<p>Maaf, permintaan Anda tidak dapat diproses saat ini. Silakan coba beberapa saat lagi.</p>";
        echo "</body></html>";
    }
    exit;
});

// Muat Helper Ikon Vektor Monokrom
require_once STOKTRACK_ROOT . '/app/helpers/icon.php';

