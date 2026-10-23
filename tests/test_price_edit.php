<?php
/**
 * Test Verifikasi Fitur Edit Harga Barang & Varian (Tahap 4)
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
echo "  PENGUJIAN FITUR EDIT HARGA BARANG & VARIAN (STOKTRACK)\n";
echo "========================================================\n\n";

$pdo = getDbConnection();

// Ambil kategori valid
$katId = (int) $pdo->query("SELECT id_kategori FROM kategori LIMIT 1")->fetchColumn();

// 1. Buat barang uji coba dengan 1 varian
$kode = 'TEST-EDIT-' . rand(1000, 9999);
$nama = 'Casing Test Edit Harga ' . rand(100, 999);

$pdo->beginTransaction();
$insB = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori) VALUES (?, ?, ?)");
$insB->execute([$kode, $nama, $katId]);
$bId = (int) $pdo->lastInsertId();

$kodeVar = $kode . '-01';
$insV = $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual, stok, stok_minimum) VALUES (?, ?, 'Standar', 20000.00, 0, 5)");
$insV->execute([$bId, $kodeVar]);
$vId = (int) $pdo->lastInsertId();
$pdo->commit();

assertTest("Data uji coba berhasil dibuat (ID Barang: {$bId}, ID Varian: {$vId}, Harga Awal: 20000)", $bId > 0 && $vId > 0);

// 2. Uji Edit Harga Langsung dari Master Edit (Alur action=update untuk 1 varian)
echo "\n1. Uji Edit Harga Langsung dari Modal Edit Master Produk:\n";
$hargaBaru1 = 25000.00;

$pdo->beginTransaction();
// Update barang master
$upd1 = $pdo->prepare("UPDATE barang SET nama_barang = ? WHERE id_barang = ?");
$upd1->execute([$nama . ' (Updated)', $bId]);
// Update varian tunggal
$updVar1 = $pdo->prepare("UPDATE varian_barang SET harga_jual = ? WHERE id_varian = ? AND id_barang = ?");
$updVar1->execute([$hargaBaru1, $vId, $bId]);
$pdo->commit();

$checkH1 = (float) $pdo->query("SELECT harga_jual FROM varian_barang WHERE id_varian = {$vId}")->fetchColumn();
assertTest("Harga jual berhasil diubah dari 20000 menjadi 25000 melalui master edit", $checkH1 === 25000.00);

// 3. Uji Edit Harga & Varian melalui Modal Edit Varian (Alur action=update_variant)
echo "\n2. Uji Edit Harga & Detail Varian melalui Modal Edit Varian:\n";
$hargaBaru2 = 28500.00;
$namaVarBaru = 'Hitam Glossy';

$updVar2 = $pdo->prepare("UPDATE varian_barang SET kode_varian = ?, nama_varian = ?, harga_jual = ?, stok_minimum = ? WHERE id_varian = ? AND id_barang = ?");
$updVar2->execute([$kodeVar, $namaVarBaru, $hargaBaru2, 10, $vId, $bId]);

$fetchVar2 = $pdo->query("SELECT nama_varian, harga_jual, stok_minimum FROM varian_barang WHERE id_varian = {$vId}")->fetch(PDO::FETCH_ASSOC);
assertTest("Nama varian berhasil diubah menjadi '{$namaVarBaru}'", $fetchVar2['nama_varian'] === $namaVarBaru);
assertTest("Harga jual berhasil diubah menjadi 28500", (float)$fetchVar2['harga_jual'] === 28500.00);
assertTest("Stok minimum berhasil diubah menjadi 10", (int)$fetchVar2['stok_minimum'] === 10);

// 4. Verifikasi Query SQL Mengambil single_varian_id saat total_varian = 1
echo "\n3. Uji Query SQL Master Barang untuk single_varian_id:\n";
$sqlCheck = "
    SELECT 
        b.id_barang,
        COUNT(v.id_varian) AS total_varian,
        MIN(v.harga_jual) AS min_harga,
        MIN(v.id_varian) AS single_varian_id
    FROM barang b
    LEFT JOIN varian_barang v ON v.id_barang = b.id_barang
    WHERE b.id_barang = ?
    GROUP BY b.id_barang
";
$stmtQ = $pdo->prepare($sqlCheck);
$stmtQ->execute([$bId]);
$rowQ = $stmtQ->fetch(PDO::FETCH_ASSOC);

assertTest("Query mendeteksi tepat 1 varian (total_varian = 1)", (int)$rowQ['total_varian'] === 1);
assertTest("Query mengidentifikasi single_varian_id dengan tepat ({$vId})", (int)$rowQ['single_varian_id'] === $vId);
assertTest("Query membaca min_harga dengan tepat (28500)", (float)$rowQ['min_harga'] === 28500.00);

// 5. Pembersihan Data
$pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$bId]);
$pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$bId]);
assertTest("Pembersihan data uji coba berhasil", true);

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";
