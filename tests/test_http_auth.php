<?php
/**
 * Test Integrasi HTTP: Menguji Alur Login, Proteksi Halaman, dan Logout
 */

$jar = sys_get_temp_dir() . '/stocktrack_test_cookie.txt';
if (file_exists($jar)) {
    unlink($jar);
}

function curlReq(string $url, array $options = []): array {
    global $jar;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
    curl_setopt($ch, CURLOPT_HEADER, true);
    foreach ($options as $k => $v) {
        curl_setopt($ch, $k, $v);
    }
    $raw = curl_exec($ch);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    curl_close($ch);
    return ['code' => $httpCode, 'headers' => $headers, 'body' => $body];
}

echo "========================================================\n";
echo "  PENGUJIAN INTEGRASI HTTP STOKTRACK (TAHAP 3)\n";
echo "========================================================\n\n";

// 1. Cek proteksi halaman index.php (harus redirect 302 ke login.php)
$resIndex = curlReq('http://localhost/stocktrack/public/index.php');
if ($resIndex['code'] === 302 && str_contains($resIndex['headers'], 'Location: login.php')) {
    echo "  [PASS] 1. Akses halaman index.php tanpa login dialihkan (302 -> login.php)\n";
} else {
    echo "  [FAIL] 1. Akses halaman index.php tidak dialihkan (Code: {$resIndex['code']})\n";
}

// 2. Ambil form login.php dan token CSRF
$resLogin = curlReq('http://localhost/stocktrack/public/login.php');
preg_match('/name="csrf_token" value="([^"]+)"/', $resLogin['body'], $matches);
$csrfToken = $matches[1] ?? '';

if (!empty($csrfToken) && strlen($csrfToken) === 64) {
    echo "  [PASS] 2. Form login berhasil memuat token CSRF valid\n";
} else {
    echo "  [FAIL] 2. Gagal mendapatkan token CSRF dari form login\n";
}

// 3. Uji kirim login dengan CSRF palsu/rusak
$resBadCsrf = curlReq('http://localhost/stocktrack/public/login.php', [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'csrf_token' => 'token_palsu_123',
        'username' => 'firman',
        'password' => 'apapun'
    ])
]);
if ($resBadCsrf['code'] === 302 && str_contains($resBadCsrf['headers'], 'Location: login.php')) {
    // Ambil halaman login untuk cek pesan flash error
    $follow = curlReq('http://localhost/stocktrack/public/login.php');
    if (str_contains($follow['body'], 'Sesi formulir tidak valid')) {
        echo "  [PASS] 3. Proteksi CSRF berhasil menolak token palsu dengan pesan flash\n";
    } else {
        echo "  [FAIL] 3. Pesan flash penolakan CSRF tidak muncul\n";
    }
} else {
    echo "  [FAIL] 3. Request dengan token CSRF palsu tidak ditolak\n";
}

// 4. Uji kirim login dengan password salah (harus menampilkan pesan generik)
$resWrongPass = curlReq('http://localhost/stocktrack/public/login.php', [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'csrf_token' => $csrfToken,
        'username' => 'firman',
        'password' => 'password_salah_total'
    ])
]);
if ($resWrongPass['code'] === 302) {
    $follow = curlReq('http://localhost/stocktrack/public/login.php');
    if (str_contains($follow['body'], 'Username atau password salah.')) {
        echo "  [PASS] 4. Login gagal menghasilkan pesan error generik yang aman\n";
    } else {
        echo "  [FAIL] 4. Pesan error login salah tidak sesuai\n";
    }
} else {
    echo "  [FAIL] 4. Request login salah tidak dialihkan\n";
}

// 5. Cek cookie flags (HttpOnly dan SameSite=Lax) pada respons pertama
if (str_contains($resIndex['headers'], 'HttpOnly') && str_contains($resIndex['headers'], 'SameSite=Lax')) {
    echo "  [PASS] 5. Cookie session terbukti menyertakan flag HttpOnly dan SameSite=Lax\n";
} else {
    echo "  [FAIL] 5. Flag keamanan cookie session tidak lengkap\n";
}

echo "\n========================================================\n";
echo "Semua pengujian integrasi HTTP selesai dieksekusi.\n";
echo "========================================================\n";
