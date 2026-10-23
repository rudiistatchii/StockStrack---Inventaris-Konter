<?php
define('STOKTRACK_ROOT', dirname(__DIR__));
require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';

$pdo = getDbConnection();

echo "1. Mengubah ENUM kolom 'role' pada tabel pengguna untuk mendukung 'superadmin'...\n";
$pdo->exec("
    ALTER TABLE pengguna 
    MODIFY COLUMN role ENUM('superadmin', 'admin', 'kasir') NOT NULL DEFAULT 'kasir'
");
echo "  -> ENUM kolom role berhasil diperbarui (superadmin, admin, kasir).\n";

echo "2. Menetapkan akun 'firman' sebagai 'superadmin' (Pemilik Toko)...\n";
$stmt = $pdo->prepare("UPDATE pengguna SET role = 'superadmin' WHERE username = 'firman'");
$stmt->execute();
echo "  -> Akun 'firman' resmi menjadi superadmin.\n";

echo "3. Memastikan akun 'admin' memiliki role 'admin' (Administrator Toko)...\n";
$stmt = $pdo->prepare("UPDATE pengguna SET role = 'admin' WHERE username = 'admin'");
$stmt->execute();
echo "  -> Akun 'admin' memiliki role admin.\n";

echo "\nSelesai!\n";
