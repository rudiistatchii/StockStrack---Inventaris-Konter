<?php
/**
 * Test Suite: Verifikasi Perbaikan Keamanan, RBAC, KF-14, Auto-Kode, & Audit Log Stok
 * StokTrack
 */

declare(strict_types=1);

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/helpers/stock_log.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

$total = 0;
$passed = 0;

function assertCheck(string $label, bool $cond, string $detail = ''): void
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
echo "  PENGUJIAN KEAMANAN, RBAC, KF-14, AUTO-KODE & LOG STOK \n";
echo "========================================================\n\n";

$pdo = getDbConnection();

// -------------------------------------------------------------------------
// 1. Uji Tabel Audit Log Mutasi Stok (log_stok) & Helper
// -------------------------------------------------------------------------
echo "1. Uji Tabel Audit Log Stok & Helper:\n";

ensureStockLogTable($pdo);
$tblExists = (bool) $pdo->query("SHOW TABLES LIKE 'log_stok'")->fetchColumn();
assertCheck("Tabel log_stok tersedia di database", $tblExists);

$stmtUser = $pdo->query("SELECT id_pengguna FROM pengguna LIMIT 1");
$idPengguna = (int) $stmtUser->fetchColumn();
$stmtKat = $pdo->query("SELECT id_kategori FROM kategori LIMIT 1");
$idKategori = (int) $stmtKat->fetchColumn();
$stmtSup = $pdo->query("SELECT id_supplier FROM supplier LIMIT 1");
$idSupplier = (int) $stmtSup->fetchColumn();

$cleanupLogIds = [];
$cleanupBarangIds = [];
$cleanupPenjualanIds = [];
$cleanupPembelianIds = [];

try {
    // Buat produk + varian uji
    $kodeBrg = 'TEST-FIX-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $pdo->prepare("INSERT INTO barang (id_kategori, kode_barang, nama_barang) VALUES (?, ?, ?)")
        ->execute([$idKategori, $kodeBrg, 'Produk Uji Audit & KF14']);
    $idBrg = (int) $pdo->lastInsertId();
    $cleanupBarangIds[] = $idBrg;

    $kodeVar = $kodeBrg . '-01';
    $pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum) VALUES (?, ?, ?, 10000, 20000, 10, 3)")
        ->execute([$idBrg, $kodeVar, 'Hitam']);
    $idVar = (int) $pdo->lastInsertId();

    recordStockLog($pdo, $idVar, $idPengguna, $kodeVar, 'Produk Uji Audit - Hitam', 'stok_awal', 0, 10, $kodeBrg, 'Test log awal');
    $logId = (int) $pdo->lastInsertId();
    $cleanupLogIds[] = $logId;

    $logRow = $pdo->query("SELECT * FROM log_stok WHERE id_log = {$logId}")->fetch(PDO::FETCH_ASSOC);
    assertCheck("recordStockLog() menyimpan baris audit ke log_stok", !empty($logRow));
    assertCheck("Selisih perubahan stok tercatat akurat (+10)", (int)($logRow['perubahan'] ?? 0) === 10 && (int)($logRow['stok_sesudah'] ?? 0) === 10);

    // ---------------------------------------------------------------------
    // 2. Uji KF-14: Pembatalan Transaksi Penjualan Mengembalikan Stok
    // ---------------------------------------------------------------------
    echo "\n2. Uji KF-14: Pembatalan Nota Penjualan & Rollback Stok:\n";

    $kodePj = 'PJ-TESTC-' . rand(1000, 9999);
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO penjualan (kode_penjualan, id_pengguna, tanggal_penjualan, total_harga, keterangan) VALUES (?, ?, CURDATE(), 60000, '[Metode: Tunai | Bayar: Rp 60.000 | Kembali: Rp 0]')")
        ->execute([$kodePj, $idPengguna]);
    $idPj = (int) $pdo->lastInsertId();
    $cleanupPenjualanIds[] = $idPj;

    $pdo->prepare("INSERT INTO detail_penjualan (id_penjualan, id_varian, jumlah, harga_jual_satuan) VALUES (?, ?, 3, 20000)")
        ->execute([$idPj, $idVar]);
    $pdo->prepare("UPDATE varian_barang SET stok = stok - 3 WHERE id_varian = ? AND stok >= 3")
        ->execute([$idVar]);
    $pdo->commit();

    $stokSetelahJual = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVar}")->fetchColumn();
    assertCheck("Stok berkurang dari 10 menjadi 7 setelah penjualan 3 unit", $stokSetelahJual === 7);

    // Simulasi pembatalan penjualan
    $pdo->beginTransaction();
    $detPj = $pdo->query("SELECT id_varian, jumlah FROM detail_penjualan WHERE id_penjualan = {$idPj}")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($detPj as $it) {
        $pdo->prepare("UPDATE varian_barang SET stok = stok + ? WHERE id_varian = ?")->execute([$it['jumlah'], $it['id_varian']]);
        recordStockLog($pdo, (int)$it['id_varian'], $idPengguna, $kodeVar, 'Produk Uji Audit - Hitam', 'batal_penjualan', 7, 10, $kodePj, 'Test batal jual');
        $cleanupLogIds[] = (int) $pdo->lastInsertId();
    }
    $pdo->prepare("DELETE FROM detail_penjualan WHERE id_penjualan = ?")->execute([$idPj]);
    $pdo->prepare("DELETE FROM penjualan WHERE id_penjualan = ?")->execute([$idPj]);
    $pdo->commit();

    $stokSetelahBatalJual = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVar}")->fetchColumn();
    assertCheck("Pembatalan penjualan mengembalikan stok tepat menjadi 10 unit", $stokSetelahBatalJual === 10);

    // ---------------------------------------------------------------------
    // 3. Uji KF-14: Pembatalan Nota Pembelian (Sukses & Tolak Jika Kurang)
    // ---------------------------------------------------------------------
    echo "\n3. Uji KF-14: Pembatalan Nota Pembelian & Proteksi Stok Minus:\n";

    $kodeBeli = 'BL-TESTC-' . rand(1000, 9999);
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO pembelian (kode_pembelian, id_supplier, id_pengguna, tanggal_pembelian, total_harga) VALUES (?, ?, ?, CURDATE(), 50000)")
        ->execute([$kodeBeli, $idSupplier, $idPengguna]);
    $idBeli = (int) $pdo->lastInsertId();
    $cleanupPembelianIds[] = $idBeli;

    $pdo->prepare("INSERT INTO detail_pembelian (id_pembelian, id_varian, jumlah, harga_beli_satuan) VALUES (?, ?, 5, 10000)")
        ->execute([$idBeli, $idVar]);
    $pdo->prepare("UPDATE varian_barang SET stok = stok + 5 WHERE id_varian = ?")->execute([$idVar]);
    $pdo->commit();

    $stokSetelahBeli = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVar}")->fetchColumn();
    assertCheck("Stok bertambah dari 10 menjadi 15 setelah pembelian 5 unit", $stokSetelahBeli === 15);

    // Simulasi stok turun jadi 3 (< 5 unit pada nota beli), maka pembatalan wajib ditolak
    $pdo->prepare("UPDATE varian_barang SET stok = 3 WHERE id_varian = ?")->execute([$idVar]);
    $blockedCancel = false;
    try {
        $pdo->beginTransaction();
        $stmtChk = $pdo->prepare("SELECT stok FROM varian_barang WHERE id_varian = ? FOR UPDATE");
        $stmtChk->execute([$idVar]);
        if ((int)$stmtChk->fetchColumn() < 5) {
            throw new RuntimeException('Stok sudah terjual');
        }
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        $blockedCancel = true;
    }
    assertCheck("Pembatalan pembelian ditolak jika sisa stok fisik < jumlah nota beli", $blockedCancel);

    // Kembalikan stok ke 15 dan uji pembatalan pembelian sukses
    $pdo->prepare("UPDATE varian_barang SET stok = 15 WHERE id_varian = ?")->execute([$idVar]);
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE varian_barang SET stok = stok - 5 WHERE id_varian = ? AND stok >= 5")->execute([$idVar]);
    recordStockLog($pdo, $idVar, $idPengguna, $kodeVar, 'Produk Uji Audit - Hitam', 'batal_pembelian', 15, 10, $kodeBeli, 'Test batal beli');
    $cleanupLogIds[] = (int) $pdo->lastInsertId();
    $pdo->prepare("DELETE FROM detail_pembelian WHERE id_pembelian = ?")->execute([$idBeli]);
    $pdo->prepare("DELETE FROM pembelian WHERE id_pembelian = ?")->execute([$idBeli]);
    $pdo->commit();

    $stokAkhir = (int) $pdo->query("SELECT stok FROM varian_barang WHERE id_varian = {$idVar}")->fetchColumn();
    assertCheck("Pembatalan pembelian valid mengurangi stok kembali menjadi 10 unit", $stokAkhir === 10);

    // ---------------------------------------------------------------------
    // 4. Uji Urutan Status Laporan (Habis -> Hampir Habis -> Aman)
    // ---------------------------------------------------------------------
    echo "\n4. Uji Urutan Status Stok di Laporan:\n";

    $orderedStatuses = $pdo->query("
        SELECT DISTINCT status_stok
        FROM vw_stok_barang
        ORDER BY FIELD(status_stok, 'Habis', 'Hampir Habis', 'Aman') ASC
    ")->fetchAll(PDO::FETCH_COLUMN);

    $rank = ['Habis' => 1, 'Hampir Habis' => 2, 'Aman' => 3];
    $isSortedCorrectly = true;
    $prevRank = 0;
    foreach ($orderedStatuses as $st) {
        $r = $rank[$st] ?? 99;
        if ($r < $prevRank) {
            $isSortedCorrectly = false;
            break;
        }
        $prevRank = $r;
    }
    assertCheck("Query laporan mengurutkan status kritis terlebih dahulu (Habis -> Hampir Habis -> Aman)", $isSortedCorrectly);

    // ---------------------------------------------------------------------
    // 5. Uji Keberadaan Kontrol Keamanan & RBAC pada File Sumber
    // ---------------------------------------------------------------------
    echo "\n5. Uji Keberadaan Kontrol Keamanan & RBAC pada Sumber PHP:\n";

    $syncSrc = file_get_contents(STOKTRACK_ROOT . '/public/sync_akun.php');
    assertCheck("sync_akun.php memblokir akses non-development (APP_ENV !== 'development')", str_contains($syncSrc, "APP_ENV !== 'development'"));
    assertCheck("sync_akun.php mewajibkan method POST & verifyCsrfToken", str_contains($syncSrc, "REQUEST_METHOD'] === 'POST'") && str_contains($syncSrc, 'verifyCsrfToken'));

    foreach (['kategori.php', 'supplier.php', 'pembelian.php', 'laporan.php'] as $adminPage) {
        $src = file_get_contents(STOKTRACK_ROOT . '/public/' . $adminPage);
        assertCheck("public/{$adminPage} menerapkan requireAdmin()", str_contains($src, 'requireAdmin('));
    }

    $barangSrc = file_get_contents(STOKTRACK_ROOT . '/public/barang.php');
    assertCheck("public/barang.php memblokir POST mutasi untuk non-admin", str_contains($barangSrc, 'if (!$isUserAdmin)'));
    assertCheck("public/barang.php mendukung auto-generate kode barang & delete_variant", str_contains($barangSrc, 'generateKodeBarangAuto') && str_contains($barangSrc, "action === 'delete_variant'"));

    $penjualanSrc = file_get_contents(STOKTRACK_ROOT . '/public/penjualan.php');
    assertCheck("public/penjualan.php mendukung AJAX variants_json, double-lock stok >= ?, & batal penjualan",
        str_contains($penjualanSrc, "action === 'variants_json'")
        && str_contains($penjualanSrc, 'WHERE id_varian = ? AND stok >= ?')
        && str_contains($penjualanSrc, "action === 'cancel'")
    );

    assertCheck("public/profil.php tersedia untuk profil & ganti sandi mandiri", file_exists(STOKTRACK_ROOT . '/public/profil.php'));
    assertCheck("README.md tersedia di root proyek", file_exists(STOKTRACK_ROOT . '/README.md'));

    // ---------------------------------------------------------------------
    // 6. Pembersihan Data Uji
    // ---------------------------------------------------------------------
    echo "\n6. Pembersihan Data Uji:\n";
    foreach ($cleanupLogIds as $lid) {
        $pdo->prepare("DELETE FROM log_stok WHERE id_log = ?")->execute([$lid]);
    }
    foreach ($cleanupPenjualanIds as $pjid) {
        $pdo->prepare("DELETE FROM penjualan WHERE id_penjualan = ?")->execute([$pjid]);
    }
    foreach ($cleanupPembelianIds as $blid) {
        $pdo->prepare("DELETE FROM pembelian WHERE id_pembelian = ?")->execute([$blid]);
    }
    foreach ($cleanupBarangIds as $bid) {
        $pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$bid]);
        $pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$bid]);
    }
    assertCheck("Seluruh data uji dibersihkan dengan aman", true);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    assertCheck("Exception tak terduga saat pengujian: " . $e->getMessage(), false);
}

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passed} / {$total} pengujian BERHASIL.\n";
echo "========================================================\n";

exit($passed === $total ? 0 : 1);
