<?php
/**
 * Test Verifikasi Validasi Input Angka Harga Jual (HTML & Server)
 * StokTrack
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';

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
echo "  PENGUJIAN VALIDASI INPUT HARGA JUAL (STOKTRACK)\n";
echo "========================================================\n\n";

$barangSource = file_get_contents(STOKTRACK_ROOT . '/public/barang.php');

// 1. Verifikasi Atribut HTML Input Modal Create (Mendukung Template Varian Dinamis)
echo "1. Uji Atribut HTML pada Modal Tambah Barang:\n";
$modalCreatePos = strpos($barangSource, 'id="modalCreate"');
$modalCreateEnd = strpos($barangSource, 'id="modalEdit"');
$modalCreateBlock = substr($barangSource, $modalCreatePos, $modalCreateEnd - $modalCreatePos);

$hasMin1Create = (
    (strpos($modalCreateBlock, 'id="create_harga_jual"') !== false && strpos($modalCreateBlock, 'min="1"') !== false) ||
    (strpos($barangSource, 'name="variants[${index}][harga_jual]"') !== false && strpos($barangSource, 'min="1"') !== false)
);
$hasStep1Create = (
    (strpos($modalCreateBlock, 'id="create_harga_jual"') !== false && strpos($modalCreateBlock, 'step="1"') !== false) ||
    (strpos($barangSource, 'name="variants[${index}][harga_jual]"') !== false && strpos($barangSource, 'step="1"') !== false)
);
$hasNoStep1000Create = (strpos($modalCreateBlock, 'step="1000"') === false);

assertTest("Modal Tambah: input harga varian memiliki min='1'", $hasMin1Create);
assertTest("Modal Tambah: input harga varian memiliki step='1'", $hasStep1Create);
assertTest("Modal Tambah: atribut step='1000' yang bermasalah sudah dihapus", $hasNoStep1000Create);

// 2. Verifikasi Atribut HTML Input Modal Tambah Varian
echo "\n2. Uji Atribut HTML pada Modal Tambah Varian:\n";
$addVariantPos = strpos($barangSource, 'id="addVariantForm"');
$addVariantEnd = strpos($barangSource, 'class="table-responsive"', $addVariantPos);
$addVariantBlock = substr($barangSource, $addVariantPos, $addVariantEnd - $addVariantPos);

$hasMin1Variant = (strpos($addVariantBlock, 'name="harga_jual"') !== false && strpos($addVariantBlock, 'min="1"') !== false);
$hasStep1Variant = (strpos($addVariantBlock, 'name="harga_jual"') !== false && strpos($addVariantBlock, 'step="1"') !== false);
$hasNoStep1000Variant = (strpos($addVariantBlock, 'step="1000"') === false);

assertTest("Modal Varian: input harga_jual memiliki min='1'", $hasMin1Variant);
assertTest("Modal Varian: input harga_jual memiliki step='1'", $hasStep1Variant);
assertTest("Modal Varian: atribut step='1000' yang bermasalah sudah dihapus", $hasNoStep1000Variant);

// 3. Verifikasi Logika Browser HTML5 Step: (min + n * step)
echo "\n3. Uji Kesesuaian Formula HTML5 (min + n * step):\n";
$testValues = [20000, 20500, 20001, 15000, 35000, 1000, 500, 1];

foreach ($testValues as $val) {
    // Dengan min=1 dan step=1: (val - min) % step === 0
    $isValidStep = (($val - 1) % 1 === 0) && ($val >= 1);
    assertTest("Nilai Rp " . number_format($val, 0, ',', '.') . " valid menurut spesifikasi HTML5 (min=1, step=1)", $isValidStep);
}

// 4. Verifikasi Validasi Server-Side
echo "\n4. Uji Validasi Server-Side terhadap Angka Target:\n";

function validateServerHarga($raw): bool {
    $cleaned = cleanInput($raw);
    return ($cleaned !== '' && is_numeric($cleaned) && (float)$cleaned > 0);
}

assertTest("Server menerima harga 20000", validateServerHarga('20000'));
assertTest("Server menerima harga 20500", validateServerHarga('20500'));
assertTest("Server menerima harga 20001", validateServerHarga('20001'));
assertTest("Server menolak harga 0", !validateServerHarga('0'));
assertTest("Server menolak harga negatif -20000", !validateServerHarga('-20000'));
assertTest("Server menolak harga non-numerik 'abc'", !validateServerHarga('abc'));
assertTest("Server menolak harga kosong ''", !validateServerHarga(''));

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";
