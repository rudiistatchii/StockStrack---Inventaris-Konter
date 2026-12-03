<?php
/**
 * Modul Laporan & Analisis
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 *
 * Tahap 8:
 * - Laporan Stok Inventaris (query vw_stok_barang)
 * - Laporan Penjualan & Rekap Omzet (query vw_ringkasan_penjualan + detail)
 * - Laporan Pembelian / Barang Masuk (query pembelian + detail)
 * - Filter berdasarkan tanggal, kategori, status stok, supplier
 * - Export CSV & Print-friendly layout
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/helpers/stock_log.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Wajib Login & Peran Manajerial (Admin / Pemilik Toko)
requireAuth('login.php');
requireAdmin('penjualan.php');

$currentUser = getCurrentUser();
$pdo = getDbConnection();
ensureStockLogTable($pdo);

// =========================================================================
// PARAMETER TAB & FILTER
// =========================================================================
$activeTab = cleanInput($_GET['tab'] ?? 'stok');
if (!in_array($activeTab, ['stok', 'penjualan', 'pembelian', 'mutasi'], true)) {
    $activeTab = 'stok';
}

$filterKategori    = cleanInput($_GET['kategori'] ?? '');
$filterStatusStok  = cleanInput($_GET['status_stok'] ?? '');
$filterTglMulai    = cleanInput($_GET['tgl_mulai'] ?? '');
$filterTglSelesai  = cleanInput($_GET['tgl_selesai'] ?? '');
$filterSupplier    = (int) ($_GET['id_supplier'] ?? 0);
$filterJenisMutasi = cleanInput($_GET['jenis_mutasi'] ?? '');
$filterCariMutasi  = cleanInput($_GET['q'] ?? '');
$exportCsv         = ($_GET['export'] ?? '') === 'csv';

// =========================================================================
// TAB 1: LAPORAN STOK INVENTARIS
// =========================================================================
$dataStok = [];
$summaryStok = ['total_varian' => 0, 'total_unit' => 0, 'total_aset' => 0, 'habis' => 0, 'hampir_habis' => 0, 'aman' => 0];

if ($activeTab === 'stok') {
    $sqlStok = "SELECT * FROM vw_stok_barang WHERE 1=1";
    $paramsStok = [];

    if ($filterKategori !== '') {
        $sqlStok .= " AND nama_kategori = ?";
        $paramsStok[] = $filterKategori;
    }
    if ($filterStatusStok !== '') {
        $sqlStok .= " AND status_stok = ?";
        $paramsStok[] = $filterStatusStok;
    }

    $sqlStok .= " ORDER BY FIELD(status_stok, 'Habis', 'Hampir Habis', 'Aman') ASC, stok_saat_ini ASC, nama_barang ASC, nama_varian ASC";

    $stmtStok = $pdo->prepare($sqlStok);
    $stmtStok->execute($paramsStok);
    $dataStok = $stmtStok->fetchAll(PDO::FETCH_ASSOC);

    // Hitung summary
    foreach ($dataStok as $row) {
        $summaryStok['total_varian']++;
        $summaryStok['total_unit'] += (int) $row['stok_saat_ini'];
        $summaryStok['total_aset'] += (float) $row['nilai_stok'];
        if ($row['status_stok'] === 'Habis') $summaryStok['habis']++;
        elseif ($row['status_stok'] === 'Hampir Habis') $summaryStok['hampir_habis']++;
        else $summaryStok['aman']++;
    }

    // CSV Export
    if ($exportCsv) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="laporan_stok_' . date('Ymd_His') . '.csv"');
        $fp = fopen('php://output', 'w');
        // BOM UTF-8
        fprintf($fp, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fp, ['Kode SKU', 'Nama Produk', 'Varian', 'Kategori', 'Stok', 'Stok Minimum', 'Status', 'Harga Beli', 'Harga Jual', 'Estimasi Margin', 'Nilai Stok']);
        foreach ($dataStok as $row) {
            fputcsv($fp, [
                $row['kode_varian'],
                $row['nama_barang'],
                $row['nama_varian'],
                $row['nama_kategori'],
                $row['stok_saat_ini'],
                $row['stok_minimum'],
                $row['status_stok'],
                $row['harga_beli_terakhir'],
                $row['harga_jual'],
                $row['estimasi_margin'],
                $row['nilai_stok']
            ]);
        }
        fclose($fp);
        exit;
    }
}

// =========================================================================
// TAB 2: LAPORAN PENJUALAN & REKAP OMZET
// =========================================================================
$dataPenjualan = [];
$summaryPenjualan = ['total_transaksi' => 0, 'total_unit' => 0, 'total_omzet' => 0, 'rata_rata' => 0, 'estimasi_laba' => 0];
$rekapMetodeBayar = [
    'Tunai'         => ['count' => 0, 'total' => 0.0],
    'QRIS'          => ['count' => 0, 'total' => 0.0],
    'Transfer Bank' => ['count' => 0, 'total' => 0.0],
    'Kartu Debit'   => ['count' => 0, 'total' => 0.0],
    'Lainnya'       => ['count' => 0, 'total' => 0.0],
];
$detailPenjualanPerProduk = [];
$rekapKategoriSP = [];
$sumberRekapKategori = 'Stored Procedure (sp_rekap_kategori_penjualan)';

if ($activeTab === 'penjualan') {
    // Default: bulan ini
    if ($filterTglMulai === '' && $filterTglSelesai === '') {
        $filterTglMulai = date('Y-m-01');
        $filterTglSelesai = date('Y-m-d');
    }

    $sqlPj = "SELECT * FROM vw_ringkasan_penjualan WHERE 1=1";
    $paramsPj = [];

    if ($filterTglMulai !== '') {
        $sqlPj .= " AND tanggal_penjualan >= ?";
        $paramsPj[] = $filterTglMulai;
    }
    if ($filterTglSelesai !== '') {
        $sqlPj .= " AND tanggal_penjualan <= ?";
        $paramsPj[] = $filterTglSelesai;
    }

    $sqlPj .= " ORDER BY tanggal_penjualan DESC, id_penjualan DESC";

    $stmtPj = $pdo->prepare($sqlPj);
    $stmtPj->execute($paramsPj);
    $dataPenjualan = $stmtPj->fetchAll(PDO::FETCH_ASSOC);

    // Summary & Rekap Metode Pembayaran
    foreach ($dataPenjualan as $row) {
        $nilai = (float) $row['total_nilai_penjualan'];
        $summaryPenjualan['total_transaksi']++;
        $summaryPenjualan['total_unit'] += (int) $row['total_unit_terjual'];
        $summaryPenjualan['total_omzet'] += $nilai;

        $metodeKey = 'Lainnya';
        if (!empty($row['keterangan']) && preg_match('/\[Metode:\s*([^\|\]]+)/i', $row['keterangan'], $m)) {
            $parsedMetode = trim($m[1]);
            if (isset($rekapMetodeBayar[$parsedMetode])) {
                $metodeKey = $parsedMetode;
            }
        }
        $rekapMetodeBayar[$metodeKey]['count']++;
        $rekapMetodeBayar[$metodeKey]['total'] += $nilai;
    }
    if ($summaryPenjualan['total_transaksi'] > 0) {
        $summaryPenjualan['rata_rata'] = $summaryPenjualan['total_omzet'] / $summaryPenjualan['total_transaksi'];
    }

    // Breakdown penjualan per produk + estimasi HPP/laba dalam rentang tanggal
    $sqlProduk = "
        SELECT 
            b.nama_barang,
            k.nama_kategori,
            v.nama_varian,
            v.kode_varian,
            SUM(dp.jumlah) AS total_terjual,
            SUM(dp.subtotal) AS total_pendapatan,
            SUM(dp.jumlah * v.harga_beli_terakhir) AS estimasi_modal,
            (SUM(dp.subtotal) - SUM(dp.jumlah * v.harga_beli_terakhir)) AS estimasi_laba
        FROM detail_penjualan dp
        JOIN varian_barang v ON v.id_varian = dp.id_varian
        JOIN barang b ON b.id_barang = v.id_barang
        JOIN kategori k ON k.id_kategori = b.id_kategori
        JOIN penjualan p ON p.id_penjualan = dp.id_penjualan
        WHERE 1=1
    ";
    $paramsProduk = [];

    if ($filterTglMulai !== '') {
        $sqlProduk .= " AND p.tanggal_penjualan >= ?";
        $paramsProduk[] = $filterTglMulai;
    }
    if ($filterTglSelesai !== '') {
        $sqlProduk .= " AND p.tanggal_penjualan <= ?";
        $paramsProduk[] = $filterTglSelesai;
    }

    $sqlProduk .= "
        GROUP BY b.nama_barang, k.nama_kategori, v.nama_varian, v.kode_varian
        ORDER BY total_terjual DESC
    ";

    $stmtProduk = $pdo->prepare($sqlProduk);
    $stmtProduk->execute($paramsProduk);
    $detailPenjualanPerProduk = $stmtProduk->fetchAll(PDO::FETCH_ASSOC);

    foreach ($detailPenjualanPerProduk as $dp) {
        $summaryPenjualan['estimasi_laba'] += (float) $dp['estimasi_laba'];
    }

    // Rekap Agregasi Kategori via Stored Procedure (COUNT, SUM, AVG, MIN, MAX + GROUP BY / HAVING)
    $tglMulaiParam = ($filterTglMulai !== '') ? $filterTglMulai : null;
    $tglSelesaiParam = ($filterTglSelesai !== '') ? $filterTglSelesai : null;
    try {
        $stmtSp = $pdo->prepare("CALL sp_rekap_kategori_penjualan(?, ?)");
        $stmtSp->execute([$tglMulaiParam, $tglSelesaiParam]);
        $rekapKategoriSP = $stmtSp->fetchAll(PDO::FETCH_ASSOC);
        $stmtSp->closeCursor();
    } catch (Throwable $e) {
        // Fallback aman jika stored procedure belum di-import pada database lokal
        $sumberRekapKategori = 'Query Agregasi SQL (GROUP BY + HAVING)';
        $sqlKatFallback = "
            SELECT
                k.nama_kategori,
                COUNT(DISTINCT p.id_penjualan)          AS jumlah_transaksi,
                COALESCE(SUM(dp.jumlah), 0)             AS total_unit_terjual,
                COALESCE(SUM(dp.subtotal), 0)           AS total_omzet,
                COALESCE(ROUND(AVG(dp.subtotal), 2), 0) AS rata_rata_item,
                COALESCE(MIN(dp.harga_jual_satuan), 0)  AS harga_terendah,
                COALESCE(MAX(dp.harga_jual_satuan), 0)  AS harga_tertinggi
            FROM detail_penjualan dp
            JOIN penjualan     p ON p.id_penjualan = dp.id_penjualan
            JOIN varian_barang v ON v.id_varian    = dp.id_varian
            JOIN barang        b ON b.id_barang    = v.id_barang
            JOIN kategori      k ON k.id_kategori  = b.id_kategori
            WHERE 1=1
        ";
        $paramsKatFb = [];
        if ($tglMulaiParam !== null) {
            $sqlKatFallback .= " AND p.tanggal_penjualan >= ?";
            $paramsKatFb[] = $tglMulaiParam;
        }
        if ($tglSelesaiParam !== null) {
            $sqlKatFallback .= " AND p.tanggal_penjualan <= ?";
            $paramsKatFb[] = $tglSelesaiParam;
        }
        $sqlKatFallback .= " GROUP BY k.id_kategori, k.nama_kategori HAVING SUM(dp.subtotal) > 0 ORDER BY total_omzet DESC";
        $stmtFb = $pdo->prepare($sqlKatFallback);
        $stmtFb->execute($paramsKatFb);
        $rekapKategoriSP = $stmtFb->fetchAll(PDO::FETCH_ASSOC);
    }

    // CSV Export
    if ($exportCsv) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="laporan_penjualan_' . date('Ymd_His') . '.csv"');
        $fp = fopen('php://output', 'w');
        fprintf($fp, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fp, ['Kode Penjualan', 'Tanggal', 'Kasir', 'Total Item', 'Total Unit', 'Total Nilai', 'Keterangan']);
        foreach ($dataPenjualan as $row) {
            fputcsv($fp, [
                $row['kode_penjualan'],
                $row['tanggal_penjualan'],
                $row['dicatat_oleh'],
                $row['total_baris_item'],
                $row['total_unit_terjual'],
                $row['total_nilai_penjualan'],
                $row['keterangan'] ?? ''
            ]);
        }
        fclose($fp);
        exit;
    }
}

// =========================================================================
// TAB 3: LAPORAN PEMBELIAN / BARANG MASUK
// =========================================================================
$dataPembelian = [];
$summaryPembelian = ['total_transaksi' => 0, 'total_unit' => 0, 'total_biaya' => 0];

if ($activeTab === 'pembelian') {
    // Default: bulan ini
    if ($filterTglMulai === '' && $filterTglSelesai === '') {
        $filterTglMulai = date('Y-m-01');
        $filterTglSelesai = date('Y-m-d');
    }

    $sqlBeli = "
        SELECT 
            p.kode_pembelian,
            p.tanggal_pembelian,
            s.nama_supplier,
            pg.nama_lengkap AS petugas,
            COUNT(dp.id_detail_pembelian) AS total_item,
            COALESCE(SUM(dp.jumlah), 0) AS total_unit,
            p.total_harga,
            p.keterangan
        FROM pembelian p
        JOIN supplier s ON s.id_supplier = p.id_supplier
        JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
        LEFT JOIN detail_pembelian dp ON dp.id_pembelian = p.id_pembelian
        WHERE 1=1
    ";
    $paramsBeli = [];

    if ($filterTglMulai !== '') {
        $sqlBeli .= " AND p.tanggal_pembelian >= ?";
        $paramsBeli[] = $filterTglMulai;
    }
    if ($filterTglSelesai !== '') {
        $sqlBeli .= " AND p.tanggal_pembelian <= ?";
        $paramsBeli[] = $filterTglSelesai;
    }
    if ($filterSupplier > 0) {
        $sqlBeli .= " AND p.id_supplier = ?";
        $paramsBeli[] = $filterSupplier;
    }

    $sqlBeli .= "
        GROUP BY p.id_pembelian, p.kode_pembelian, p.tanggal_pembelian, 
                 s.nama_supplier, pg.nama_lengkap, p.total_harga, p.keterangan
        ORDER BY p.tanggal_pembelian DESC, p.id_pembelian DESC
    ";

    $stmtBeli = $pdo->prepare($sqlBeli);
    $stmtBeli->execute($paramsBeli);
    $dataPembelian = $stmtBeli->fetchAll(PDO::FETCH_ASSOC);

    // Summary
    foreach ($dataPembelian as $row) {
        $summaryPembelian['total_transaksi']++;
        $summaryPembelian['total_unit'] += (int) $row['total_unit'];
        $summaryPembelian['total_biaya'] += (float) $row['total_harga'];
    }

    // CSV Export
    if ($exportCsv) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="laporan_pembelian_' . date('Ymd_His') . '.csv"');
        $fp = fopen('php://output', 'w');
        fprintf($fp, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fp, ['Kode Pembelian', 'Tanggal', 'Supplier', 'Petugas', 'Total Item', 'Total Unit', 'Total Biaya', 'Keterangan']);
        foreach ($dataPembelian as $row) {
            fputcsv($fp, [
                $row['kode_pembelian'],
                $row['tanggal_pembelian'],
                $row['nama_supplier'],
                $row['petugas'],
                $row['total_item'],
                $row['total_unit'],
                $row['total_harga'],
                $row['keterangan'] ?? ''
            ]);
        }
        fclose($fp);
        exit;
    }
}

// =========================================================================
// TAB 4: AUDIT LOG MUTASI STOK (KARTU STOK)
// =========================================================================
$dataMutasi = [];
$summaryMutasi = ['total_log' => 0, 'total_masuk' => 0, 'total_keluar' => 0];

if ($activeTab === 'mutasi') {
    if ($filterTglMulai === '' && $filterTglSelesai === '') {
        $filterTglMulai = date('Y-m-01');
        $filterTglSelesai = date('Y-m-d');
    }

    $sqlMutasi = "
        SELECT 
            l.*,
            COALESCE(pg.nama_lengkap, 'Sistem') AS nama_petugas
        FROM log_stok l
        LEFT JOIN pengguna pg ON pg.id_pengguna = l.id_pengguna
        WHERE 1=1
    ";
    $paramsMutasi = [];

    if ($filterTglMulai !== '') {
        $sqlMutasi .= " AND DATE(l.created_at) >= ?";
        $paramsMutasi[] = $filterTglMulai;
    }
    if ($filterTglSelesai !== '') {
        $sqlMutasi .= " AND DATE(l.created_at) <= ?";
        $paramsMutasi[] = $filterTglSelesai;
    }
    if ($filterJenisMutasi !== '') {
        $sqlMutasi .= " AND l.jenis_mutasi = ?";
        $paramsMutasi[] = $filterJenisMutasi;
    }
    if ($filterCariMutasi !== '') {
        $sqlMutasi .= " AND (l.kode_varian LIKE ? OR l.nama_produk LIKE ? OR l.referensi LIKE ?)";
        $paramsMutasi[] = "%{$filterCariMutasi}%";
        $paramsMutasi[] = "%{$filterCariMutasi}%";
        $paramsMutasi[] = "%{$filterCariMutasi}%";
    }

    $sqlMutasi .= " ORDER BY l.id_log DESC LIMIT 300";

    $stmtMutasi = $pdo->prepare($sqlMutasi);
    $stmtMutasi->execute($paramsMutasi);
    $dataMutasi = $stmtMutasi->fetchAll(PDO::FETCH_ASSOC);

    foreach ($dataMutasi as $mRow) {
        $summaryMutasi['total_log']++;
        $chg = (int) $mRow['perubahan'];
        if ($chg > 0) {
            $summaryMutasi['total_masuk'] += $chg;
        } elseif ($chg < 0) {
            $summaryMutasi['total_keluar'] += abs($chg);
        }
    }

    if ($exportCsv) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="audit_mutasi_stok_' . date('Ymd_His') . '.csv"');
        $fp = fopen('php://output', 'w');
        fprintf($fp, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fp, ['Waktu', 'Kode SKU', 'Produk & Varian', 'Jenis Mutasi', 'Stok Sebelum', 'Perubahan', 'Stok Sesudah', 'Referensi', 'Petugas', 'Keterangan']);
        foreach ($dataMutasi as $mRow) {
            fputcsv($fp, [
                $mRow['created_at'],
                $mRow['kode_varian'],
                $mRow['nama_produk'],
                $mRow['jenis_mutasi'],
                $mRow['stok_sebelum'],
                $mRow['perubahan'],
                $mRow['stok_sesudah'],
                $mRow['referensi'] ?? '',
                $mRow['nama_petugas'],
                $mRow['keterangan'] ?? ''
            ]);
        }
        fclose($fp);
        exit;
    }
}

// Data dropdown untuk filter
$listKategori = $pdo->query("SELECT DISTINCT nama_kategori FROM kategori ORDER BY nama_kategori ASC")->fetchAll(PDO::FETCH_COLUMN);
$listSupplier = $pdo->query("SELECT id_supplier, nama_supplier FROM supplier ORDER BY nama_supplier ASC")->fetchAll(PDO::FETCH_ASSOC);

$activeMenu = 'laporan';
$pageTitle = 'Laporan & Analisis';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<!-- HEADER HALAMAN LAPORAN -->
<div class="card" style="margin-bottom: 0; border-bottom-left-radius: 0; border-bottom-right-radius: 0;">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('laporan', '', 20) ?> Laporan & Analisis</h1>
            <p>Pantau kondisi stok, rekap omzet penjualan, dan riwayat pembelian untuk pengambilan keputusan bisnis konter Anda.</p>
        </div>
    </div>

    <!-- TAB NAVIGASI -->
    <div style="display: flex; gap: 0; border-bottom: 2px solid var(--border-color); margin: 0 -20px -20px -20px; padding: 0 20px; flex-wrap: wrap;">
        <a href="laporan.php?tab=stok" 
           class="laporan-tab <?= $activeTab === 'stok' ? 'laporan-tab-active' : '' ?>"
           style="padding: 10px 18px; font-size: 13px; font-weight: 600; text-decoration: none; color: <?= $activeTab === 'stok' ? 'var(--primary)' : 'var(--text-secondary)' ?>; border-bottom: 2px solid <?= $activeTab === 'stok' ? 'var(--primary)' : 'transparent' ?>; margin-bottom: -2px; transition: all 0.2s;">
            <?= icon('box', '', 14) ?> Stok Inventaris
        </a>
        <a href="laporan.php?tab=penjualan" 
           class="laporan-tab <?= $activeTab === 'penjualan' ? 'laporan-tab-active' : '' ?>"
           style="padding: 10px 18px; font-size: 13px; font-weight: 600; text-decoration: none; color: <?= $activeTab === 'penjualan' ? 'var(--primary)' : 'var(--text-secondary)' ?>; border-bottom: 2px solid <?= $activeTab === 'penjualan' ? 'var(--primary)' : 'transparent' ?>; margin-bottom: -2px; transition: all 0.2s;">
            <?= icon('penjualan', '', 14) ?> Penjualan &amp; Omzet
        </a>
        <a href="laporan.php?tab=pembelian" 
           class="laporan-tab <?= $activeTab === 'pembelian' ? 'laporan-tab-active' : '' ?>"
           style="padding: 10px 18px; font-size: 13px; font-weight: 600; text-decoration: none; color: <?= $activeTab === 'pembelian' ? 'var(--primary)' : 'var(--text-secondary)' ?>; border-bottom: 2px solid <?= $activeTab === 'pembelian' ? 'var(--primary)' : 'transparent' ?>; margin-bottom: -2px; transition: all 0.2s;">
            <?= icon('masuk', '', 14) ?> Barang Masuk
        </a>
        <a href="laporan.php?tab=mutasi" 
           class="laporan-tab <?= $activeTab === 'mutasi' ? 'laporan-tab-active' : '' ?>"
           style="padding: 10px 18px; font-size: 13px; font-weight: 600; text-decoration: none; color: <?= $activeTab === 'mutasi' ? 'var(--primary)' : 'var(--text-secondary)' ?>; border-bottom: 2px solid <?= $activeTab === 'mutasi' ? 'var(--primary)' : 'transparent' ?>; margin-bottom: -2px; transition: all 0.2s;">
            <?= icon('refresh', '', 14) ?> Audit Mutasi Stok
        </a>
    </div>
</div>

<!-- ======================================================================= -->
<!-- TAB 1: LAPORAN STOK INVENTARIS                                          -->
<!-- ======================================================================= -->
<?php if ($activeTab === 'stok'): ?>
<div class="card" style="border-top-left-radius: 0; border-top-right-radius: 0; border-top: none;">

    <!-- Summary Cards -->
    <div class="stats-grid" style="margin-bottom: 20px;">
        <div class="stat-card">
            <div class="stat-icon"><?= icon('box', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= $summaryStok['total_varian'] ?></div>
                <div class="stat-label">Total Varian</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--primary);"><?= icon('barang', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= number_format($summaryStok['total_unit']) ?></div>
                <div class="stat-label">Total Unit Stok</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: #059669;"><?= icon('receipt', '', 20) ?></div>
            <div>
                <div class="stat-num" style="font-size: 18px; color: #059669;">
                    <?= formatRupiah($summaryStok['total_aset']) ?>
                </div>
                <div class="stat-label">Nilai Aset Inventaris</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--danger);"><?= icon('alert', '', 20) ?></div>
            <div>
                <div class="stat-num">
                    <span style="color: var(--danger);"><?= $summaryStok['habis'] ?></span>
                    <span style="font-size: 12px; color: var(--text-secondary); font-weight: 400;"> habis</span>
                    &nbsp;
                    <span style="color: var(--warning);"><?= $summaryStok['hampir_habis'] ?></span>
                    <span style="font-size: 12px; color: var(--text-secondary); font-weight: 400;"> menipis</span>
                </div>
                <div class="stat-label">Peringatan Stok</div>
            </div>
        </div>
    </div>

    <!-- Filter -->
    <div class="filter-bar" style="flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
        <form action="laporan.php" method="GET" class="search-form" style="display: flex; gap: 8px; flex-wrap: wrap; width: 100%; align-items: flex-end;">
            <input type="hidden" name="tab" value="stok">

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Kategori</label>
                <select name="kategori" class="form-control" style="width: auto; min-width: 160px;">
                    <option value="">-- Semua Kategori --</option>
                    <?php foreach ($listKategori as $kat): ?>
                        <option value="<?= e($kat) ?>" <?= $filterKategori === $kat ? 'selected' : '' ?>><?= e($kat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Status Stok</label>
                <select name="status_stok" class="form-control" style="width: auto; min-width: 150px;">
                    <option value="">-- Semua Status --</option>
                    <option value="Habis" <?= $filterStatusStok === 'Habis' ? 'selected' : '' ?>>Habis</option>
                    <option value="Hampir Habis" <?= $filterStatusStok === 'Hampir Habis' ? 'selected' : '' ?>>Hampir Habis</option>
                    <option value="Aman" <?= $filterStatusStok === 'Aman' ? 'selected' : '' ?>>Aman</option>
                </select>
            </div>

            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('filter', '', 13) ?> Saring</button>

            <?php if ($filterKategori !== '' || $filterStatusStok !== ''): ?>
                <a href="laporan.php?tab=stok" class="btn btn-secondary btn-sm"><?= icon('refresh', '', 13) ?> Reset</a>
            <?php endif; ?>

            <div style="margin-left: auto; display: flex; gap: 6px;">
                <a href="laporan.php?tab=stok&kategori=<?= urlencode($filterKategori) ?>&status_stok=<?= urlencode($filterStatusStok) ?>&export=csv" 
                   class="btn btn-secondary btn-sm" title="Unduh data sebagai file CSV">
                    <?= icon('download', '', 13) ?> Export CSV
                </a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" title="Cetak laporan stok">
                    <?= icon('printer', '', 13) ?> Cetak
                </button>
            </div>
        </form>
    </div>

    <!-- Tabel Stok -->
    <div class="table-responsive">
        <table class="data-table" id="tabelStok">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>Kode SKU</th>
                    <th>Nama Produk</th>
                    <th>Varian</th>
                    <th>Kategori</th>
                    <th style="text-align: center;">Stok</th>
                    <th style="text-align: center;">Min.</th>
                    <th style="text-align: center;">Status</th>
                    <th style="text-align: right;">Harga Beli</th>
                    <th style="text-align: right;">Harga Jual</th>
                    <th style="text-align: right;">Margin</th>
                    <th style="text-align: right;">Nilai Stok</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dataStok)): ?>
                    <tr>
                        <td colspan="12" style="text-align: center; color: var(--text-secondary); padding: 35px;">
                            <?= icon('info', '', 16) ?> Tidak ada data stok yang sesuai filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($dataStok as $idx => $s): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td style="font-family: monospace; font-size: 12.5px; font-weight: 600; color: var(--primary-hover);">
                                <?= e($s['kode_varian']) ?>
                            </td>
                            <td><strong><?= e($s['nama_barang']) ?></strong></td>
                            <td><?= e($s['nama_varian']) ?></td>
                            <td><span class="badge-purple"><?= e($s['nama_kategori']) ?></span></td>
                            <td style="text-align: center; font-weight: 700; color: <?= (int)$s['stok_saat_ini'] <= 0 ? 'var(--danger)' : 'var(--text-main)' ?>;">
                                <?= (int)$s['stok_saat_ini'] ?>
                            </td>
                            <td style="text-align: center; color: var(--text-secondary);"><?= (int)$s['stok_minimum'] ?></td>
                            <td style="text-align: center;">
                                <?php if ($s['status_stok'] === 'Habis'): ?>
                                    <span class="badge-danger">Habis</span>
                                <?php elseif ($s['status_stok'] === 'Hampir Habis'): ?>
                                    <span class="badge-warning">Hampir Habis</span>
                                <?php else: ?>
                                    <span class="badge-success">Aman</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align: right; font-size: 12.5px;"><?= formatRupiah($s['harga_beli_terakhir']) ?></td>
                            <td style="text-align: right; font-size: 12.5px;"><?= formatRupiah($s['harga_jual']) ?></td>
                            <td style="text-align: right; font-size: 12.5px; color: <?= (float)$s['estimasi_margin'] >= 0 ? '#059669' : 'var(--danger)' ?>; font-weight: 600;">
                                <?= formatRupiah($s['estimasi_margin']) ?>
                            </td>
                            <td style="text-align: right; font-weight: 700; color: var(--primary-dark);">
                                <?= formatRupiah($s['nilai_stok']) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($dataStok)): ?>
            <tfoot>
                <tr style="background: var(--surface-subtle); font-weight: 700;">
                    <td colspan="5" style="text-align: right; padding: 12px;">TOTAL</td>
                    <td style="text-align: center; padding: 12px;"><?= number_format($summaryStok['total_unit']) ?></td>
                    <td colspan="5"></td>
                    <td style="text-align: right; padding: 12px; font-size: 15px; color: var(--primary-hover);">
                        <?= formatRupiah($summaryStok['total_aset']) ?>
                    </td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- TAB 2: LAPORAN PENJUALAN & REKAP OMZET                                  -->
<!-- ======================================================================= -->
<?php if ($activeTab === 'penjualan'): ?>
<div class="card" style="border-top-left-radius: 0; border-top-right-radius: 0; border-top: none;">

    <!-- Summary Cards -->
    <div class="stats-grid" style="margin-bottom: 20px;">
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--primary);"><?= icon('receipt', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= $summaryPenjualan['total_transaksi'] ?></div>
                <div class="stat-label">Total Transaksi</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><?= icon('box', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= number_format($summaryPenjualan['total_unit']) ?></div>
                <div class="stat-label">Unit Terjual</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: #059669;"><?= icon('penjualan', '', 20) ?></div>
            <div>
                <div class="stat-num" style="font-size: 18px; color: #059669;">
                    <?= formatRupiah($summaryPenjualan['total_omzet']) ?>
                </div>
                <div class="stat-label">Total Omzet</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: #047857;"><?= icon('chart', '', 20) ?></div>
            <div>
                <div class="stat-num" style="font-size: 18px; color: #047857;">
                    <?= formatRupiah($summaryPenjualan['estimasi_laba']) ?>
                </div>
                <div class="stat-label">Estimasi Laba Kotor</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--primary-hover);"><?= icon('cash', '', 20) ?></div>
            <div>
                <div class="stat-num" style="font-size: 18px; color: var(--primary-hover);">
                    <?= formatRupiah($summaryPenjualan['rata_rata']) ?>
                </div>
                <div class="stat-label">Rata-rata / Transaksi</div>
            </div>
        </div>
    </div>

    <!-- Filter -->
    <div class="filter-bar" style="flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
        <form action="laporan.php" method="GET" class="search-form" style="display: flex; gap: 8px; flex-wrap: wrap; width: 100%; align-items: flex-end;">
            <input type="hidden" name="tab" value="penjualan">

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Dari Tanggal</label>
                <input type="date" name="tgl_mulai" class="form-control" value="<?= e($filterTglMulai) ?>" style="width: auto;">
            </div>
            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Sampai Tanggal</label>
                <input type="date" name="tgl_selesai" class="form-control" value="<?= e($filterTglSelesai) ?>" style="width: auto;">
            </div>

            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('filter', '', 13) ?> Saring</button>

            <!-- Shortcut Buttons -->
            <a href="laporan.php?tab=penjualan&tgl_mulai=<?= date('Y-m-d') ?>&tgl_selesai=<?= date('Y-m-d') ?>" 
               class="btn btn-secondary btn-sm">Hari Ini</a>
            <a href="laporan.php?tab=penjualan&tgl_mulai=<?= date('Y-m-d', strtotime('-7 days')) ?>&tgl_selesai=<?= date('Y-m-d') ?>" 
               class="btn btn-secondary btn-sm">7 Hari</a>
            <a href="laporan.php?tab=penjualan&tgl_mulai=<?= date('Y-m-01') ?>&tgl_selesai=<?= date('Y-m-d') ?>" 
               class="btn btn-secondary btn-sm">Bulan Ini</a>

            <div style="margin-left: auto; display: flex; gap: 6px;">
                <a href="laporan.php?tab=penjualan&tgl_mulai=<?= urlencode($filterTglMulai) ?>&tgl_selesai=<?= urlencode($filterTglSelesai) ?>&export=csv" 
                   class="btn btn-secondary btn-sm">
                    <?= icon('download', '', 13) ?> Export CSV
                </a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">
                    <?= icon('printer', '', 13) ?> Cetak
                </button>
            </div>
        </form>
    </div>

    <!-- Rentang Periode Info -->
    <div style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 14px;">
        <?= icon('calendar', '', 13) ?>
        Periode: <strong><?= formatTanggal($filterTglMulai) ?></strong> s/d <strong><?= formatTanggal($filterTglSelesai) ?></strong>
    </div>

    <!-- Rekap Per Metode Pembayaran (Cocokkan Kas Tunai vs Non-Tunai) -->
    <div style="background: #FAF8FF; border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 16px; margin-bottom: 20px;">
        <div style="font-size: 13px; font-weight: 700; color: var(--primary-dark); margin-bottom: 10px; display: flex; align-items: center; gap: 6px;">
            <?= icon('cash', '', 15) ?> Rekap Omzet per Metode Pembayaran
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px;">
            <?php foreach ($rekapMetodeBayar as $metode => $infoMetode): ?>
                <?php if ($metode === 'Lainnya' && $infoMetode['count'] === 0) continue; ?>
                <div style="background: #FFFFFF; border: 1px solid var(--border-color); border-radius: 6px; padding: 10px 12px;">
                    <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600;">
                        <?= e($metode) ?> (<?= (int)$infoMetode['count'] ?> trx)
                    </div>
                    <div style="font-size: 15px; font-weight: 700; color: var(--primary-dark); margin-top: 2px;">
                        <?= formatRupiah($infoMetode['total']) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Tabel Transaksi Penjualan -->
    <h3 style="font-size: 14px; font-weight: 700; color: var(--text-main); margin-bottom: 10px;">
        <?= icon('receipt', '', 15) ?> Riwayat Transaksi Penjualan
    </h3>
    <div class="table-responsive" style="margin-bottom: 24px;">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>Kode Penjualan</th>
                    <th>Tanggal</th>
                    <th>Kasir</th>
                    <th style="text-align: center;">Item</th>
                    <th style="text-align: center;">Unit</th>
                    <th style="text-align: right;">Total Nilai</th>
                    <th>Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dataPenjualan)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; color: var(--text-secondary); padding: 35px;">
                            <?= icon('info', '', 16) ?> Belum ada transaksi penjualan pada periode ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($dataPenjualan as $idx => $pj): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong style="font-family: monospace; font-size: 13px; color: var(--primary-hover);">
                                    <?= e($pj['kode_penjualan']) ?>
                                </strong>
                            </td>
                            <td style="font-weight: 500;"><?= formatTanggal($pj['tanggal_penjualan']) ?></td>
                            <td>
                                <span style="font-size: 12.5px; color: var(--text-secondary);">
                                    <?= icon('user', '', 12) ?> <?= e($pj['dicatat_oleh']) ?>
                                </span>
                            </td>
                            <td style="text-align: center;"><?= (int)$pj['total_baris_item'] ?></td>
                            <td style="text-align: center; font-weight: 700; color: var(--primary-dark);">
                                <?= (int)$pj['total_unit_terjual'] ?>
                            </td>
                            <td style="text-align: right; font-weight: 700; color: #059669; font-size: 14px;">
                                <?= formatRupiah($pj['total_nilai_penjualan']) ?>
                            </td>
                            <td style="font-size: 12px; color: var(--text-secondary);">
                                <?= e($pj['keterangan'] ?? '-') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($dataPenjualan)): ?>
            <tfoot>
                <tr style="background: var(--surface-subtle); font-weight: 700;">
                    <td colspan="5" style="text-align: right; padding: 12px;">TOTAL</td>
                    <td style="text-align: center; padding: 12px;"><?= number_format($summaryPenjualan['total_unit']) ?></td>
                    <td style="text-align: right; padding: 12px; font-size: 16px; color: #059669;">
                        <?= formatRupiah($summaryPenjualan['total_omzet']) ?>
                    </td>
                    <td></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>

    <!-- Breakdown Per Produk -->
    <?php if (!empty($detailPenjualanPerProduk)): ?>
    <h3 style="font-size: 14px; font-weight: 700; color: var(--text-main); margin-bottom: 4px; padding-top: 16px; border-top: 1px dashed var(--border-color);">
        <?= icon('chart', '', 15) ?> Breakdown Penjualan &amp; Estimasi Laba per Produk
    </h3>
    <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 10px;">
        * Estimasi modal &amp; laba kotor dihitung berdasarkan harga beli terakhir masing-masing varian.
    </p>
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>Kode SKU</th>
                    <th>Nama Produk</th>
                    <th>Varian</th>
                    <th>Kategori</th>
                    <th style="text-align: center;">Total Terjual</th>
                    <th style="text-align: right;">Total Pendapatan</th>
                    <th style="text-align: right;">Estimasi Modal</th>
                    <th style="text-align: right;">Estimasi Laba</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($detailPenjualanPerProduk as $idx => $dp): ?>
                    <tr>
                        <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                        <td style="font-family: monospace; font-size: 12px; color: var(--primary-hover);"><?= e($dp['kode_varian']) ?></td>
                        <td><strong><?= e($dp['nama_barang']) ?></strong></td>
                        <td><?= e($dp['nama_varian']) ?></td>
                        <td><span class="badge-purple"><?= e($dp['nama_kategori']) ?></span></td>
                        <td style="text-align: center; font-weight: 700; color: var(--primary-dark);">
                            <?= (int)$dp['total_terjual'] ?> unit
                        </td>
                        <td style="text-align: right; font-weight: 700; color: #059669;">
                            <?= formatRupiah($dp['total_pendapatan']) ?>
                        </td>
                        <td style="text-align: right; font-size: 12.5px; color: var(--text-secondary);">
                            <?= formatRupiah($dp['estimasi_modal']) ?>
                        </td>
                        <td style="text-align: right; font-weight: 700; color: <?= (float)$dp['estimasi_laba'] >= 0 ? '#047857' : 'var(--danger)' ?>;">
                            <?= formatRupiah($dp['estimasi_laba']) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <!-- Rekap Agregasi Kategori (Stored Procedure: COUNT, SUM, AVG, MIN, MAX + GROUP BY / HAVING) -->
    <?php if (!empty($rekapKategoriSP)): ?>
    <h3 style="font-size: 14px; font-weight: 700; color: var(--text-main); margin-top: 22px; margin-bottom: 4px; padding-top: 16px; border-top: 1px dashed var(--border-color);">
        <?= icon('kategori', '', 15) ?> Ringkasan Penjualan per Kategori (Agregasi SQL)
    </h3>
    <p style="font-size: 12px; color: var(--text-secondary); margin-bottom: 10px;">
        Sumber data: <code><?= e($sumberRekapKategori) ?></code> — metrik <code>COUNT</code>, <code>SUM</code>, <code>AVG</code>, <code>MIN</code>, <code>MAX</code> dengan <code>GROUP BY</code> &amp; <code>HAVING</code>.
    </p>
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>Kategori</th>
                    <th style="text-align: center;">Transaksi (COUNT)</th>
                    <th style="text-align: center;">Unit (SUM)</th>
                    <th style="text-align: right;">Rata-rata Item (AVG)</th>
                    <th style="text-align: right;">Harga Min</th>
                    <th style="text-align: right;">Harga Max</th>
                    <th style="text-align: right;">Total Omzet (SUM)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rekapKategoriSP as $idx => $rk): ?>
                    <tr>
                        <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                        <td><span class="badge-purple"><?= e($rk['nama_kategori']) ?></span></td>
                        <td style="text-align: center;"><?= (int) $rk['jumlah_transaksi'] ?></td>
                        <td style="text-align: center; font-weight: 700; color: var(--primary-dark);"><?= (int) $rk['total_unit_terjual'] ?> unit</td>
                        <td style="text-align: right;"><?= formatRupiah($rk['rata_rata_item']) ?></td>
                        <td style="text-align: right; font-size: 12.5px; color: var(--text-secondary);"><?= formatRupiah($rk['harga_terendah']) ?></td>
                        <td style="text-align: right; font-size: 12.5px; color: var(--text-secondary);"><?= formatRupiah($rk['harga_tertinggi']) ?></td>
                        <td style="text-align: right; font-weight: 700; color: #059669;"><?= formatRupiah($rk['total_omzet']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- TAB 3: LAPORAN PEMBELIAN / BARANG MASUK                                  -->
<!-- ======================================================================= -->
<?php if ($activeTab === 'pembelian'): ?>
<div class="card" style="border-top-left-radius: 0; border-top-right-radius: 0; border-top: none;">

    <!-- Summary Cards -->
    <div class="stats-grid" style="margin-bottom: 20px;">
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--primary);"><?= icon('masuk', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= $summaryPembelian['total_transaksi'] ?></div>
                <div class="stat-label">Total Nota Pembelian</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><?= icon('box', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= number_format($summaryPembelian['total_unit']) ?></div>
                <div class="stat-label">Total Unit Masuk</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--danger);"><?= icon('receipt', '', 20) ?></div>
            <div>
                <div class="stat-num" style="font-size: 18px; color: var(--danger);">
                    <?= formatRupiah($summaryPembelian['total_biaya']) ?>
                </div>
                <div class="stat-label">Total Pengeluaran (Modal)</div>
            </div>
        </div>
    </div>

    <!-- Filter -->
    <div class="filter-bar" style="flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
        <form action="laporan.php" method="GET" class="search-form" style="display: flex; gap: 8px; flex-wrap: wrap; width: 100%; align-items: flex-end;">
            <input type="hidden" name="tab" value="pembelian">

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Dari Tanggal</label>
                <input type="date" name="tgl_mulai" class="form-control" value="<?= e($filterTglMulai) ?>" style="width: auto;">
            </div>
            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Sampai Tanggal</label>
                <input type="date" name="tgl_selesai" class="form-control" value="<?= e($filterTglSelesai) ?>" style="width: auto;">
            </div>

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Supplier</label>
                <select name="id_supplier" class="form-control" style="width: auto; min-width: 160px;">
                    <option value="">-- Semua Supplier --</option>
                    <?php foreach ($listSupplier as $sup): ?>
                        <option value="<?= $sup['id_supplier'] ?>" <?= $filterSupplier === (int)$sup['id_supplier'] ? 'selected' : '' ?>>
                            <?= e($sup['nama_supplier']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('filter', '', 13) ?> Saring</button>

            <a href="laporan.php?tab=pembelian&tgl_mulai=<?= date('Y-m-d') ?>&tgl_selesai=<?= date('Y-m-d') ?>" 
               class="btn btn-secondary btn-sm">Hari Ini</a>
            <a href="laporan.php?tab=pembelian&tgl_mulai=<?= date('Y-m-01') ?>&tgl_selesai=<?= date('Y-m-d') ?>" 
               class="btn btn-secondary btn-sm">Bulan Ini</a>

            <div style="margin-left: auto; display: flex; gap: 6px;">
                <a href="laporan.php?tab=pembelian&tgl_mulai=<?= urlencode($filterTglMulai) ?>&tgl_selesai=<?= urlencode($filterTglSelesai) ?>&id_supplier=<?= $filterSupplier ?>&export=csv" 
                   class="btn btn-secondary btn-sm">
                    <?= icon('download', '', 13) ?> Export CSV
                </a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">
                    <?= icon('printer', '', 13) ?> Cetak
                </button>
            </div>
        </form>
    </div>

    <!-- Rentang Periode Info -->
    <div style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 14px;">
        <?= icon('calendar', '', 13) ?>
        Periode: <strong><?= formatTanggal($filterTglMulai) ?></strong> s/d <strong><?= formatTanggal($filterTglSelesai) ?></strong>
    </div>

    <!-- Rekap Per Metode Pembayaran (Cocokkan Kas Tunai vs Non-Tunai) -->
    <div style="background: #FAF8FF; border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 16px; margin-bottom: 20px;">
        <div style="font-size: 13px; font-weight: 700; color: var(--primary-dark); margin-bottom: 10px; display: flex; align-items: center; gap: 6px;">
            <?= icon('cash', '', 15) ?> Rekap Omzet per Metode Pembayaran
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px;">
            <?php foreach ($rekapMetodeBayar as $metode => $infoMetode): ?>
                <?php if ($metode === 'Lainnya' && $infoMetode['count'] === 0) continue; ?>
                <div style="background: #FFFFFF; border: 1px solid var(--border-color); border-radius: 6px; padding: 10px 12px;">
                    <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600;">
                        <?= e($metode) ?> (<?= (int)$infoMetode['count'] ?> trx)
                    </div>
                    <div style="font-size: 15px; font-weight: 700; color: var(--primary-dark); margin-top: 2px;">
                        <?= formatRupiah($infoMetode['total']) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Tabel Pembelian -->
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>Kode Nota</th>
                    <th>Tanggal</th>
                    <th>Supplier</th>
                    <th>Petugas</th>
                    <th style="text-align: center;">Item</th>
                    <th style="text-align: center;">Unit</th>
                    <th style="text-align: right;">Total Biaya</th>
                    <th>Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dataPembelian)): ?>
                    <tr>
                        <td colspan="9" style="text-align: center; color: var(--text-secondary); padding: 35px;">
                            <?= icon('info', '', 16) ?> Belum ada transaksi pembelian pada periode ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($dataPembelian as $idx => $bl): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong style="font-family: monospace; font-size: 13px; color: var(--primary-hover);">
                                    <?= e($bl['kode_pembelian']) ?>
                                </strong>
                            </td>
                            <td style="font-weight: 500;"><?= formatTanggal($bl['tanggal_pembelian']) ?></td>
                            <td><strong><?= e($bl['nama_supplier']) ?></strong></td>
                            <td>
                                <span style="font-size: 12.5px; color: var(--text-secondary);">
                                    <?= icon('user', '', 12) ?> <?= e($bl['petugas']) ?>
                                </span>
                            </td>
                            <td style="text-align: center;"><?= (int)$bl['total_item'] ?></td>
                            <td style="text-align: center; font-weight: 700; color: var(--primary-dark);">
                                <?= (int)$bl['total_unit'] ?>
                            </td>
                            <td style="text-align: right; font-weight: 700; color: var(--danger); font-size: 14px;">
                                <?= formatRupiah($bl['total_harga']) ?>
                            </td>
                            <td style="font-size: 12px; color: var(--text-secondary);">
                                <?= e($bl['keterangan'] ?? '-') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($dataPembelian)): ?>
            <tfoot>
                <tr style="background: var(--surface-subtle); font-weight: 700;">
                    <td colspan="6" style="text-align: right; padding: 12px;">TOTAL</td>
                    <td style="text-align: center; padding: 12px;"><?= number_format($summaryPembelian['total_unit']) ?></td>
                    <td style="text-align: right; padding: 12px; font-size: 16px; color: var(--danger);">
                        <?= formatRupiah($summaryPembelian['total_biaya']) ?>
                    </td>
                    <td></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- TAB 4: AUDIT LOG MUTASI STOK (KARTU STOK)                               -->
<!-- ======================================================================= -->
<?php if ($activeTab === 'mutasi'): ?>
<div class="card" style="border-top-left-radius: 0; border-top-right-radius: 0; border-top: none;">

    <!-- Summary Cards -->
    <div class="stats-grid" style="margin-bottom: 20px;">
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--primary);"><?= icon('refresh', '', 20) ?></div>
            <div>
                <div class="stat-num"><?= $summaryMutasi['total_log'] ?></div>
                <div class="stat-label">Total Catatan Mutasi</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: #059669;"><?= icon('masuk', '', 20) ?></div>
            <div>
                <div class="stat-num" style="color: #059669;">+<?= number_format($summaryMutasi['total_masuk']) ?></div>
                <div class="stat-label">Total Unit Masuk / Tambah</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" style="color: var(--danger);"><?= icon('penjualan', '', 20) ?></div>
            <div>
                <div class="stat-num" style="color: var(--danger);">-<?= number_format($summaryMutasi['total_keluar']) ?></div>
                <div class="stat-label">Total Unit Keluar / Kurang</div>
            </div>
        </div>
    </div>

    <!-- Filter -->
    <div class="filter-bar" style="flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
        <form action="laporan.php" method="GET" class="search-form" style="display: flex; gap: 8px; flex-wrap: wrap; width: 100%; align-items: flex-end;">
            <input type="hidden" name="tab" value="mutasi">

            <div style="display: flex; flex-direction: column; gap: 3px; flex: 1; min-width: 180px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Cari SKU / Produk / No. Nota</label>
                <input type="text" name="q" class="form-control" placeholder="Kode SKU, nama barang, atau kode nota..." value="<?= e($filterCariMutasi) ?>">
            </div>

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Jenis Mutasi</label>
                <select name="jenis_mutasi" class="form-control" style="width: auto; min-width: 165px;">
                    <option value="">-- Semua Jenis --</option>
                    <option value="stok_awal" <?= $filterJenisMutasi === 'stok_awal' ? 'selected' : '' ?>>Stok Awal</option>
                    <option value="penyesuaian" <?= $filterJenisMutasi === 'penyesuaian' ? 'selected' : '' ?>>Penyesuaian Manual</option>
                    <option value="pembelian" <?= $filterJenisMutasi === 'pembelian' ? 'selected' : '' ?>>Pembelian (Masuk)</option>
                    <option value="batal_pembelian" <?= $filterJenisMutasi === 'batal_pembelian' ? 'selected' : '' ?>>Batal Pembelian</option>
                    <option value="penjualan" <?= $filterJenisMutasi === 'penjualan' ? 'selected' : '' ?>>Penjualan Kasir</option>
                    <option value="batal_penjualan" <?= $filterJenisMutasi === 'batal_penjualan' ? 'selected' : '' ?>>Batal Penjualan</option>
                </select>
            </div>

            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Dari Tanggal</label>
                <input type="date" name="tgl_mulai" class="form-control" value="<?= e($filterTglMulai) ?>" style="width: auto;">
            </div>
            <div style="display: flex; flex-direction: column; gap: 3px;">
                <label style="font-size: 11.5px; color: var(--text-secondary);">Sampai Tanggal</label>
                <input type="date" name="tgl_selesai" class="form-control" value="<?= e($filterTglSelesai) ?>" style="width: auto;">
            </div>

            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('filter', '', 13) ?> Saring</button>

            <div style="margin-left: auto; display: flex; gap: 6px;">
                <a href="laporan.php?tab=mutasi&q=<?= urlencode($filterCariMutasi) ?>&jenis_mutasi=<?= urlencode($filterJenisMutasi) ?>&tgl_mulai=<?= urlencode($filterTglMulai) ?>&tgl_selesai=<?= urlencode($filterTglSelesai) ?>&export=csv" 
                   class="btn btn-secondary btn-sm">
                    <?= icon('download', '', 13) ?> Export CSV
                </a>
                <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">
                    <?= icon('printer', '', 13) ?> Cetak
                </button>
            </div>
        </form>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 135px;">Waktu</th>
                    <th>Kode SKU &amp; Produk</th>
                    <th>Jenis Mutasi</th>
                    <th style="text-align: center;">Sebelum</th>
                    <th style="text-align: center;">Perubahan</th>
                    <th style="text-align: center;">Sesudah</th>
                    <th>Referensi</th>
                    <th>Petugas</th>
                    <th>Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dataMutasi)): ?>
                    <tr>
                        <td colspan="9" style="text-align: center; color: var(--text-secondary); padding: 35px;">
                            <?= icon('info', '', 16) ?> Belum ada catatan mutasi stok pada periode ini. Catatan mutasi akan otomatis terekam saat transaksi pembelian, penjualan, pembatalan, atau penyesuaian stok dilakukan.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php
                    $mutasiLabelMap = [
                        'stok_awal'       => ['label' => 'Stok Awal',        'class' => 'badge-purple'],
                        'penyesuaian'     => ['label' => 'Penyesuaian',      'class' => 'badge-warning'],
                        'pembelian'       => ['label' => 'Barang Masuk',     'class' => 'badge-success'],
                        'batal_pembelian' => ['label' => 'Batal Pembelian',  'class' => 'badge-danger'],
                        'penjualan'       => ['label' => 'Penjualan',        'class' => 'badge-purple'],
                        'batal_penjualan' => ['label' => 'Batal Penjualan',  'class' => 'badge-success'],
                    ];
                    ?>
                    <?php foreach ($dataMutasi as $m): ?>
                        <?php
                            $chg = (int) $m['perubahan'];
                            $meta = $mutasiLabelMap[$m['jenis_mutasi']] ?? ['label' => $m['jenis_mutasi'], 'class' => 'badge-purple'];
                        ?>
                        <tr>
                            <td style="font-size: 12px; color: var(--text-secondary);">
                                <?= date('d/m/Y H:i', strtotime($m['created_at'])) ?>
                            </td>
                            <td>
                                <strong style="color: var(--text-main);"><?= e($m['nama_produk']) ?></strong>
                                <div style="font-family: monospace; font-size: 12px; color: var(--primary-hover);"><?= e($m['kode_varian']) ?></div>
                            </td>
                            <td><span class="<?= $meta['class'] ?>"><?= e($meta['label']) ?></span></td>
                            <td style="text-align: center; color: var(--text-secondary);"><?= (int) $m['stok_sebelum'] ?></td>
                            <td style="text-align: center; font-weight: 700; color: <?= $chg >= 0 ? '#059669' : 'var(--danger)' ?>;">
                                <?= $chg >= 0 ? '+' . $chg : $chg ?>
                            </td>
                            <td style="text-align: center; font-weight: 700; color: var(--primary-dark);"><?= (int) $m['stok_sesudah'] ?></td>
                            <td style="font-family: monospace; font-size: 12px; color: var(--primary-hover);">
                                <?= e($m['referensi'] ?? '-') ?>
                            </td>
                            <td style="font-size: 12.5px;">
                                <?= icon('user', '', 12) ?> <?= e($m['nama_petugas']) ?>
                            </td>
                            <td style="font-size: 12px; color: var(--text-secondary);">
                                <?= e($m['keterangan'] ?? '-') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- PRINT STYLES                                                             -->
<!-- ======================================================================= -->
<style>
@media print {
    /* Sembunyikan sidebar, topbar, filter, tombol */
    .app-sidebar,
    .sidebar-backdrop,
    .app-topbar,
    .filter-bar,
    .app-inner-footer,
    .btn,
    .laporan-tab { display: none !important; }

    .app-main-wrapper { margin-left: 0 !important; }
    .app-content-body { padding: 0 !important; }

    body { background: #fff !important; font-size: 11px; }
    .card { box-shadow: none !important; border: none !important; border-radius: 0 !important; padding: 0 !important; }

    .page-title-group h1 { font-size: 16px; margin-bottom: 4px; }
    .page-title-group p { font-size: 11px; }

    .stats-grid { gap: 8px !important; }
    .stat-card { padding: 8px !important; border: 1px solid #ddd !important; }

    .data-table th, .data-table td { padding: 4px 6px !important; font-size: 10px !important; }

    /* Tampilkan judul tab aktif */
    .page-title-group::after {
        content: "<?= $activeTab === 'stok' ? 'Laporan Stok Inventaris' : ($activeTab === 'penjualan' ? 'Laporan Penjualan & Omzet' : ($activeTab === 'pembelian' ? 'Laporan Pembelian / Barang Masuk' : 'Audit Log Mutasi Stok')) ?>";
        display: block;
        font-size: 13px;
        font-weight: 600;
        color: #333;
        margin-top: 4px;
    }
}
</style>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
