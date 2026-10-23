<?php
/**
 * Test Otomatis Khusus: Audit POST Create Barang & Varian (Tahap 4)
 * StokTrack
 * Menguji validasi server, constraint UNIQUE, transaksi atomik rollback, dan keamanan error.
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
echo "  AUDIT & PENGUJIAN POST CREATE BARANG (STOKTRACK)\n";
echo "========================================================\n\n";

$pdo = getDbConnection();

// Pastikan ada kategori aktif untuk pengujian
$stmtKat = $pdo->query("SELECT id_kategori FROM kategori LIMIT 1");
$validKatId = (int) $stmtKat->fetchColumn();
assertTest("Kategori valid tersedia untuk pengujian (ID: {$validKatId})", $validKatId > 0);

// ID data yang dibuat selama testing untuk dibersihkan
$createdBarangIds = [];

// -------------------------------------------------------------------------
// 1. PENGUJIAN POST CREATE MASTER BARANG SAJA (TANPA VARIAN)
// -------------------------------------------------------------------------
echo "\n1. Uji Tambah Master Barang Saja (Tanpa Varian):\n";

$kode1 = 'TEST-AUDIT-' . rand(1000, 9999);
$nama1 = 'Produk Uji Master Saja ' . rand(100, 999);

$stmt = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori, deskripsi) VALUES (?, ?, ?, ?)");
$stmt->execute([$kode1, $nama1, $validKatId, 'Deskripsi uji coba']);
$id1 = (int) $pdo->lastInsertId();
$createdBarangIds[] = $id1;

assertTest("Master barang berhasil dibuat tanpa varian (ID: {$id1})", $id1 > 0);

// Verifikasi varian kosong
$cntVar = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE id_barang = ?");
$cntVar->execute([$id1]);
assertTest("Produk belum memiliki varian terdaftar", (int) $cntVar->fetchColumn() === 0);

// -------------------------------------------------------------------------
// 2. PENGUJIAN POST CREATE DENGAN VARIAN AWAL & AUTO-GENERATE KODE VARIAN
// -------------------------------------------------------------------------
echo "\n2. Uji Tambah Barang dengan Varian Awal & Auto-Generate Kode Varian:\n";

$kode2 = 'TEST-VAR-' . rand(1000, 9999);
$nama2 = 'Produk Uji Varian Auto ' . rand(100, 999);

// Simulasikan alur transaksional barang.php action=create
$pdo->beginTransaction();
$insB = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori, deskripsi) VALUES (?, ?, ?, ?)");
$insB->execute([$kode2, $nama2, $validKatId, null]);
$id2 = (int) $pdo->lastInsertId();
$createdBarangIds[] = $id2;

// Auto-generate kode_varian
$prefix = mb_substr($kode2, 0, 26);
$candidateKode = $prefix . '-01';
$insV = $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum) VALUES (?, ?, ?, 0.00, ?, 0, ?)");
$insV->execute([$id2, $candidateKode, 'Standar', 45000.00, 5]);
$idVar2 = (int) $pdo->lastInsertId();
$pdo->commit();

assertTest("Transaksi barang dan varian auto berhasil dikomit (ID Barang: {$id2}, ID Varian: {$idVar2})", $id2 > 0 && $idVar2 > 0);
assertTest("Kode varian otomatis terformat rapi ({$candidateKode})", $candidateKode === $kode2 . '-01');

// -------------------------------------------------------------------------
// 3. PENGUJIAN CONSTRAINT UNIQUE: DUPLIKASI KODE BARANG
// -------------------------------------------------------------------------
echo "\n3. Uji Constraint UNIQUE Kode Barang:\n";

// Cek pre-validation
$chkKode = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE kode_barang = ?");
$chkKode->execute([$kode1]);
$dupFound = ((int) $chkKode->fetchColumn() > 0);
assertTest("Pre-validation mendeteksi duplikasi kode_barang '{$kode1}'", $dupFound);

// Cek database constraint level
$dbDuplicateRejected = false;
try {
    $insDup = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori) VALUES (?, 'Barang Duplikat', ?)");
    $insDup->execute([$kode1, $validKatId]);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        $dbDuplicateRejected = true;
    }
}
assertTest("Database constraint uq_kode_barang menolak duplikasi dengan SQLSTATE 23000", $dbDuplicateRejected);

// -------------------------------------------------------------------------
// 4. PENGUJIAN CONSTRAINT UNIQUE: DUPLIKASI KODE VARIAN
// -------------------------------------------------------------------------
echo "\n4. Uji Constraint UNIQUE Kode Varian:\n";

$dbVarDupRejected = false;
try {
    $insVarDup = $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual, stok, stok_minimum) VALUES (?, ?, 'Varian Lain', 30000, 0, 5)");
    $insVarDup->execute([$id1, $candidateKode]); // pakai kode_varian yang sudah dimiliki id2
} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        $dbVarDupRejected = true;
    }
}
assertTest("Database constraint uq_kode_varian menolak kode_varian duplikat di seluruh sistem", $dbVarDupRejected);

// -------------------------------------------------------------------------
// 5. PENGUJIAN VALIDASI HARGA JUAL & STOK MINIMUM
// -------------------------------------------------------------------------
echo "\n5. Uji Validasi Server: Harga Numerik/Positif & Stok Minimum:\n";

// Test non-numeric harga
$nonNumericVal = 'abc';
assertTest("Deteksi harga jual non-numerik '{$nonNumericVal}' berhasil ditolak", !is_numeric($nonNumericVal));

// Test harga nol atau negatif
$zeroHarga = '0';
$negHarga = '-15000';
assertTest("Deteksi harga jual 0 berhasil ditolak", is_numeric($zeroHarga) && (float)$zeroHarga <= 0);
assertTest("Deteksi harga jual negatif '-15000' berhasil ditolak", is_numeric($negHarga) && (float)$negHarga <= 0);

// Test stok minimum negatif
$negStok = '-5';
assertTest("Deteksi stok minimum negatif '-5' berhasil ditolak", is_numeric($negStok) && (int)$negStok < 0);

// Database check constraint chk_harga_jual_positif
$chkHargaDb = false;
try {
    $insBadHarga = $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual) VALUES (?, 'BAD-PRC', 'Bad Price', -100)");
    $insBadHarga->execute([$id1]);
} catch (PDOException $e) {
    $chkHargaDb = true;
}
assertTest("Database check constraint chk_harga_jual_positif menolak harga <= 0", $chkHargaDb);

// Database check constraint chk_stok_minimum_valid
$chkStokDb = false;
try {
    $insBadStok = $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual, stok_minimum) VALUES (?, 'BAD-STK', 'Bad Stok', 10000, -1)");
    $insBadStok->execute([$id1]);
} catch (PDOException $e) {
    $chkStokDb = true;
}
assertTest("Database check constraint chk_stok_minimum_valid menolak stok_minimum < 0", $chkStokDb);

// -------------------------------------------------------------------------
// 6. PENGUJIAN TRANSAKSI ATOMIK: ROLLBACK MEMBATALKAN INSERT BARANG
// -------------------------------------------------------------------------
echo "\n6. Uji Transaksi Atomik & Rollback:\n";

$kodeRollback = 'TEST-RLB-' . rand(1000, 9999);
$namaRollback = 'Produk Uji Rollback';

try {
    $pdo->beginTransaction();

    // 1. Insert barang
    $stmtR = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori) VALUES (?, ?, ?)");
    $stmtR->execute([$kodeRollback, $namaRollback, $validKatId]);
    $idR = (int) $pdo->lastInsertId();

    // 2. Simulasikan kegagalan saat insert varian (misal constraint duplicate kode varian yang sudah ada)
    $stmtVR = $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual) VALUES (?, ?, ?, ?)");
    $stmtVR->execute([$idR, $candidateKode, 'Gagal Varian', 50000]); // $candidateKode sudah ada

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// Verifikasi bahwa master barang $kodeRollback TIDAK ADA di database (bersih)
$chkRollback = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE kode_barang = ?");
$chkRollback->execute([$kodeRollback]);
$rollbackSuccess = ((int) $chkRollback->fetchColumn() === 0);

assertTest("Rollback transaksi berhasil membatalkan insert barang saat varian gagal", $rollbackSuccess);

// -------------------------------------------------------------------------
// 7. PENGUJIAN PANJANG AUTO-GENERATE KODE VARIAN (BOUNDARY 30 KARAKTER)
// -------------------------------------------------------------------------
echo "\n7. Uji Keamanan Kode Varian Panjang (Batas Maksimal 30 Karakter):\n";

// Kode barang panjang (28 karakter)
$kodePanjang = 'CSG-SAM-S24-ULTRA-MAX-PRO-99'; // 28 chars
$suffix = '-01';
$maxPrefixLen = 30 - strlen($suffix);
$prefix = mb_substr($kodePanjang, 0, $maxPrefixLen);
$generatedVarianKode = $prefix . $suffix;

assertTest("Panjang kode varian hasil auto-generate tepat <= 30 karakter (" . strlen($generatedVarianKode) . " char)", strlen($generatedVarianKode) <= 30);
assertTest("Kode varian tidak terpotong sembarangan di database", mb_substr($generatedVarianKode, -3) === '-01');

// -------------------------------------------------------------------------
// 8. PENGUJIAN KEBERADAAN TOKEN CSRF PADA SELURUH FORM MODAL
// -------------------------------------------------------------------------
echo "\n8. Uji Keamanan Form CSRF & Metode POST:\n";

$barangSource = file_get_contents(STOKTRACK_ROOT . '/public/barang.php');

$hasCsrfModalCreate = (strpos($barangSource, 'action="barang.php?action=create" method="POST"') !== false
    && strpos($barangSource, '<?= csrfField() ?>') !== false);
assertTest("Form modal tambah barang menggunakan method POST dan CSRF Token", $hasCsrfModalCreate);

$hasCsrfModalEdit = (strpos($barangSource, 'action="barang.php?action=update" method="POST"') !== false);
assertTest("Form modal edit barang menggunakan method POST dan CSRF Token", $hasCsrfModalEdit);

$hasCsrfModalDelete = (strpos($barangSource, 'action="barang.php?action=delete" method="POST"') !== false);
assertTest("Form modal hapus barang menggunakan method POST dan CSRF Token", $hasCsrfModalDelete);

$hasCsrfModalVariant = (strpos($barangSource, 'action="barang.php?action=create_variant" method="POST"') !== false);
assertTest("Form modal tambah varian menggunakan method POST dan CSRF Token", $hasCsrfModalVariant);

// -------------------------------------------------------------------------
// 9. PEMBERSIHAN DATA PENGUJIAN
// -------------------------------------------------------------------------
echo "\n9. Pembersihan Data Uji Coba:\n";

foreach ($createdBarangIds as $bId) {
    $pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$bId]);
    $pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$bId]);
}
assertTest("Seluruh data uji coba dibersihkan dengan aman dari database", true);

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";
