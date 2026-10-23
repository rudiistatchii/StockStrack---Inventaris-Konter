<?php
define('STOKTRACK_ROOT', dirname(__DIR__));
require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';

$pdo = getDbConnection();

echo "1. Memeriksa kolom 'terakhir_login' pada tabel pengguna...\n";
$stmt = $pdo->query("SHOW COLUMNS FROM pengguna LIKE 'terakhir_login'");
$col = $stmt->fetch();

if (!$col) {
    $pdo->exec("ALTER TABLE pengguna ADD COLUMN terakhir_login DATETIME NULL DEFAULT NULL AFTER created_at");
    echo "  -> Kolom 'terakhir_login' berhasil ditambahkan ke tabel pengguna.\n";
} else {
    echo "  -> Kolom 'terakhir_login' sudah ada di tabel pengguna.\n";
}

// Inisialisasi terakhir_login untuk firman saat ini
$stmt = $pdo->prepare("UPDATE pengguna SET terakhir_login = NOW() WHERE username = 'firman'");
$stmt->execute();
echo "2. Timestamp terakhir_login akun firman berhasil diinisialisasi.\n";

echo "\nSelesai!\n";
