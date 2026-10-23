<?php
/**
 * Test Suite: Transaksi Barang Masuk / Pembelian (Tahap 6)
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
echo "  PENGUJIAN TRANSAKSI BARANG MASUK / PEMBELIAN (TAHAP 6)\n";
echo "========================================================\n\n";

$pdo = getDbConnection();

$cleanupPembelianIds = [];
$cleanupBarangIds = [];

try {
    // -------------------------------------------------------------------------
    // Siapkan Data Uji Coba: Supplier, Kategori, Produk & 2 Varian
    // -------------------------------------------------------------------------
    $stmtSup = $pdo->query("SELECT id_supplier FROM supplier LIMIT 1");
    $idSupplier = (int) $stmtSup->fetchColumn();
    if ($idSupplier <= 0) {
        $pdo->exec("INSERT INTO supplier (nama_supplier) VALUES ('Supplier Uji Pembelian')");
        $idSupplier = (int) $pdo->lastInsertId();
    }

    $stmtKat = $pdo->query("SELECT id_kategori FROM kategori LIMIT 1");
    $idKategori = (int) $stmtKat->fetchColumn();

    $stmtUser = $pdo->query("SELECT id_pengguna FROM pengguna LIMIT 1");
    $idPengguna = (int) $stmtUser->fetchColumn();

    // Buat Master Produk untuk Uji Coba
    $kodeProdukUji = 'TEST-BL-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $pdo->prepare("INSERT INTO barang (id_kategori, kode_barang, nama_barang) VALUES (?, ?, ?)")
        ->execute([$idKategori, $kodeProdukUji, 'Produk Uji Kulakan']);
    $idBarangUji = (int) $pdo->lastInsertId();
    $cleanupBarangIds[] = $idBarangUji;

    // Varian 1 (Stok awal: 10, Modal awal: 15.000)
    $stmtVar = $pdo->prepare("
        INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtVar->execute([$idBarangUji, $kodeProdukUji . '-V1', 'Varian Kulakan A', 15000, 25000, 10, 5]);
    $idVarianA = (int) $pdo->lastInsertId();

    // Varian 2 (Stok awal: 5, Modal awal: 20.000)
    $stmtVar->execute([$idBarangUji, $kodeProdukUji . '-V2', 'Varian Kulakan B', 20000, 35000, 5, 2]);
    $idVarianB = (int) $pdo->lastInsertId();

    // -------------------------------------------------------------------------
    // 1. Uji Transaksi Barang Masuk Multi-Item Atomik
    // -------------------------------------------------------------------------
    echo "1. Uji Transaksi Barang Masuk Multi-Item (Kulakan):\n";

    $kodeFaktur = 'BL-TEST-' . date('Ymd') . '-' . rand(1000, 9999);
    $tanggalBeli = date('Y-m-d');
    
    // Rencana Pembelian:
    // - Varian A beli 25 unit @ Rp 16.000 (Subtotal: 400.000)
    // - Varian B beli 15 unit @ Rp 22.000 (Subtotal: 330.000)
    // Total Belanja: Rp 730.000
    $itemsToBuy = [
        ['id_varian' => $idVarianA, 'jumlah' => 25, 'harga_beli' => 16000.00, 'subtotal' => 400000.00],
        ['id_varian' => $idVarianB, 'jumlah' => 15, 'harga_beli' => 22000.00, 'subtotal' => 330000.00],
    ];
    $totalFaktur = 730000.00;

    $pdo->beginTransaction();

    $stmtBeli = $pdo->prepare("
        INSERT INTO pembelian (kode_pembelian, id_supplier, id_pengguna, tanggal_pembelian, total_harga, keterangan)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmtBeli->execute([$kodeFaktur, $idSupplier, $idPengguna, $tanggalBeli, $totalFaktur, 'Nota Uji Coba Multi-Item']);
    $idPembelianBaru = (int) $pdo->lastInsertId();
    $cleanupPembelianIds[] = $idPembelianBaru;

    $stmtDet = $pdo->prepare("
        INSERT INTO detail_pembelian (id_pembelian, id_varian, jumlah, harga_beli_satuan)
        VALUES (?, ?, ?, ?)
    ");

    $stmtUpdStok = $pdo->prepare("
        UPDATE varian_barang 
        SET stok = stok + ?, 
            harga_beli_terakhir = ?
        WHERE id_varian = ?
    ");

    foreach ($itemsToBuy as $it) {
        $stmtDet->execute([$idPembelianBaru, $it['id_varian'], $it['jumlah'], $it['harga_beli']]);
        $stmtUpdStok->execute([$it['jumlah'], $it['harga_beli'], $it['id_varian']]);
    }

    $pdo->commit();

    assertTest("Transaksi pembelian berhasil dikomit (ID: {$idPembelianBaru})", $idPembelianBaru > 0);

    // 2. Verifikasi Kenaikan Stok Fisik & Update Harga Modal
    echo "\n2. Verifikasi Penambahan Stok Fisik & Pembaruan Harga Modal:\n";

    // Cek Varian A (Awal 10 + Beli 25 = 35)
    $stmtCheckA = $pdo->prepare("SELECT stok, harga_beli_terakhir FROM varian_barang WHERE id_varian = ?");
    $stmtCheckA->execute([$idVarianA]);
    $resA = $stmtCheckA->fetch(PDO::FETCH_ASSOC);

    assertTest("Stok fisik Varian A bertambah tepat (10 + 25 = 35 unit)", (int)$resA['stok'] === 35);
    assertTest("Harga modal terakhir Varian A diperbarui ke Rp 16.000", (float)$resA['harga_beli_terakhir'] === 16000.00);

    // Cek Varian B (Awal 5 + Beli 15 = 20)
    $stmtCheckB = $pdo->prepare("SELECT stok, harga_beli_terakhir FROM varian_barang WHERE id_varian = ?");
    $stmtCheckB->execute([$idVarianB]);
    $resB = $stmtCheckB->fetch(PDO::FETCH_ASSOC);

    assertTest("Stok fisik Varian B bertambah tepat (5 + 15 = 20 unit)", (int)$resB['stok'] === 20);
    assertTest("Harga modal terakhir Varian B diperbarui ke Rp 22.000", (float)$resB['harga_beli_terakhir'] === 22000.00);

    // 3. Verifikasi Tabel Detail Pembelian & Stored Generated Column Subtotal
    echo "\n3. Verifikasi Detail Pembelian & Generated Subtotal Column:\n";

    $stmtDetailCheck = $pdo->prepare("
        SELECT id_varian, jumlah, harga_beli_satuan, subtotal 
        FROM detail_pembelian 
        WHERE id_pembelian = ? 
        ORDER BY id_detail_pembelian ASC
    ");
    $stmtDetailCheck->execute([$idPembelianBaru]);
    $details = $stmtDetailCheck->fetchAll(PDO::FETCH_ASSOC);

    assertTest("Tepat 2 baris item tercatat di detail_pembelian", count($details) === 2);
    assertTest("Generated column subtotal baris 1 akurat (25 x 16.000 = 400.000)", (float)$details[0]['subtotal'] === 400000.00);
    assertTest("Generated column subtotal baris 2 akurat (15 x 22.000 = 330.000)", (float)$details[1]['subtotal'] === 330000.00);

    // 4. Uji Rollback Transaksi Jika Terjadi Kesalahan
    echo "\n4. Uji Integritas ACID & Rollback Transaksi Gagal:\n";

    $stokSebelumGagal = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVarianA}")->fetchColumn();
    $kodeFakturGagal = 'BL-FAIL-' . rand(1000, 9999);
    $rolledBack = false;

    try {
        $pdo->beginTransaction();

        $stmtBeli->execute([$kodeFakturGagal, $idSupplier, $idPengguna, $tanggalBeli, 100000, 'Nota Gagal']);
        $idBeliGagal = (int) $pdo->lastInsertId();
        $cleanupPembelianIds[] = $idBeliGagal;

        // Item 1: Sukses
        $stmtDet->execute([$idBeliGagal, $idVarianA, 10, 15000]);
        $stmtUpdStok->execute([10, 15000, $idVarianA]);

        // Item 2: Sengaja digagalkan dengan constraint jumlah <= 0
        $stmtDet->execute([$idBeliGagal, $idVarianB, -5, 20000]); // CHECK constraint chk_jumlah_beli_positif akan memicu exception

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        $rolledBack = true;
    }

    assertTest("Database memicu exception saat item kedua memiliki jumlah negatif", $rolledBack);

    $stokSetelahGagal = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVarianA}")->fetchColumn();
    assertTest("Rollback membatalkan penambahan stok item 1 (stok tetap {$stokSebelumGagal})", $stokSetelahGagal === $stokSebelumGagal);

    $headerCount = (int) $pdo->query("SELECT COUNT(*) FROM pembelian WHERE kode_pembelian = '{$kodeFakturGagal}'")->fetchColumn();
    assertTest("Header nota pembelian gagal tidak tersimpan di database", $headerCount === 0);

    // 5. Uji Keberadaan File public/pembelian.php & Proteksi Akses
    echo "\n5. Uji Kesiapan Modul public/pembelian.php:\n";
    $pembelianFile = STOKTRACK_ROOT . '/public/pembelian.php';
    assertTest("File public/pembelian.php tersedia", file_exists($pembelianFile));

    $pembelianSource = file_get_contents($pembelianFile);
    assertTest("public/pembelian.php menerapkan requireAuth()", str_contains($pembelianSource, "requireAuth('login.php')"));
    assertTest("public/pembelian.php menerapkan proteksi CSRF", str_contains($pembelianSource, 'verifyCsrfToken'));
    assertTest("public/pembelian.php menerapkan transaksi PDO beginTransaction", str_contains($pembelianSource, '$pdo->beginTransaction()'));

} finally {
    // Bersihkan data uji coba
    if (!empty($cleanupPembelianIds)) {
        $in = implode(',', array_map('intval', $cleanupPembelianIds));
        $pdo->exec("DELETE FROM detail_pembelian WHERE id_pembelian IN ({$in})");
        $pdo->exec("DELETE FROM pembelian WHERE id_pembelian IN ({$in})");
    }
    if (!empty($cleanupBarangIds)) {
        $in = implode(',', array_map('intval', $cleanupBarangIds));
        $pdo->exec("DELETE FROM varian_barang WHERE id_barang IN ({$in})");
        $pdo->exec("DELETE FROM barang WHERE id_barang IN ({$in})");
    }
}

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passedTests === $totalTests) {
    exit(0);
} else {
    exit(1);
}
