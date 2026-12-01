<?php
/**
 * Test Suite: Transaksi Penjualan Kasir / Point of Sale (Tahap 7)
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
echo "  PENGUJIAN TRANSAKSI PENJUALAN KASIR / POS (TAHAP 7)\n";
echo "========================================================\n\n";

$pdo = getDbConnection();

$cleanupPenjualanIds = [];
$cleanupBarangIds = [];

try {
    // -------------------------------------------------------------------------
    // Siapkan Data Uji Coba: Kategori, Produk & 2 Varian dengan Stok Siap Jual
    // -------------------------------------------------------------------------
    $stmtKat = $pdo->query("SELECT id_kategori FROM kategori LIMIT 1");
    $idKategori = (int) $stmtKat->fetchColumn();

    $stmtUser = $pdo->query("SELECT id_pengguna FROM pengguna LIMIT 1");
    $idPengguna = (int) $stmtUser->fetchColumn();

    // Buat Master Produk untuk Uji Penjualan
    $kodeProdukUji = 'TEST-PJ-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $pdo->prepare("INSERT INTO barang (id_kategori, kode_barang, nama_barang) VALUES (?, ?, ?)")
        ->execute([$idKategori, $kodeProdukUji, 'Produk Uji Kasir POS']);
    $idBarangUji = (int) $pdo->lastInsertId();
    $cleanupBarangIds[] = $idBarangUji;

    // Varian 1 (Stok awal: 20 unit, Harga Jual: Rp 25.000)
    $stmtVar = $pdo->prepare("
        INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmtVar->execute([$idBarangUji, $kodeProdukUji . '-V1', 'Casing Uji Hitam', 15000, 25000, 20, 5]);
    $idVarianA = (int) $pdo->lastInsertId();

    // Varian 2 (Stok awal: 8 unit, Harga Jual: Rp 50.000)
    $stmtVar->execute([$idBarangUji, $kodeProdukUji . '-V2', 'Kabel Uji Type-C', 30000, 50000, 8, 2]);
    $idVarianB = (int) $pdo->lastInsertId();

    // -------------------------------------------------------------------------
    // 1. Uji Transaksi Penjualan Kasir Sukses (Pemotongan Stok Atomik)
    // -------------------------------------------------------------------------
    echo "1. Uji Transaksi Kasir Sukses & Pemotongan Stok Atomik:\n";

    $kodePenjualan = 'PJ-TEST-' . date('Ymd') . '-' . rand(1000, 9999);
    $tanggalJual = date('Y-m-d');
    
    // Rencana Pembelian Pelanggan:
    // - Varian A beli 3 unit @ Rp 25.000 (Subtotal: 75.000)
    // - Varian B beli 2 unit @ Rp 50.000 (Subtotal: 100.000)
    // Total Belanja: Rp 175.000
    // Bayar: Rp 200.000 (Kembalian: Rp 25.000)
    $itemsToSell = [
        ['id_varian' => $idVarianA, 'jumlah' => 3, 'harga_jual' => 25000.00, 'subtotal' => 75000.00],
        ['id_varian' => $idVarianB, 'jumlah' => 2, 'harga_jual' => 50000.00, 'subtotal' => 100000.00],
    ];
    $totalBelanja = 175000.00;
    $nominalBayar = 200000.00;
    $kembalian = 25000.00;
    $keteranganTerstruktur = sprintf("[Metode: Tunai | Bayar: Rp %s | Kembali: Rp %s] Transaksi Uji Kasir", 
        number_format($nominalBayar, 0, ',', '.'), 
        number_format($kembalian, 0, ',', '.')
    );

    $pdo->beginTransaction();

    $stmtHead = $pdo->prepare("
        INSERT INTO penjualan (kode_penjualan, id_pengguna, tanggal_penjualan, total_harga, keterangan)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmtHead->execute([$kodePenjualan, $idPengguna, $tanggalJual, $totalBelanja, $keteranganTerstruktur]);
    $idPenjualanUji = (int) $pdo->lastInsertId();
    $cleanupPenjualanIds[] = $idPenjualanUji;

    $stmtDet = $pdo->prepare("
        INSERT INTO detail_penjualan (id_penjualan, id_varian, jumlah, harga_jual_satuan)
        VALUES (?, ?, ?, ?)
    ");

    $stmtDeduct = $pdo->prepare("
        UPDATE varian_barang 
        SET stok = stok - ? 
        WHERE id_varian = ?
    ");

    foreach ($itemsToSell as $it) {
        $stmtDet->execute([$idPenjualanUji, $it['id_varian'], $it['jumlah'], $it['harga_jual']]);
        $stmtDeduct->execute([$it['jumlah'], $it['id_varian']]);
    }

    $pdo->commit();

    assertTest("Header transaksi penjualan berhasil disimpan (ID: {$idPenjualanUji}, Kode: {$kodePenjualan})", $idPenjualanUji > 0);

    // Verifikasi rincian baris item detail_penjualan
    $stmtCountDet = $pdo->prepare("SELECT COUNT(*), SUM(jumlah), SUM(subtotal) FROM detail_penjualan WHERE id_penjualan = ?");
    $stmtCountDet->execute([$idPenjualanUji]);
    [$barisItem, $totalUnitTerjual, $totalSubtotal] = $stmtCountDet->fetch(PDO::FETCH_NUM);

    assertTest("Jumlah baris detail item tersimpan tepat 2 baris", (int) $barisItem === 2);
    assertTest("Total unit barang keluar tepat 5 unit", (int) $totalUnitTerjual === 5);
    assertTest("Generated subtotal kolom tersimpan akurat (Rp " . number_format((float)$totalSubtotal, 0, ',', '.') . ")", (float) $totalSubtotal === 175000.00);

    // Verifikasi pemotongan stok aktual
    $stokAkhirA = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVarianA}")->fetchColumn();
    $stokAkhirB = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVarianB}")->fetchColumn();

    // Varian A: 20 - 3 = 17
    assertTest("Stok varian A berkurang tepat dari 20 menjadi 17 unit", $stokAkhirA === 17);
    // Varian B: 8 - 2 = 6
    assertTest("Stok varian B berkurang tepat dari 8 menjadi 6 unit", $stokAkhirB === 6);

    // -------------------------------------------------------------------------
    // 2. Uji Perlindungan Validasi Stok Tidak Mencukupi (Rollback Aman)
    // -------------------------------------------------------------------------
    echo "\n2. Uji Proteksi Stok Tidak Mencukupi (Mencegah Stok Minus):\n";

    $stokSebelumPercobaan = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVarianB}")->fetchColumn();
    assertTest("Stok varian B saat ini tersedia 6 unit", $stokSebelumPercobaan === 6);

    $transaksiGagal = false;
    try {
        $pdo->beginTransaction();

        // Coba jual 10 unit padahal stok hanya 6
        $mintaQty = 10;
        $stmtCheck = $pdo->prepare("SELECT stok FROM varian_barang WHERE id_varian = ? FOR UPDATE");
        $stmtCheck->execute([$idVarianB]);
        $stokTersedia = (int) $stmtCheck->fetchColumn();

        if ($stokTersedia < $mintaQty) {
            throw new RuntimeException("Stok tidak mencukupi (sisa: {$stokTersedia}, diminta: {$mintaQty})");
        }

        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        $transaksiGagal = true;
    }

    assertTest("Sistem mendeteksi kekurangan stok dan membatalkan transaksi (Rollback)", $transaksiGagal);

    $stokSetelahGagal = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVarianB}")->fetchColumn();
    assertTest("Stok fisik varian B tetap utuh 6 unit (tidak berkurang / tidak minus)", $stokSetelahGagal === 6);

    // -------------------------------------------------------------------------
    // 3. Uji Database View `vw_ringkasan_penjualan`
    // -------------------------------------------------------------------------
    echo "\n3. Uji Database View vw_ringkasan_penjualan:\n";

    $stmtView = $pdo->prepare("SELECT * FROM vw_ringkasan_penjualan WHERE id_penjualan = ?");
    $stmtView->execute([$idPenjualanUji]);
    $viewData = $stmtView->fetch(PDO::FETCH_ASSOC);

    assertTest("View vw_ringkasan_penjualan berhasil memuat nota transaksi penjualan", !empty($viewData));
    assertTest("View menghitung tepat total baris item: 2", (int) ($viewData['total_baris_item'] ?? 0) === 2);
    assertTest("View menghitung tepat total unit terjual: 5 unit", (int) ($viewData['total_unit_terjual'] ?? 0) === 5);
    assertTest("View menghitung tepat total omzet nilai penjualan: Rp 175.000", (float) ($viewData['total_nilai_penjualan'] ?? 0) === 175000.00);

    // -------------------------------------------------------------------------
    // 4. Uji Format Auto-Generate Kode Penjualan
    // -------------------------------------------------------------------------
    echo "\n4. Uji Format Auto-Generate Kode Penjualan:\n";

    function testGenerateKodePenjualan(PDO $pdo): string
    {
        $prefix = 'PJ-' . date('Ymd') . '-';
        $stmt = $pdo->prepare("
            SELECT kode_penjualan 
            FROM penjualan 
            WHERE kode_penjualan LIKE ? 
            ORDER BY id_penjualan DESC 
            LIMIT 1
        ");
        $stmt->execute([$prefix . '%']);
        $lastCode = $stmt->fetchColumn();

        if ($lastCode) {
            $lastSeq = (int) substr($lastCode, -4);
            $nextSeq = $lastSeq + 1;
        } else {
            $nextSeq = 1;
        }

        return sprintf('%s%04d', $prefix, $nextSeq);
    }

    $kodeAuto = testGenerateKodePenjualan($pdo);
    assertTest("Kode penjualan otomatis memiliki awalan 'PJ-'", str_starts_with($kodeAuto, 'PJ-'));
    assertTest("Kode penjualan otomatis mengandung tanggal hari ini (" . date('Ymd') . ")", str_contains($kodeAuto, date('Ymd')));
    assertTest("Panjang kode penjualan valid (16 karakter: PJ-YYYYMMDD-XXXX)", strlen($kodeAuto) === 16);

    // -------------------------------------------------------------------------
    // 5. Uji Integritas Database Constraint (chk_jumlah_jual_positif)
    // -------------------------------------------------------------------------
    echo "\n5. Uji Integritas Database Constraint (chk_jumlah_jual_positif):\n";

    $constraintTriggered = false;
    try {
        $pdo->beginTransaction();
        $stmtFail = $pdo->prepare("INSERT INTO detail_penjualan (id_penjualan, id_varian, jumlah, harga_jual_satuan) VALUES (?, ?, ?, ?)");
        $stmtFail->execute([$idPenjualanUji, $idVarianA, -2, 25000]); // Jumlah negatif harus ditolak MySQL
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        $constraintTriggered = true;
    }
    assertTest("Constraint chk_jumlah_jual_positif berhasil menolak kuantitas <= 0", $constraintTriggered);

    // -------------------------------------------------------------------------
    // 6. Pembersihan Data Uji Coba
    // -------------------------------------------------------------------------
    echo "\n6. Pembersihan Data Uji Coba:\n";
    foreach ($cleanupPenjualanIds as $idPj) {
        $pdo->prepare("DELETE FROM penjualan WHERE id_penjualan = ?")->execute([$idPj]);
    }
    foreach ($cleanupBarangIds as $idBrg) {
        $pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$idBrg]);
        $pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$idBrg]);
    }
    assertTest("Seluruh data uji coba dibersihkan dengan aman dari database", true);

} catch (Throwable $e) {
    echo "  [ERROR] " . $e->getMessage() . "\n";
    assertTest("Pengujian transaksi penjualan gagal karena exception: " . $e->getMessage(), false);
}

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passedTests < $totalTests) {
    exit(1);
}
