<?php
/**
 * Konfigurasi Koneksi Database StokTrack menggunakan PDO
 * 
 * Standar Keamanan:
 * 1. File ini berada di luar folder publik (/public).
 * 2. Mengaktifkan PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION untuk deteksi error transaksi.
 * 3. Menonaktifkan emulated prepared statements (PDO::ATTR_EMULATE_PREPARES => false)
 *    agar sanitasi SQL diproses langsung di engine database (mencegah SQL Injection).
 * 4. Kredensial tidak pernah ditampilkan ke layar jika koneksi gagal.
 */

defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(__DIR__));

// Parameter Konfigurasi Database (Default Laragon)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'stoktrack_db');
define('DB_USER', 'root');
define('DB_PASS', ''); // Default Laragon: password kosong
define('DB_CHARSET', 'utf8mb4');

/**
 * Mendapatkan instance koneksi PDO (Pola Singleton / Reusable Connection)
 *
 * @return PDO
 * @throws RuntimeException Jika koneksi gagal, dengan pesan bersih tanpa kredensial
 */
function getDBConnection(): PDO
{
    static $pdoInstance = null;

    if ($pdoInstance !== null) {
        return $pdoInstance;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        // Mode exception untuk memudahkan transaksi ACID (try-catch-rollback)
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        // Default hasil query sebagai array asosiatif
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // Prepared statements murni dari MySQL (anti SQL Injection)
        PDO::ATTR_EMULATE_PREPARES   => false,
        // Timeout koneksi (detik)
        PDO::ATTR_TIMEOUT            => 5,
    ];

    try {
        $pdoInstance = new PDO($dsn, DB_USER, DB_PASS, $options);
        return $pdoInstance;
    } catch (PDOException $e) {
        // Catat pesan error asli ke error log server (termasuk kode error teknis)
        error_log(sprintf(
            "[%s] Gagal terhubung ke database '%s': %s",
            date('Y-m-d H:i:s'),
            DB_NAME,
            $e->getMessage()
        ));

        // Lempar RuntimeException dengan pesan yang bersih TANPA membocorkan password atau kredensial
        throw new RuntimeException("Koneksi ke database gagal. Pastikan layanan MySQL/MariaDB di Laragon sudah aktif.");
    }
}
