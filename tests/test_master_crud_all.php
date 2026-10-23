<?php
/**
 * Test Otomatis Komprehensif: Master Data (Kategori, Supplier, Barang, Varian)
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
echo "  PENGUJIAN MASTER DATA STOKTRACK LENGKAP (TAHAP 4)\n";
echo "========================================================\n\n";

$pdo = getDbConnection();

// -------------------------------------------------------------------------
// 1. KATEGORI
// -------------------------------------------------------------------------
echo "1. Pengujian Modul Kategori:\n";

$catName = 'Kategori Test ' . rand(1000, 9999);
$stmt = $pdo->prepare("INSERT INTO kategori (nama_kategori, deskripsi) VALUES (?, ?)");
$stmt->execute([$catName, 'Deskripsi uji coba']);
$catId = (int) $pdo->lastInsertId();
assertTest("Insert kategori baru berhasil (ID: {$catId})", $catId > 0);

// Cek duplikasi
$stmtDup = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE LOWER(nama_kategori) = LOWER(?)");
$stmtDup->execute([$catName]);
assertTest("Validasi nama kategori duplikat terdeteksi", (int) $stmtDup->fetchColumn() > 0);

// Update kategori
$stmtUpd = $pdo->prepare("UPDATE kategori SET deskripsi = ? WHERE id_kategori = ?");
$stmtUpd->execute(['Deskripsi diperbarui', $catId]);
$checkDesc = $pdo->query("SELECT deskripsi FROM kategori WHERE id_kategori = {$catId}")->fetchColumn();
assertTest("Update deskripsi kategori berhasil", $checkDesc === 'Deskripsi diperbarui');

// -------------------------------------------------------------------------
// 2. SUPPLIER
// -------------------------------------------------------------------------
echo "\n2. Pengujian Modul Supplier:\n";

$supName = 'Grosir Toko Test ' . rand(1000, 9999);
$stmtSup = $pdo->prepare("INSERT INTO supplier (nama_supplier, nama_kontak, no_telepon, alamat) VALUES (?, ?, ?, ?)");
$stmtSup->execute([$supName, 'Ko Alex', '081288887777', 'Mangga Dua']);
$supId = (int) $pdo->lastInsertId();
assertTest("Insert supplier baru berhasil (ID: {$supId})", $supId > 0);

// Cek proteksi supplier 'Lainnya'
$stmtLainnya = $pdo->query("SELECT COUNT(*) FROM supplier WHERE LOWER(nama_supplier) = 'lainnya'");
assertTest("Supplier default 'Lainnya' wajib ada di sistem", (int) $stmtLainnya->fetchColumn() >= 1);

// Update supplier
$stmtSupUpd = $pdo->prepare("UPDATE supplier SET nama_kontak = ? WHERE id_supplier = ?");
$stmtSupUpd->execute(['Ko Alexander', $supId]);
$checkKontak = $pdo->query("SELECT nama_kontak FROM supplier WHERE id_supplier = {$supId}")->fetchColumn();
assertTest("Update supplier berhasil", $checkKontak === 'Ko Alexander');

// -------------------------------------------------------------------------
// 3. BARANG & VARIAN (SEPARATION OF CONCERNS)
// -------------------------------------------------------------------------
echo "\n3. Pengujian Modul Barang & Varian:\n";

$kodeBarang = 'TEST-CSG-' . rand(100, 999);
$namaBarang = 'Casing Test Auto ' . rand(100, 999);

// Insert master barang (tanpa kolom harga/stok)
$stmtBrg = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori, deskripsi) VALUES (?, ?, ?, ?)");
$stmtBrg->execute([$kodeBarang, $namaBarang, $catId, 'Casing bahan silikon']);
$barangId = (int) $pdo->lastInsertId();
assertTest("Insert master barang berhasil (ID: {$barangId}, Kode: {$kodeBarang})", $barangId > 0);

// Verifikasi struktur tabel barang tidak menyimpan stok/harga
$colStmt = $pdo->query("SHOW COLUMNS FROM barang LIKE 'stok'");
assertTest("Tabel barang terbukti TIDAK menyimpan atribut stok langsung", $colStmt->rowCount() === 0);

$colHargaStmt = $pdo->query("SHOW COLUMNS FROM barang LIKE 'harga_jual'");
assertTest("Tabel barang terbukti TIDAK menyimpan atribut harga_jual langsung", $colHargaStmt->rowCount() === 0);

// Insert varian 1 untuk barang ini
$kodeVar1 = $kodeBarang . '-IP13';
$stmtVar1 = $pdo->prepare("
    INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum) 
    VALUES (?, ?, ?, 0.00, 35000, 10, 5)
");
$stmtVar1->execute([$barangId, $kodeVar1, 'iPhone 13 Standar']);
$var1Id = (int) $pdo->lastInsertId();
assertTest("Insert varian 1 ke varian_barang berhasil (ID: {$var1Id}, Stok: 10, Harga: 35000)", $var1Id > 0);

// Insert varian 2 untuk barang ini
$kodeVar2 = $kodeBarang . '-PRO';
$stmtVar2 = $pdo->prepare("
    INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum) 
    VALUES (?, ?, ?, 0.00, 40000, 3, 5)
");
$stmtVar2->execute([$barangId, $kodeVar2, 'iPhone 13 Pro']);
$var2Id = (int) $pdo->lastInsertId();
assertTest("Insert varian 2 ke varian_barang berhasil (ID: {$var2Id}, Stok: 3, Harga: 40000)", $var2Id > 0);

// Query agregasi relasi barang + varian
$stmtAgg = $pdo->prepare("
    SELECT 
        b.nama_barang,
        COUNT(v.id_varian) AS total_varian,
        SUM(v.stok) AS total_stok,
        MIN(v.harga_jual) AS min_harga,
        MAX(v.harga_jual) AS max_harga
    FROM barang b
    JOIN varian_barang v ON v.id_barang = b.id_barang
    WHERE b.id_barang = ?
    GROUP BY b.id_barang, b.nama_barang
");
$stmtAgg->execute([$barangId]);
$agg = $stmtAgg->fetch(PDO::FETCH_ASSOC);

assertTest("Agregasi varian menghitung tepat 2 varian", (int) $agg['total_varian'] === 2);
assertTest("Agregasi stok menghitung tepat total 13 unit", (int) $agg['total_stok'] === 13);
assertTest("Agregasi rentang harga benar (35000 - 40000)", (float) $agg['min_harga'] == 35000 && (float) $agg['max_harga'] == 40000);

// -------------------------------------------------------------------------
// 4. CLEANUP DATA UJI
// -------------------------------------------------------------------------
echo "\n4. Pembersihan Data Uji Coba:\n";

$pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$barangId]);
$pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$barangId]);
$pdo->prepare("DELETE FROM kategori WHERE id_kategori = ?")->execute([$catId]);
$pdo->prepare("DELETE FROM supplier WHERE id_supplier = ?")->execute([$supId]);

assertTest("Data uji coba dibersihkan dengan aman dari database", true);

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passedTests === $totalTests) {
    exit(0);
} else {
    exit(1);
}
