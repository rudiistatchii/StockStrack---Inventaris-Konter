<?php
/**
 * Entry Point Utama (Dashboard Terproteksi) StokTrack
 * Tema Visual: Dark Purple / Deep Violet & White Content Surface
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Validasi otentikasi
requireAuth('login.php');

$currentUser = getCurrentUser();
$isUserAdmin = function_exists('isAdmin') && isAdmin();
$pdo = getDbConnection();

// Hitung data aktual master dari basis data
$totalKategori = (int) $pdo->query("SELECT COUNT(*) FROM kategori")->fetchColumn();
$totalSupplier = (int) $pdo->query("SELECT COUNT(*) FROM supplier")->fetchColumn();
$totalBarang   = (int) $pdo->query("SELECT COUNT(*) FROM barang")->fetchColumn();
$totalVarian   = (int) $pdo->query("SELECT COUNT(*) FROM varian_barang")->fetchColumn();

// Hitung total nilai aset stok dari database view (khusus Admin / Pemilik)
$totalNilaiAset = $isUserAdmin
    ? (float) $pdo->query("SELECT COALESCE(SUM(nilai_stok), 0) FROM vw_stok_barang")->fetchColumn()
    : 0.0;

// Hitung total omzet penjualan hari ini dari database view
$omzetHariIni = (float) $pdo->query("
    SELECT COALESCE(SUM(total_nilai_penjualan), 0) 
    FROM vw_ringkasan_penjualan 
    WHERE tanggal_penjualan = CURDATE()
")->fetchColumn();

// Cek produk dengan stok menipis / habis aktual
$stokMenipisStmt = $pdo->query("
    SELECT 
        v.id_varian,
        v.kode_varian,
        v.nama_varian,
        b.nama_barang,
        k.nama_kategori,
        v.stok,
        v.stok_minimum
    FROM varian_barang v
    JOIN barang b ON b.id_barang = v.id_barang
    JOIN kategori k ON k.id_kategori = b.id_kategori
    WHERE v.stok <= v.stok_minimum
    ORDER BY v.stok ASC
    LIMIT 5
");
$daftarStokMenipis = $stokMenipisStmt->fetchAll(PDO::FETCH_ASSOC);

$activeMenu = 'dashboard';
$pageTitle = 'Dashboard Utama';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<!-- Ringkasan Statistik Master Data Aktual -->
<div class="stats-grid">
    <?php if ($isUserAdmin): ?>
        <div class="stat-card">
            <div class="stat-icon"><?= icon('kategori', '', 22) ?></div>
            <div>
                <div class="stat-num"><?= $totalKategori ?></div>
                <div class="stat-label">Kategori Barang</div>
                <a href="kategori.php" style="font-size: 12px; color: var(--primary); font-weight: 600; text-decoration: none; margin-top: 4px; display: inline-block;">
                    Kelola Kategori &rarr;
                </a>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon"><?= icon('supplier', '', 22) ?></div>
            <div>
                <div class="stat-num"><?= $totalSupplier ?></div>
                <div class="stat-label">Supplier / Grosir</div>
                <a href="supplier.php" style="font-size: 12px; color: var(--primary); font-weight: 600; text-decoration: none; margin-top: 4px; display: inline-block;">
                    Kelola Supplier &rarr;
                </a>
            </div>
        </div>
    <?php endif; ?>

    <div class="stat-card">
        <div class="stat-icon"><?= icon('barang', '', 22) ?></div>
        <div>
            <div class="stat-num"><?= $totalBarang ?></div>
            <div class="stat-label">Master Produk</div>
            <a href="barang.php" style="font-size: 12px; color: var(--primary); font-weight: 600; text-decoration: none; margin-top: 4px; display: inline-block;">
                <?= $isUserAdmin ? 'Kelola Data Barang' : 'Cek Stok Barang' ?> &rarr;
            </a>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-icon"><?= icon('box', '', 22) ?></div>
        <div>
            <div class="stat-num"><?= $totalVarian ?></div>
            <div class="stat-label">Varian Terdaftar</div>
            <a href="barang.php" style="font-size: 12px; color: var(--primary); font-weight: 600; text-decoration: none; margin-top: 4px; display: inline-block;">
                Lihat Semua Varian &rarr;
            </a>
        </div>
    </div>

    <?php if ($isUserAdmin): ?>
        <div class="stat-card">
            <div class="stat-icon" style="color: #059669;"><?= icon('receipt', '', 22) ?></div>
            <div>
                <div class="stat-num" style="font-size: 19px; color: #059669;">
                    Rp <?= number_format($totalNilaiAset, 0, ',', '.') ?>
                </div>
                <div class="stat-label">Nilai Aset Stok Toko</div>
                <a href="laporan.php?tab=stok" style="font-size: 12px; color: var(--primary); font-weight: 600; text-decoration: none; margin-top: 4px; display: inline-block;">
                    Valuasi Inventaris &rarr;
                </a>
            </div>
        </div>
    <?php endif; ?>

    <div class="stat-card">
        <div class="stat-icon" style="color: var(--primary);"><?= icon('penjualan', '', 22) ?></div>
        <div>
            <div class="stat-num" style="font-size: 19px; color: var(--primary);">
                Rp <?= number_format($omzetHariIni, 0, ',', '.') ?>
            </div>
            <div class="stat-label">Penjualan Hari Ini</div>
            <a href="penjualan.php" style="font-size: 12px; color: var(--primary); font-weight: 600; text-decoration: none; margin-top: 4px; display: inline-block;">
                Buka Kasir POS &rarr;
            </a>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1>Selamat Datang di StokTrack, <?= e($currentUser['nama_lengkap']) ?>!</h1>
            <p>Sistem Manajemen Inventaris &amp; Transaksi Konter HP</p>
        </div>
    </div>

    <h2 style="font-size: 15px; margin: 20px 0 12px 0; color: var(--text-main);">Akses Cepat Modul Utama:</h2>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 24px;">
        <div style="border: 2px solid #E9D5FF; border-radius: var(--radius-sm); padding: 18px; background: #FAF5FF;">
            <div style="color: var(--primary); margin-bottom: 8px;"><?= icon('cart', '', 24) ?></div>
            <h3 style="font-size: 14.5px; color: var(--text-main); margin-bottom: 4px;">Kasir Penjualan (POS)</h3>
            <p style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 14px;">
                Layani pembelian konsumen, scan barcode SKU, potong stok otomatis, dan cetak struk belanjaan.
            </p>
            <a href="penjualan.php" class="btn btn-sm" style="background: var(--primary);">Buka Kasir POS &rarr;</a>
        </div>

        <?php if ($isUserAdmin): ?>
            <div style="border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 18px; background: #fff;">
                <div style="color: var(--primary-hover); margin-bottom: 8px;"><?= icon('masuk', '', 24) ?></div>
                <h3 style="font-size: 14.5px; color: var(--text-main); margin-bottom: 4px;">Barang Masuk</h3>
                <p style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 14px;">
                    Catat nota kulakan supplier, perbarui harga modal beli terakhir, dan tambah stok fisik toko.
                </p>
                <a href="pembelian.php" class="btn btn-sm btn-secondary">Catat Pembelian &rarr;</a>
            </div>
        <?php endif; ?>

        <div style="border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 18px; background: #fff;">
            <div style="color: var(--primary-hover); margin-bottom: 8px;"><?= icon('barang', '', 24) ?></div>
            <h3 style="font-size: 14.5px; color: var(--text-main); margin-bottom: 4px;"><?= $isUserAdmin ? 'Master Data Barang' : 'Cek Stok Barang' ?></h3>
            <p style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 14px;">
                <?= $isUserAdmin
                    ? 'Kelola produk fisik beserta varian warna/tipe, harga jual, dan spesifikasi model handphone.'
                    : 'Lihat daftar produk, varian warna/tipe, harga jual terbaru, dan ketersediaan stok di konter.' ?>
            </p>
            <a href="barang.php" class="btn btn-sm btn-secondary"><?= $isUserAdmin ? 'Buka Data Barang' : 'Cek Stok Barang' ?> &rarr;</a>
        </div>

        <?php if (!$isUserAdmin): ?>
            <div style="border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 18px; background: #fff;">
                <div style="color: var(--primary-hover); margin-bottom: 8px;"><?= icon('key', '', 24) ?></div>
                <h3 style="font-size: 14.5px; color: var(--text-main); margin-bottom: 4px;">Profil &amp; Ganti Sandi</h3>
                <p style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 14px;">
                    Perbarui nama tampilan Anda atau ubah kata sandi akun kasir secara mandiri.
                </p>
                <a href="profil.php" class="btn btn-sm btn-secondary">Pengaturan Profil &rarr;</a>
            </div>
        <?php endif; ?>
    </div>

    <!-- Peringatan Stok Minimum Aktual -->
    <h2 style="font-size: 15px; margin: 24px 0 12px 0; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
        <span style="color: var(--warning);"><?= icon('alert', '', 18) ?></span>
        <span>Peringatan Stok Minimum (Data Aktual)</span>
    </h2>
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Kode SKU</th>
                    <th>Nama Produk</th>
                    <th>Varian</th>
                    <th>Kategori</th>
                    <th style="text-align: center;">Sisa Stok</th>
                    <th style="text-align: center;">Batas Minimum</th>
                    <th style="text-align: center;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarStokMenipis)): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; color: var(--text-secondary); padding: 22px;">
                            <?php if ($totalVarian === 0): ?>
                                Belum ada varian barang yang didaftarkan. Silakan tambahkan barang di menu <strong>Data Barang</strong>.
                            <?php else: ?>
                                <?= icon('check', '', 16) ?> Seluruh stok barang saat ini berada dalam batas aman.
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarStokMenipis as $sm): ?>
                        <tr>
                            <td style="font-family: monospace; font-weight: 600; color: var(--primary-hover);">
                                <?= e($sm['kode_varian']) ?>
                            </td>
                            <td><strong><?= e($sm['nama_barang']) ?></strong></td>
                            <td><?= e($sm['nama_varian']) ?></td>
                            <td><span class="badge-purple"><?= e($sm['nama_kategori']) ?></span></td>
                            <td style="text-align: center; font-weight: 700; color: var(--danger);">
                                <?= (int) $sm['stok'] ?> unit
                            </td>
                            <td style="text-align: center; color: var(--text-secondary);">
                                <?= (int) $sm['stok_minimum'] ?> unit
                            </td>
                            <td style="text-align: center;">
                                <?php if ((int)$sm['stok'] <= 0): ?>
                                    <span class="badge-danger">Stok Habis</span>
                                <?php else: ?>
                                    <span class="badge-warning">Menipis</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center; border-top: 1px solid var(--border-color); padding-top: 18px; margin-top: 24px;">
        <a href="test_db.php" class="btn btn-secondary btn-sm">
            <?= icon('info', '', 14) ?> Diagnostik Database &rarr;
        </a>
        <form action="logout.php" method="POST" style="margin: 0; display: inline;">
            <?= csrfField() ?>
            <button type="submit" class="btn btn-topbar-logout" style="padding: 6px 14px;">
                <?= icon('logout', '', 14) ?> Keluar dari Akun <?= e($currentUser['nama_lengkap'] ?? 'Pengguna') ?>
            </button>
        </form>
    </div>
</div>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
