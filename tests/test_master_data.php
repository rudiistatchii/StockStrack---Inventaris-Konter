<?php
/**
 * Test Otomatis: Verifikasi Master Data Kategori & Supplier (Tahap 4)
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
echo "  PENGUJIAN MASTER DATA KATEGORI & SUPPLIER (TAHAP 4)\n";
echo "========================================================\n\n";

$pdo = getDbConnection();

// -------------------------------------------------------------------------
// 1. PENGUJIAN LOGIKA CRUD KATEGORI
// -------------------------------------------------------------------------
echo "1. Pengujian Kategori:\n";

// Cek data default kategori
$st = $pdo->query("SELECT COUNT(*) FROM kategori");
$initialCatCount = (int) $st->fetchColumn();
assertTest("Kategori default tersedia di database (>= 5 kategori)", $initialCatCount >= 5);

// Test Tambah Kategori
$testCatName = 'Tempered Glass Test ' . rand(100, 999);
$insertStmt = $pdo->prepare("INSERT INTO kategori (nama_kategori, deskripsi) VALUES (?, ?)");
$insertStmt->execute([$testCatName, 'Pelindung layar anti gores']);
$testCatId = (int) $pdo->lastInsertId();

assertTest("Insert kategori baru berhasil (ID: {$testCatId})", $testCatId > 0);

// Test Cek Duplikasi (case-insensitive)
$dupCheck = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE LOWER(nama_kategori) = LOWER(?)");
$dupCheck->execute([strtoupper($testCatName)]);
$isDup = ((int) $dupCheck->fetchColumn() > 0);
assertTest("Pemeriksaan nama kategori duplikat berhasil mendeteksi nama sama", $isDup);

// Test Edit Kategori
$updateStmt = $pdo->prepare("UPDATE kategori SET nama_kategori = ?, deskripsi = ? WHERE id_kategori = ?");
$updateStmt->execute([$testCatName . ' Edit', 'Deskripsi baru', $testCatId]);

$fetchStmt = $pdo->prepare("SELECT nama_kategori, deskripsi FROM kategori WHERE id_kategori = ?");
$fetchStmt->execute([$testCatId]);
$updatedCat = $fetchStmt->fetch(PDO::FETCH_ASSOC);
assertTest("Update nama & deskripsi kategori berhasil tersimpan", 
    $updatedCat && $updatedCat['nama_kategori'] === ($testCatName . ' Edit') && $updatedCat['deskripsi'] === 'Deskripsi baru'
);

// Test Hapus Kategori Tanpa Relasi
$delStmt = $pdo->prepare("DELETE FROM kategori WHERE id_kategori = ?");
$delStmt->execute([$testCatId]);

$checkDel = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE id_kategori = ?");
$checkDel->execute([$testCatId]);
assertTest("Delete kategori uji coba berhasil", (int) $checkDel->fetchColumn() === 0);

// -------------------------------------------------------------------------
// 2. PENGUJIAN LOGIKA CRUD SUPPLIER
// -------------------------------------------------------------------------
echo "\n2. Pengujian Supplier:\n";

// Cek supplier default 'Lainnya'
$supStmt = $pdo->prepare("SELECT COUNT(*) FROM supplier WHERE LOWER(nama_supplier) = 'lainnya'");
$supStmt->execute();
assertTest("Supplier default sistem 'Lainnya' wajib ada", (int) $supStmt->fetchColumn() >= 1);

// Test Tambah Supplier Baru
$testSupName = 'Grosir HP Maju ' . rand(100, 999);
$insertSup = $pdo->prepare("INSERT INTO supplier (nama_supplier, nama_kontak, no_telepon, alamat) VALUES (?, ?, ?, ?)");
$insertSup->execute([$testSupName, 'Pak Budi', '081299998888', 'Roxy Square Lantai 1']);
$testSupId = (int) $pdo->lastInsertId();

assertTest("Insert supplier baru berhasil (ID: {$testSupId})", $testSupId > 0);

// Test Edit Supplier
$updateSup = $pdo->prepare("UPDATE supplier SET nama_supplier = ?, nama_kontak = ?, no_telepon = ?, alamat = ? WHERE id_supplier = ?");
$updateSup->execute([$testSupName . ' Update', 'Pak Budi Santoso', '081299998888', 'Roxy Square Lantai 2', $testSupId]);

$fetchSup = $pdo->prepare("SELECT nama_supplier, nama_kontak, alamat FROM supplier WHERE id_supplier = ?");
$fetchSup->execute([$testSupId]);
$updatedSup = $fetchSup->fetch(PDO::FETCH_ASSOC);
assertTest("Update supplier berhasil tersimpan", 
    $updatedSup && $updatedSup['nama_kontak'] === 'Pak Budi Santoso' && $updatedSup['alamat'] === 'Roxy Square Lantai 2'
);

// Test Hapus Supplier Uji Coba
$delSup = $pdo->prepare("DELETE FROM supplier WHERE id_supplier = ?");
$delSup->execute([$testSupId]);

$checkDelSup = $pdo->prepare("SELECT COUNT(*) FROM supplier WHERE id_supplier = ?");
$checkDelSup->execute([$testSupId]);
assertTest("Delete supplier uji coba berhasil", (int) $checkDelSup->fetchColumn() === 0);

// -------------------------------------------------------------------------
// 3. PENGUJIAN QUERY RELASI (AGGREGATION COUNT)
// -------------------------------------------------------------------------
echo "\n3. Pengujian Query Relasi Data:\n";

$catQuery = "
    SELECT k.nama_kategori, COUNT(b.id_barang) AS total_barang
    FROM kategori k
    LEFT JOIN barang b ON b.id_kategori = k.id_kategori
    GROUP BY k.id_kategori, k.nama_kategori
";
$catRes = $pdo->query($catQuery)->fetchAll(PDO::FETCH_ASSOC);
assertTest("Query relasi kategori LEFT JOIN barang dapat dieksekusi tanpa error", is_array($catRes) && count($catRes) > 0);

$supQuery = "
    SELECT s.nama_supplier, COUNT(p.id_pembelian) AS total_pembelian
    FROM supplier s
    LEFT JOIN pembelian p ON p.id_supplier = s.id_supplier
    GROUP BY s.id_supplier, s.nama_supplier
";
$supRes = $pdo->query($supQuery)->fetchAll(PDO::FETCH_ASSOC);
assertTest("Query relasi supplier LEFT JOIN pembelian dapat dieksekusi tanpa error", is_array($supRes) && count($supRes) > 0);

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passedTests === $totalTests) {
    exit(0);
} else {
    exit(1);
}
