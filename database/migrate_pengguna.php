<?php
define('STOKTRACK_ROOT', dirname(__DIR__));
require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';

$pdo = getDbConnection();

echo "1. Memeriksa kolom 'role' pada tabel pengguna...\n";
$stmt = $pdo->query("SHOW COLUMNS FROM pengguna LIKE 'role'");
$hasRole = $stmt->fetch();

if (!$hasRole) {
    $pdo->exec("ALTER TABLE pengguna ADD COLUMN role ENUM('admin', 'kasir') NOT NULL DEFAULT 'admin' AFTER nama_lengkap");
    echo "  -> Kolom 'role' berhasil ditambahkan ke tabel pengguna.\n";
} else {
    echo "  -> Kolom 'role' sudah ada.\n";
}

echo "\n2. Mengatur kata sandi akun 'firman' menjadi 'admin123'...\n";
$newHash = password_hash('admin123', PASSWORD_BCRYPT, ['cost' => 10]);
$stmt = $pdo->prepare("UPDATE pengguna SET password_hash = ?, role = 'admin' WHERE username = 'firman'");
$stmt->execute([$newHash]);
echo "  -> Kata sandi akun 'firman' berhasil diatur ke 'admin123'.\n";

echo "\n3. Memeriksa keberadaan akun default 'admin'...\n";
$stmt = $pdo->prepare("SELECT id_pengguna FROM pengguna WHERE username = 'admin'");
$stmt->execute();
$adminUser = $stmt->fetch();

if (!$adminUser) {
    $stmtInsert = $pdo->prepare("INSERT INTO pengguna (username, password_hash, nama_lengkap, role) VALUES ('admin', ?, 'Administrator', 'admin')");
    $stmtInsert->execute([$newHash]);
    echo "  -> Akun default 'admin' (password: admin123) berhasil dibuat.\n";
} else {
    // Pastikan password admin juga admin123
    $stmtUpd = $pdo->prepare("UPDATE pengguna SET password_hash = ?, role = 'admin' WHERE username = 'admin'");
    $stmtUpd->execute([$newHash]);
    echo "  -> Akun default 'admin' sudah ada dan kata sandi disinkronkan ke 'admin123'.\n";
}

echo "\nSelesai!\n";
