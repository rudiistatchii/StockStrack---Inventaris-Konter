<?php
/**
 * Test Suite: Verifikasi Fitur Lanjutan DBMS (UAS SIF625202)
 * Menguji:
 * 1. Keberadaan & hasil 3 Views (vw_stok_barang, vw_ringkasan_penjualan, vw_ringkasan_pembelian)
 * 2. Stored Functions (fn_status_stok, fn_hitung_margin_persen)
 * 3. Stored Procedures (sp_rekap_kategori_penjualan, sp_barang_perlu_restok)
 * 4. Triggers (trg_before_detail_penjualan_cek_stok, trg_after_update_harga_varian)
 * 5. Populasi Data Seeding (>= 15 baris pada tabel utama)
 */

declare(strict_types=1);

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';

$pdo = getDbConnection();
$total = 0;
$passed = 0;

function assertDbFeature(string $label, bool $cond, string $detail = ''): void
{
    global $total, $passed;
    $total++;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        echo "  [FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

echo "========================================================\n";
echo "  PENGUJIAN FITUR LANJUTAN DBMS & DATA SEEDING (STOKTRACK)\n";
echo "========================================================\n\n";

try {
    // 1. Uji 3 Database Views
    echo "1. Uji Views:\n";
    foreach (['vw_stok_barang', 'vw_ringkasan_penjualan', 'vw_ringkasan_pembelian'] as $vName) {
        $rows = $pdo->query("SELECT * FROM {$vName} LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        assertDbFeature("View {$vName} dapat di-query", is_array($rows));
    }

    // 2. Uji Stored Functions
    echo "\n2. Uji Stored Functions:\n";
    $fnHabis = $pdo->query("SELECT fn_status_stok(0, 5)")->fetchColumn();
    $fnMenipis = $pdo->query("SELECT fn_status_stok(3, 5)")->fetchColumn();
    $fnAman = $pdo->query("SELECT fn_status_stok(20, 5)")->fetchColumn();
    assertDbFeature("fn_status_stok mengembalikan Habis / Hampir Habis / Aman dengan akurat",
        $fnHabis === 'Habis' && $fnMenipis === 'Hampir Habis' && $fnAman === 'Aman'
    );

    $fnMargin = (float) $pdo->query("SELECT fn_hitung_margin_persen(10000, 15000)")->fetchColumn();
    assertDbFeature("fn_hitung_margin_persen(10000, 15000) == 50.00%", abs($fnMargin - 50.0) < 0.01);

    // 3. Uji Stored Procedures
    echo "\n3. Uji Stored Procedures:\n";
    $stmtSp1 = $pdo->prepare("CALL sp_rekap_kategori_penjualan(?, ?)");
    $stmtSp1->execute([null, null]);
    $rekapKat = $stmtSp1->fetchAll(PDO::FETCH_ASSOC);
    $stmtSp1->closeCursor();
    assertDbFeature("CALL sp_rekap_kategori_penjualan(NULL, NULL) berhasil mengembalikan agregasi", is_array($rekapKat) && count($rekapKat) > 0);

    $stmtSp2 = $pdo->prepare("CALL sp_barang_perlu_restok(?)");
    $stmtSp2->execute([0]);
    $restokList = $stmtSp2->fetchAll(PDO::FETCH_ASSOC);
    $stmtSp2->closeCursor();
    assertDbFeature("CALL sp_barang_perlu_restok(0) berhasil mengembalikan varian stok menipis/habis", is_array($restokList) && count($restokList) > 0);

    // 4. Uji Trigger Audit Harga & Validasi Stok Penjualan
    echo "\n4. Uji Triggers:\n";
    $idKat = (int) $pdo->query("SELECT id_kategori FROM kategori LIMIT 1")->fetchColumn();
    $idUser = (int) $pdo->query("SELECT id_pengguna FROM pengguna LIMIT 1")->fetchColumn();

    $kodeBrg = 'TEST-TRG-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori) VALUES (?, 'Produk Uji Trigger', ?)")->execute([$kodeBrg, $idKat]);
    $idBrg = (int) $pdo->lastInsertId();

    $kodeVar = $kodeBrg . '-01';
    $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum) VALUES (?, ?, 'Hitam', 10000, 20000, 5, 2)")
        ->execute([$idBrg, $kodeVar]);
    $idVar = (int) $pdo->lastInsertId();

    // Update harga -> harus memicu trg_after_update_harga_varian
    $pdo->prepare("UPDATE varian_barang SET harga_jual = 25000 WHERE id_varian = ?")->execute([$idVar]);
    $chkLogHarga = $pdo->prepare("SELECT COUNT(*) FROM log_harga WHERE id_varian = ? AND harga_jual_lama = 20000 AND harga_jual_baru = 25000");
    $chkLogHarga->execute([$idVar]);
    assertDbFeature("Trigger trg_after_update_harga_varian otomatis mencatat perubahan harga ke log_harga", (int) $chkLogHarga->fetchColumn() === 1);

    // Jual melebihi stok -> harus ditolak trg_before_detail_penjualan_cek_stok
    $kodePj = 'PJ-TRG-' . rand(1000, 9999);
    $pdo->prepare("INSERT INTO penjualan (kode_penjualan, id_pengguna, tanggal_penjualan, total_harga) VALUES (?, ?, CURDATE(), 250000)")->execute([$kodePj, $idUser]);
    $idPj = (int) $pdo->lastInsertId();

    $triggerBlocked = false;
    try {
        $pdo->prepare("INSERT INTO detail_penjualan (id_penjualan, id_varian, jumlah, harga_jual_satuan) VALUES (?, ?, 99, 25000)")
            ->execute([$idPj, $idVar]);
    } catch (Throwable $e) {
        $triggerBlocked = str_contains($e->getMessage(), 'Stok varian tidak mencukupi');
    }
    assertDbFeature("Trigger trg_before_detail_penjualan_cek_stok menolak penjualan melebihi stok", $triggerBlocked);

    // Cleanup data uji
    $pdo->prepare("DELETE FROM penjualan WHERE id_penjualan = ?")->execute([$idPj]);
    $pdo->prepare("DELETE FROM log_harga WHERE id_varian = ?")->execute([$idVar]);
    $pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$idBrg]);
    $pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$idBrg]);

    // 5. Uji Jumlah Minimal Data Seeding (15-20 baris)
    echo "\n5. Uji Populasi Data Seeding:\n";
    foreach (['pengguna', 'kategori', 'supplier', 'barang', 'varian_barang', 'pembelian', 'detail_pembelian', 'penjualan', 'detail_penjualan', 'log_stok', 'log_harga'] as $tbl) {
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
        assertDbFeature("Tabel {$tbl} terisi minimal 15 baris (aktual: {$cnt})", $cnt >= 15);
    }

} catch (Throwable $e) {
    assertDbFeature("Exception tak terduga: " . $e->getMessage(), false);
}

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passed} / {$total} pengujian BERHASIL.\n";
echo "========================================================\n";
exit($passed === $total ? 0 : 1);
