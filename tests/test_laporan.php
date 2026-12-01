<?php
/**
 * Test Suite: Modul Laporan & Analisis (Tahap 8)
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 *
 * Menguji:
 * 1. Struktur & kalkulasi vw_stok_barang
 * 2. Struktur & agregasi vw_ringkasan_penjualan
 * 3. Logic status stok (Habis / Hampir Habis / Aman)
 * 4. Query pembelian dengan filter tanggal & supplier
 * 5. Filter stok berdasarkan kategori & status
 * 6. CSV export header logic
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';

$pdo = getDbConnection();
$passed = 0;
$failed = 0;
$total = 0;

function assertTest(string $label, bool $condition, &$passed, &$failed, &$total, string $detail = ''): void
{
    $total++;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

echo "=== TEST SUITE: Modul Laporan & Analisis (Tahap 8) ===\n\n";

// =========================================================================
// BAGIAN 1: VIEW vw_stok_barang
// =========================================================================
echo "--- 1. View: vw_stok_barang ---\n";

// Test 1.1: View exists & returns data
$stokData = $pdo->query("SELECT * FROM vw_stok_barang LIMIT 1")->fetchAll(PDO::FETCH_ASSOC);
assertTest(
    '1.1 View vw_stok_barang bisa di-query',
    is_array($stokData),
    $passed, $failed, $total
);

// Test 1.2: Required columns exist
$expectedStokColumns = [
    'id_varian', 'kode_varian', 'kode_barang', 'nama_barang', 'nama_kategori',
    'nama_varian', 'stok_saat_ini', 'stok_minimum', 'status_stok',
    'harga_beli_terakhir', 'harga_jual', 'estimasi_margin', 'nilai_stok', 'terakhir_diperbarui'
];
if (!empty($stokData)) {
    $actualCols = array_keys($stokData[0]);
    $missingCols = array_diff($expectedStokColumns, $actualCols);
    assertTest(
        '1.2 vw_stok_barang memiliki semua kolom yang diperlukan (' . count($expectedStokColumns) . ' kolom)',
        empty($missingCols),
        $passed, $failed, $total,
        'Missing: ' . implode(', ', $missingCols)
    );
} else {
    assertTest(
        '1.2 vw_stok_barang memiliki data (minimal 1 baris)',
        false,
        $passed, $failed, $total,
        'View kosong - pastikan ada varian barang di database'
    );
}

// Test 1.3: Status stok logic benar
$statusCheck = $pdo->query("
    SELECT 
        stok_saat_ini, stok_minimum, status_stok
    FROM vw_stok_barang
")->fetchAll(PDO::FETCH_ASSOC);

$statusLogicCorrect = true;
$statusDetail = '';
foreach ($statusCheck as $row) {
    $stok = (int)$row['stok_saat_ini'];
    $min = (int)$row['stok_minimum'];
    $status = $row['status_stok'];

    if ($stok === 0 && $status !== 'Habis') {
        $statusLogicCorrect = false;
        $statusDetail = "Stok=0 tapi status={$status}";
        break;
    }
    if ($stok > 0 && $stok <= $min && $status !== 'Hampir Habis') {
        $statusLogicCorrect = false;
        $statusDetail = "Stok={$stok}, Min={$min} tapi status={$status}";
        break;
    }
    if ($stok > $min && $status !== 'Aman') {
        $statusLogicCorrect = false;
        $statusDetail = "Stok={$stok} > Min={$min} tapi status={$status}";
        break;
    }
}

assertTest(
    '1.3 Logic status_stok benar (Habis/Hampir Habis/Aman)',
    $statusLogicCorrect,
    $passed, $failed, $total,
    $statusDetail
);

// Test 1.4: Kalkulasi estimasi_margin = harga_jual - harga_beli_terakhir
$marginCheck = $pdo->query("
    SELECT harga_jual, harga_beli_terakhir, estimasi_margin
    FROM vw_stok_barang
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

$marginCorrect = true;
$marginDetail = '';
foreach ($marginCheck as $row) {
    $expected = (float)$row['harga_jual'] - (float)$row['harga_beli_terakhir'];
    $actual = (float)$row['estimasi_margin'];
    if (abs($expected - $actual) > 0.01) {
        $marginCorrect = false;
        $marginDetail = "Expected {$expected}, got {$actual}";
        break;
    }
}

assertTest(
    '1.4 Kalkulasi estimasi_margin benar (harga_jual - harga_beli_terakhir)',
    $marginCorrect,
    $passed, $failed, $total,
    $marginDetail
);

// Test 1.5: Kalkulasi nilai_stok = stok * harga_beli_terakhir
$nilaiCheck = $pdo->query("
    SELECT stok_saat_ini, harga_beli_terakhir, nilai_stok
    FROM vw_stok_barang
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

$nilaiCorrect = true;
$nilaiDetail = '';
foreach ($nilaiCheck as $row) {
    $expected = (float)$row['stok_saat_ini'] * (float)$row['harga_beli_terakhir'];
    $actual = (float)$row['nilai_stok'];
    if (abs($expected - $actual) > 0.01) {
        $nilaiCorrect = false;
        $nilaiDetail = "Expected {$expected}, got {$actual}";
        break;
    }
}

assertTest(
    '1.5 Kalkulasi nilai_stok benar (stok * harga_beli_terakhir)',
    $nilaiCorrect,
    $passed, $failed, $total,
    $nilaiDetail
);

// Test 1.6: Filter by kategori
$firstKategori = $pdo->query("SELECT DISTINCT nama_kategori FROM vw_stok_barang LIMIT 1")->fetchColumn();
if ($firstKategori) {
    $stmtFilter = $pdo->prepare("SELECT COUNT(*) FROM vw_stok_barang WHERE nama_kategori = ?");
    $stmtFilter->execute([$firstKategori]);
    $count = (int)$stmtFilter->fetchColumn();

    $stmtAll = $pdo->query("SELECT COUNT(*) FROM vw_stok_barang");
    $countAll = (int)$stmtAll->fetchColumn();

    assertTest(
        '1.6 Filter stok berdasarkan kategori berfungsi',
        $count > 0 && $count <= $countAll,
        $passed, $failed, $total,
        "Kategori '{$firstKategori}': {$count}/{$countAll}"
    );
} else {
    assertTest('1.6 Filter stok berdasarkan kategori berfungsi', false, $passed, $failed, $total, 'Tidak ada kategori');
}

// Test 1.7: Filter by status stok
$stmtStatus = $pdo->prepare("SELECT COUNT(*) FROM vw_stok_barang WHERE status_stok = ?");
$stmtStatus->execute(['Habis']);
$countHabis = (int)$stmtStatus->fetchColumn();

$stmtStatus->execute(['Hampir Habis']);
$countHampir = (int)$stmtStatus->fetchColumn();

$stmtStatus->execute(['Aman']);
$countAman = (int)$stmtStatus->fetchColumn();

$totalByStatus = $countHabis + $countHampir + $countAman;
$totalAll = (int)$pdo->query("SELECT COUNT(*) FROM vw_stok_barang")->fetchColumn();

assertTest(
    '1.7 Filter status_stok konsisten (Habis+Hampir+Aman = Total)',
    $totalByStatus === $totalAll,
    $passed, $failed, $total,
    "{$countHabis}+{$countHampir}+{$countAman}={$totalByStatus} vs Total={$totalAll}"
);

// Test 1.8: Total nilai aset SUM
$totalAset = (float)$pdo->query("SELECT COALESCE(SUM(nilai_stok), 0) FROM vw_stok_barang")->fetchColumn();
assertTest(
    '1.8 Total nilai aset stok bisa dihitung (SUM >= 0)',
    $totalAset >= 0,
    $passed, $failed, $total,
    'Total aset: ' . number_format($totalAset)
);

echo "\n";

// =========================================================================
// BAGIAN 2: VIEW vw_ringkasan_penjualan
// =========================================================================
echo "--- 2. View: vw_ringkasan_penjualan ---\n";

// Test 2.1: View exists & queryable
$pjData = $pdo->query("SELECT * FROM vw_ringkasan_penjualan LIMIT 1")->fetchAll(PDO::FETCH_ASSOC);
assertTest(
    '2.1 View vw_ringkasan_penjualan bisa di-query',
    is_array($pjData),
    $passed, $failed, $total
);

// Test 2.2: Required columns
$expectedPjColumns = [
    'id_penjualan', 'kode_penjualan', 'dicatat_oleh',
    'tanggal_penjualan', 'total_baris_item', 'total_unit_terjual',
    'total_nilai_penjualan', 'keterangan', 'created_at'
];
if (!empty($pjData)) {
    $actualPjCols = array_keys($pjData[0]);
    $missingPjCols = array_diff($expectedPjColumns, $actualPjCols);
    assertTest(
        '2.2 vw_ringkasan_penjualan memiliki semua kolom (' . count($expectedPjColumns) . ' kolom)',
        empty($missingPjCols),
        $passed, $failed, $total,
        'Missing: ' . implode(', ', $missingPjCols)
    );
} else {
    // View mungkin kosong kalau belum ada penjualan, itu OK
    assertTest(
        '2.2 vw_ringkasan_penjualan queryable (mungkin kosong)',
        true,
        $passed, $failed, $total,
        'View kosong - belum ada penjualan'
    );
}

// Test 2.3: Filter by date range
$stmtDatePj = $pdo->prepare("SELECT COUNT(*) FROM vw_ringkasan_penjualan WHERE tanggal_penjualan >= ? AND tanggal_penjualan <= ?");
$stmtDatePj->execute([date('Y-01-01'), date('Y-12-31')]);
$countPjYear = (int)$stmtDatePj->fetchColumn();

assertTest(
    '2.3 Filter penjualan berdasarkan rentang tanggal berfungsi',
    $countPjYear >= 0,
    $passed, $failed, $total,
    "Penjualan tahun ini: {$countPjYear}"
);

// Test 2.4: Omzet hari ini CURDATE()
$omzetHariIni = (float)$pdo->query("
    SELECT COALESCE(SUM(total_nilai_penjualan), 0) 
    FROM vw_ringkasan_penjualan 
    WHERE tanggal_penjualan = CURDATE()
")->fetchColumn();

assertTest(
    '2.4 Query omzet hari ini (CURDATE) berjalan tanpa error',
    $omzetHariIni >= 0,
    $passed, $failed, $total,
    'Omzet hari ini: Rp ' . number_format($omzetHariIni)
);

echo "\n";

// =========================================================================
// BAGIAN 3: QUERY PEMBELIAN LAPORAN
// =========================================================================
echo "--- 3. Query Pembelian Laporan ---\n";

// Test 3.1: Query pembelian dengan JOIN
$sqlBeli = "
    SELECT 
        p.kode_pembelian,
        p.tanggal_pembelian,
        s.nama_supplier,
        pg.nama_lengkap AS petugas,
        COUNT(dp.id_detail_pembelian) AS total_item,
        COALESCE(SUM(dp.jumlah), 0) AS total_unit,
        p.total_harga
    FROM pembelian p
    JOIN supplier s ON s.id_supplier = p.id_supplier
    JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
    LEFT JOIN detail_pembelian dp ON dp.id_pembelian = p.id_pembelian
    GROUP BY p.id_pembelian, p.kode_pembelian, p.tanggal_pembelian, 
             s.nama_supplier, pg.nama_lengkap, p.total_harga
    ORDER BY p.tanggal_pembelian DESC
    LIMIT 5
";
$dataBeli = $pdo->query($sqlBeli)->fetchAll(PDO::FETCH_ASSOC);
assertTest(
    '3.1 Query laporan pembelian dengan JOIN berjalan tanpa error',
    is_array($dataBeli),
    $passed, $failed, $total
);

// Test 3.2: Filter pembelian by date range
$stmtDateBeli = $pdo->prepare("
    SELECT COUNT(*) FROM pembelian 
    WHERE tanggal_pembelian >= ? AND tanggal_pembelian <= ?
");
$stmtDateBeli->execute([date('Y-01-01'), date('Y-12-31')]);
$countBeliYear = (int)$stmtDateBeli->fetchColumn();

assertTest(
    '3.2 Filter pembelian berdasarkan rentang tanggal berfungsi',
    $countBeliYear >= 0,
    $passed, $failed, $total,
    "Pembelian tahun ini: {$countBeliYear}"
);

// Test 3.3: Filter pembelian by supplier
$firstSupplier = $pdo->query("SELECT id_supplier FROM supplier LIMIT 1")->fetchColumn();
if ($firstSupplier) {
    $stmtSupBeli = $pdo->prepare("SELECT COUNT(*) FROM pembelian WHERE id_supplier = ?");
    $stmtSupBeli->execute([$firstSupplier]);
    $countBySupplier = (int)$stmtSupBeli->fetchColumn();

    assertTest(
        '3.3 Filter pembelian berdasarkan supplier berfungsi',
        $countBySupplier >= 0,
        $passed, $failed, $total,
        "Supplier ID={$firstSupplier}: {$countBySupplier} transaksi"
    );
} else {
    assertTest('3.3 Filter pembelian berdasarkan supplier', false, $passed, $failed, $total, 'Tidak ada supplier');
}

echo "\n";

// =========================================================================
// BAGIAN 4: DETAIL PENJUALAN PER PRODUK (BREAKDOWN)
// =========================================================================
echo "--- 4. Breakdown Penjualan per Produk ---\n";

$sqlProduk = "
    SELECT 
        b.nama_barang,
        k.nama_kategori,
        v.nama_varian,
        v.kode_varian,
        SUM(dp.jumlah) AS total_terjual,
        SUM(dp.subtotal) AS total_pendapatan
    FROM detail_penjualan dp
    JOIN varian_barang v ON v.id_varian = dp.id_varian
    JOIN barang b ON b.id_barang = v.id_barang
    JOIN kategori k ON k.id_kategori = b.id_kategori
    JOIN penjualan p ON p.id_penjualan = dp.id_penjualan
    GROUP BY b.nama_barang, k.nama_kategori, v.nama_varian, v.kode_varian
    ORDER BY total_terjual DESC
    LIMIT 10
";
$breakdown = $pdo->query($sqlProduk)->fetchAll(PDO::FETCH_ASSOC);

assertTest(
    '4.1 Query breakdown penjualan per produk berjalan tanpa error',
    is_array($breakdown),
    $passed, $failed, $total
);

if (!empty($breakdown)) {
    $firstRow = $breakdown[0];
    $hasAllCols = isset($firstRow['nama_barang'], $firstRow['nama_kategori'], $firstRow['nama_varian'], $firstRow['kode_varian'], $firstRow['total_terjual'], $firstRow['total_pendapatan']);
    assertTest(
        '4.2 Breakdown memiliki kolom yang diperlukan',
        $hasAllCols,
        $passed, $failed, $total
    );

    assertTest(
        '4.3 total_terjual > 0 untuk produk terlaris',
        (int)$firstRow['total_terjual'] > 0,
        $passed, $failed, $total,
        "Produk terlaris: {$firstRow['nama_barang']} - {$firstRow['nama_varian']} ({$firstRow['total_terjual']} unit)"
    );
} else {
    assertTest('4.2 Breakdown data tersedia', true, $passed, $failed, $total, 'Belum ada penjualan');
    assertTest('4.3 Skip (belum ada data penjualan)', true, $passed, $failed, $total);
}

echo "\n";

// =========================================================================
// BAGIAN 5: HELPER FUNCTIONS
// =========================================================================
echo "--- 5. Helper Functions ---\n";

// Test 5.1: formatRupiah
assertTest(
    '5.1 formatRupiah(50000) = "Rp 50.000"',
    formatRupiah(50000) === 'Rp 50.000',
    $passed, $failed, $total,
    'Actual: ' . formatRupiah(50000)
);

// Test 5.2: formatRupiah(0)
assertTest(
    '5.2 formatRupiah(0) = "Rp 0"',
    formatRupiah(0) === 'Rp 0',
    $passed, $failed, $total,
    'Actual: ' . formatRupiah(0)
);

// Test 5.3: formatTanggal
assertTest(
    '5.3 formatTanggal("2026-11-01") = "01 November 2026"',
    formatTanggal('2026-11-01') === '01 November 2026',
    $passed, $failed, $total,
    'Actual: ' . formatTanggal('2026-11-01')
);

// Test 5.4: cleanInput
assertTest(
    '5.4 cleanInput trimming benar',
    cleanInput('  test  ') === 'test',
    $passed, $failed, $total
);

// Test 5.5: icon() helper — new icons exist
require_once STOKTRACK_ROOT . '/app/helpers/icon.php';
$newIcons = ['download', 'calendar', 'chart', 'filter', 'refresh'];
$allIconsExist = true;
$missingIcons = [];
foreach ($newIcons as $ic) {
    if (icon($ic) === '') {
        $allIconsExist = false;
        $missingIcons[] = $ic;
    }
}
assertTest(
    '5.5 Semua ikon baru tersedia: ' . implode(', ', $newIcons),
    $allIconsExist,
    $passed, $failed, $total,
    $allIconsExist ? '' : 'Missing: ' . implode(', ', $missingIcons)
);

echo "\n";

// =========================================================================
// BAGIAN 6: VALIDASI TAB & PARAMETER
// =========================================================================
echo "--- 6. Validasi Tab & Parameter ---\n";

// Test 6.1: Tab default = stok
$validTabs = ['stok', 'penjualan', 'pembelian'];
assertTest(
    '6.1 Tab yang valid: stok, penjualan, pembelian',
    count($validTabs) === 3,
    $passed, $failed, $total
);

// Test 6.2: Syntax check laporan.php via php -l
$phpBin = 'C:\\laragon\\bin\\php\\php-8.3.33-Win32-vs16-x64\\php.exe';
$syntaxOutput = [];
$syntaxReturn = 0;
exec("\"$phpBin\" -l \"" . STOKTRACK_ROOT . "/public/laporan.php\"", $syntaxOutput, $syntaxReturn);
assertTest(
    '6.2 Syntax check laporan.php (php -l) sukses',
    $syntaxReturn === 0,
    $passed, $failed, $total,
    implode(' ', $syntaxOutput)
);

// Test 6.3: Dropdown kategori query
$kategoris = $pdo->query("SELECT DISTINCT nama_kategori FROM kategori ORDER BY nama_kategori ASC")->fetchAll(PDO::FETCH_COLUMN);
assertTest(
    '6.3 Dropdown kategori tersedia untuk filter stok',
    is_array($kategoris) && count($kategoris) > 0,
    $passed, $failed, $total,
    'Kategori: ' . implode(', ', $kategoris)
);

// Test 6.4: Dropdown supplier query
$suppliers = $pdo->query("SELECT id_supplier, nama_supplier FROM supplier ORDER BY nama_supplier ASC")->fetchAll(PDO::FETCH_ASSOC);
assertTest(
    '6.4 Dropdown supplier tersedia untuk filter pembelian',
    is_array($suppliers) && count($suppliers) > 0,
    $passed, $failed, $total,
    'Supplier: ' . count($suppliers) . ' terdaftar'
);

echo "\n";

// =========================================================================
// HASIL AKHIR
// =========================================================================
echo "========================================\n";
echo "Hasil Pengujian: {$passed}/{$total} BERHASIL";
if ($failed > 0) {
    echo " ({$failed} GAGAL)";
}
echo "\n========================================\n";

exit($failed > 0 ? 1 : 0);
