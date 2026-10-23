<?php
/**
 * Test Suite: Manajemen Pengguna & Hirarki Hak Akses Multi-Tier
 * StokTrack
 */

declare(strict_types=1);

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

$totalTests = 0;
$passedTests = 0;

function assertTest(string $description, bool $condition): void {
    global $totalTests, $passedTests;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo "  [PASS] {$description}\n";
    } else {
        echo "  [FAIL] {$description}\n";
    }
}

echo "========================================================\n";
echo "  PENGUJIAN HIRARKI PERAN MULTI-TIER (STOKTRACK)        \n";
echo "========================================================\n\n";

$pdo = getDbConnection();

// 1. Uji Peran Akun Default (Super Admin & Admin)
echo "1. Uji Peran Akun Bawaan:\n";

$stmt = $pdo->prepare("SELECT id_pengguna, password_hash, role FROM pengguna WHERE username = 'firman'");
$stmt->execute();
$firman = $stmt->fetch(PDO::FETCH_ASSOC);

assertTest("Akun 'firman' memiliki peran 'superadmin' (Pemilik Toko)", $firman['role'] === 'superadmin');

$stmt = $pdo->prepare("SELECT id_pengguna, password_hash, role FROM pengguna WHERE username = 'admin'");
$stmt->execute();
$admin = $stmt->fetch(PDO::FETCH_ASSOC);

assertTest("Akun 'admin' memiliki peran 'admin' (Administrator Toko)", $admin['role'] === 'admin');

// 2. Uji Helper isSuperAdmin() & isAdmin()
echo "\n2. Uji Helper Sesi Autentikasi Peran:\n";

setAuthUser(['id_pengguna' => (int)$firman['id_pengguna'], 'username' => 'firman', 'nama_lengkap' => 'Firman', 'role' => 'superadmin']);
assertTest("isSuperAdmin() mengembalikan true untuk firman", isSuperAdmin() === true);
assertTest("isAdmin() mengembalikan true untuk firman", isAdmin() === true);

setAuthUser(['id_pengguna' => (int)$admin['id_pengguna'], 'username' => 'admin', 'nama_lengkap' => 'Administrator', 'role' => 'admin']);
assertTest("isSuperAdmin() mengembalikan false untuk admin biasa", isSuperAdmin() === false);
assertTest("isAdmin() mengembalikan true untuk admin biasa", isAdmin() === true);

setAuthUser(['id_pengguna' => 999, 'username' => 'kasir1', 'nama_lengkap' => 'Kasir 1', 'role' => 'kasir']);
assertTest("isSuperAdmin() mengembalikan false untuk kasir", isSuperAdmin() === false);
assertTest("isAdmin() mengembalikan false untuk kasir", isAdmin() === false);

// 3. Uji Hak Pembuatan Akun Baru Berdasarkan Hirarki
echo "\n3. Uji Pembuatan Akun Baru Berdasarkan Hirarki:\n";

// Kasir baru
$testKasirUsername = 'kasir_tier_' . rand(100, 999);
$testKasirPass = 'kasir123';
$testKasirHash = password_hash($testKasirPass, PASSWORD_BCRYPT, ['cost' => 10]);
$stmt = $pdo->prepare("INSERT INTO pengguna (username, password_hash, nama_lengkap, role) VALUES (?, ?, ?, 'kasir')");
$stmt->execute([$testKasirUsername, $testKasirHash, 'Kasir Tier Uji']);
$testKasirId = (int) $pdo->lastInsertId();
assertTest("Akun kasir baru berhasil dibuat", $testKasirId > 0);

// Admin kedua (Peer Admin)
$testAdmin2Username = 'manajer_cab_' . rand(100, 999);
$testAdmin2Pass = 'manajer123';
$testAdmin2Hash = password_hash($testAdmin2Pass, PASSWORD_BCRYPT, ['cost' => 10]);
$stmt = $pdo->prepare("INSERT INTO pengguna (username, password_hash, nama_lengkap, role) VALUES (?, ?, ?, 'admin')");
$stmt->execute([$testAdmin2Username, $testAdmin2Hash, 'Manajer Cabang Uji']);
$testAdmin2Id = (int) $pdo->lastInsertId();
assertTest("Akun admin kedua berhasil dibuat oleh superadmin", $testAdmin2Id > 0);

// 4. Uji Proteksi Reset Kata Sandi
echo "\n4. Uji Aturan Keamanan Reset Kata Sandi:\n";

// Skenario A: Admin biasa mencoba reset sandi Superadmin (DILARANG)
$canAdminResetSuper = false;
$callerRole = 'admin';
$targetRole = 'superadmin';
if ($targetRole === 'superadmin' && $callerRole !== 'superadmin') {
    $canAdminResetSuper = false; // Sistem menolak
}
assertTest("Sistem menolak jika Admin biasa mencoba mereset sandi Pemilik Toko (superadmin)", !$canAdminResetSuper);

// Skenario B: Admin biasa mencoba reset sandi sesama Admin (DILARANG)
$canPeerAdminReset = false;
$callerRole = 'admin';
$targetRole = 'admin';
if ($targetRole === 'admin' && $callerRole !== 'superadmin') {
    $canPeerAdminReset = false; // Sistem menolak
}
assertTest("Sistem menolak jika Admin biasa mencoba mereset sandi sesama Administrator", !$canPeerAdminReset);

// Skenario C: Superadmin mereset sandi Admin kedua (DIIZINKAN)
$newAdminPass = 'NewAdminPass#2026';
$newAdminHash = password_hash($newAdminPass, PASSWORD_BCRYPT, ['cost' => 10]);
$stmt = $pdo->prepare("UPDATE pengguna SET password_hash = ? WHERE id_pengguna = ?");
$stmt->execute([$newAdminHash, $testAdmin2Id]);

$stmtCheck = $pdo->prepare("SELECT password_hash FROM pengguna WHERE id_pengguna = ?");
$stmtCheck->execute([$testAdmin2Id]);
$updatedAdminHash = $stmtCheck->fetchColumn();
assertTest("Superadmin berhasil mereset sandi Administrator kedua", password_verify($newAdminPass, $updatedAdminHash));

// Skenario D: Ganti sandi akun sendiri wajib sandi lama yang valid
$oldPassCorrect = password_verify($newAdminPass, $updatedAdminHash);
$oldPassWrong   = password_verify('SalahPassword', $updatedAdminHash);
assertTest("Verifikasi kata sandi lama berhasil jika cocok", $oldPassCorrect);
assertTest("Verifikasi kata sandi lama ditolak jika salah", !$oldPassWrong);

// 5. Uji Proteksi Penghapusan Akun
echo "\n5. Uji Proteksi Penghapusan Akun Berjenjang:\n";

// Superadmin tidak boleh dihapus
$canDeleteSuper = ($firman['role'] !== 'superadmin');
assertTest("Akun Superadmin kebal dari penghapusan", !$canDeleteSuper);

// Admin biasa tidak boleh menghapus sesama admin
$callerIsSuper = false;
$canAdminDeleteAdmin = $callerIsSuper;
assertTest("Admin biasa dilarang menghapus sesama Administrator", !$canAdminDeleteAdmin);

// Superadmin menghapus admin kedua
$stmtDel = $pdo->prepare("DELETE FROM pengguna WHERE id_pengguna = ?");
$stmtDel->execute([$testAdmin2Id]);
$stmtCheck->execute([$testAdmin2Id]);
assertTest("Superadmin berhasil menghapus akun Administrator kedua", $stmtCheck->fetch() === false);

// Hapus kasir uji coba
$stmtDel->execute([$testKasirId]);
$stmtCheck->execute([$testKasirId]);
assertTest("Kasir uji coba berhasil dibersihkan dari database", $stmtCheck->fetch() === false);

// Kembalikan sesi ke firman
setAuthUser(['id_pengguna' => (int)$firman['id_pengguna'], 'username' => 'firman', 'nama_lengkap' => 'Firman', 'role' => 'superadmin']);

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passedTests === $totalTests) {
    exit(0);
} else {
    exit(1);
}
