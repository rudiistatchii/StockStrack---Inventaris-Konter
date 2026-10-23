<?php
/**
 * Test Otomatis: Verifikasi Logika Autentikasi & CSRF (Tahap 3)
 * StokTrack
 */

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
echo "  PENGUJIAN FITUR AUTENTIKASI & CSRF (TAHAP 3)\n";
echo "========================================================\n\n";

// 1. Pengujian CSRF Token
echo "1. Pengujian Keamanan CSRF:\n";
initSession();
$token = getCsrfToken();
assertTest("Token CSRF terbuat dengan panjang 64 karakter hex (32 bytes acak)", strlen($token) === 64 && ctype_xdigit($token));
assertTest("verifyCsrfToken valid dengan token yang sama", verifyCsrfToken($token) === true);
assertTest("verifyCsrfToken menolak token palsu (timing-safe)", verifyCsrfToken('token_palsu_1234567890abcdef1234567890abcdef') === false);
assertTest("verifyCsrfToken menolak token null atau string kosong", verifyCsrfToken(null) === false && verifyCsrfToken('') === false);

$field = csrfField();
assertTest("csrfField() menghasilkan elemen input hidden dengan token yang tepat", str_contains($field, 'type="hidden"') && str_contains($field, $token));

// 2. Pengujian Session Auth Helper
echo "\n2. Pengujian Helper Session & State Pengguna:\n";
assertTest("Pengguna anonim terdeteksi belum login (isLoggedIn() === false)", isLoggedIn() === false);

$dummyUser = [
    'id_pengguna'  => 999,
    'username'     => 'testuser',
    'nama_lengkap' => 'Test Pengguna'
];
setAuthUser($dummyUser);
assertTest("Setelah setAuthUser(), isLoggedIn() mengembalikan true", isLoggedIn() === true);

$current = getCurrentUser();
assertTest("getCurrentUser() mengembalikan data username dan nama_lengkap yang sesuai", 
    $current !== null && $current['username'] === 'testuser' && $current['nama_lengkap'] === 'Test Pengguna'
);

clearAuthUser();
initSession();
assertTest("Setelah clearAuthUser(), sesi bersih dan isLoggedIn() kembali false", isLoggedIn() === false);

// 3. Pengujian Verifikasi Password (BCRYPT)
echo "\n3. Pengujian Hashing & Verifikasi Password:\n";
$plainTestPass = 'KatasandiRahasia#2026';
$hashedPass = password_hash($plainTestPass, PASSWORD_BCRYPT, ['cost' => 10]);

assertTest("password_hash menghasilkan BCRYPT hash valid", str_starts_with($hashedPass, '$2y$10$'));
assertTest("password_verify berhasil memvalidasi password yang benar", password_verify($plainTestPass, $hashedPass) === true);
assertTest("password_verify menolak password yang salah", password_verify('KatasandiSalah', $hashedPass) === false);

// 4. Pengujian Database: Memastikan Akun firman Tidak Duplikat & Tidak Tertimpa Sembarangan
echo "\n4. Pengujian Kondisi Akun firman di Database:\n";
$pdo = getDbConnection();
$stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM pengguna WHERE username = 'firman'");
$stmt->execute();
$count = (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];

assertTest("Akun 'firman' ada tepat 1 di database (tidak duplikat)", $count === 1);

// Cek apakah akun firman masih memiliki struktur tabel yang benar
$stmt = $pdo->prepare("SELECT id_pengguna, username, nama_lengkap, password_hash FROM pengguna WHERE username = 'firman'");
$stmt->execute();
$firman = $stmt->fetch(PDO::FETCH_ASSOC);

assertTest("Atribut akun firman lengkap (id_pengguna, username, nama_lengkap, password_hash)", 
    isset($firman['id_pengguna'], $firman['username'], $firman['nama_lengkap'], $firman['password_hash'])
);

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passedTests === $totalTests) {
    exit(0);
} else {
    exit(1);
}
