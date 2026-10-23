<?php
/**
 * Layout Header Bersama StokTrack
 * Tema Visual: Dark Purple / Deep Violet & White Content Surface
 */
defined('STOKTRACK_ROOT') || exit;

$isAuth = function_exists('isLoggedIn') && isLoggedIn();
$currUser = $isAuth ? getCurrentUser() : null;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($pageTitle) ? e($pageTitle) . ' | ' : '' ?><?= APP_NAME ?></title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
</head>
<body class="<?= $isAuth ? 'app-authenticated' : 'login-page-body' ?>">

<?php if ($isAuth): ?>
    <div class="app-layout">
        <!-- SIDEBAR KIRI -->
        <aside class="app-sidebar" id="appSidebar">
            <div class="sidebar-brand">
                <div class="brand-left">
                    <span class="brand-logo"><?= function_exists('icon') ? icon('box', '', 22) : '📦' ?></span>
                    <div class="brand-info">
                        <div class="brand-title"><?= APP_NAME ?></div>
                        <div class="brand-subtitle">Konter HP &amp; Aksesoris</div>
                    </div>
                </div>
                <button type="button" class="btn-sidebar-close" id="sidebarCloseBtn" title="Tutup Sidebar" aria-label="Tutup Sidebar">
                    <?= function_exists('icon') ? icon('close', '', 16) : '&times;' ?>
                </button>
            </div>

            <div class="sidebar-menu-section">
                <div class="menu-heading">MENU UTAMA</div>
                <nav class="sidebar-nav">
                    <a href="index.php" class="nav-item <?= ($activeMenu ?? '') === 'dashboard' ? 'active' : '' ?>">
                        <?= function_exists('icon') ? icon('dashboard', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Dashboard</span>
                    </a>
                </nav>

                <div class="menu-heading">MASTER DATA</div>
                <nav class="sidebar-nav">
                    <a href="kategori.php" class="nav-item <?= ($activeMenu ?? '') === 'kategori' ? 'active' : '' ?>">
                        <?= function_exists('icon') ? icon('kategori', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Kategori</span>
                    </a>
                    <a href="supplier.php" class="nav-item <?= ($activeMenu ?? '') === 'supplier' ? 'active' : '' ?>">
                        <?= function_exists('icon') ? icon('supplier', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Supplier</span>
                    </a>
                    <a href="barang.php" class="nav-item <?= ($activeMenu ?? '') === 'barang' ? 'active' : '' ?>">
                        <?= function_exists('icon') ? icon('barang', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Data Barang</span>
                    </a>
                </nav>

                <div class="menu-heading">TRANSAKSI &amp; LAPORAN</div>
                <nav class="sidebar-nav">
                    <span class="nav-item nav-item-disabled" title="Tersedia pada Tahap 6">
                        <?= function_exists('icon') ? icon('masuk', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Barang Masuk</span>
                        <span class="nav-badge">Tahap 6</span>
                    </span>
                    <span class="nav-item nav-item-disabled" title="Tersedia pada Tahap 7">
                        <?= function_exists('icon') ? icon('penjualan', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Penjualan</span>
                        <span class="nav-badge">Tahap 7</span>
                    </span>
                    <span class="nav-item nav-item-disabled" title="Tersedia pada Tahap 8">
                        <?= function_exists('icon') ? icon('laporan', 'nav-icon', 17) : '' ?>
                        <span class="nav-text">Laporan Stok</span>
                        <span class="nav-badge">Tahap 8</span>
                    </span>
                </nav>

                <?php if (function_exists('isAdmin') && isAdmin()): ?>
                    <div class="menu-heading">PENGATURAN</div>
                    <nav class="sidebar-nav">
                        <a href="pengguna.php" class="nav-item <?= ($activeMenu ?? '') === 'pengguna' ? 'active' : '' ?>">
                            <?= function_exists('icon') ? icon('user', 'nav-icon', 17) : '' ?>
                            <span class="nav-text">Manajemen Pengguna</span>
                        </a>
                    </nav>
                <?php endif; ?>
            </div>

            <div class="sidebar-footer">
                <span class="app-version-badge">v<?= APP_VERSION ?></span>
            </div>
        </aside>
        <!-- BACKDROP MOBILE UNTUK SIDEBAR -->
        <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

        <!-- MAIN CONTENT WRAPPER -->
        <div class="app-main-wrapper">
            <!-- TOPBAR -->
            <header class="app-topbar">
                <div class="topbar-left">
                    <button type="button" class="btn-sidebar-toggle" id="sidebarToggle" title="Buka/Tutup Menu Sidebar" aria-label="Toggle Sidebar">
                        <?= function_exists('icon') ? icon('menu', '', 18) : '☰' ?>
                    </button>
                    <div class="breadcrumb">
                        <span class="breadcrumb-root"><?= APP_NAME ?></span>
                        <span class="breadcrumb-sep">/</span>
                        <span class="breadcrumb-active"><?= e($pageTitle ?? 'Beranda') ?></span>
                    </div>
                </div>

                <div class="topbar-right">
                    <span class="env-badge <?= APP_ENV === 'development' ? 'env-dev' : 'env-prod' ?>">
                        <?= strtoupper(APP_ENV) ?>
                    </span>
                    <div class="user-profile-pill" title="Username: <?= e($currUser['username'] ?? '') ?>">
                        <span class="user-avatar"><?= function_exists('icon') ? icon('user', '', 15) : '' ?></span>
                        <div class="user-details">
                            <span class="user-name"><?= e($currUser['nama_lengkap'] ?? 'Firman') ?></span>
                            <?php
                                $roleDisplay = 'Kasir / Staf';
                                if (($currUser['role'] ?? '') === 'superadmin') {
                                    $roleDisplay = 'Pemilik Toko';
                                } elseif (($currUser['role'] ?? '') === 'admin') {
                                    $roleDisplay = 'Administrator';
                                }
                            ?>
                            <span class="user-role"><?= $roleDisplay ?></span>
                        </div>
                    </div>
                    <form action="logout.php" method="POST" style="margin: 0; display: inline;">
                        <?= function_exists('csrfField') ? csrfField() : '' ?>
                        <button type="submit" class="btn-topbar-logout" title="Keluar dari sistem">
                            <?= function_exists('icon') ? icon('logout', '', 14) : '' ?> Keluar
                        </button>
                    </form>
                </div>
            </header>

            <!-- KONTEN UTAMA -->
            <main class="app-content-body">
                <?php if (function_exists('hasFlash')): ?>
                    <?php if (hasFlash('error')): ?>
                        <div class="alert alert-error">
                            <?= function_exists('icon') ? icon('alert', '', 18) : '' ?>
                            <div><?= e(getFlash('error')) ?></div>
                        </div>
                    <?php endif; ?>

                    <?php if (hasFlash('success')): ?>
                        <div class="alert alert-success">
                            <?= function_exists('icon') ? icon('check', '', 18) : '' ?>
                            <div><?= e(getFlash('success')) ?></div>
                        </div>
                    <?php endif; ?>

                    <?php if (hasFlash('warning')): ?>
                        <div class="alert alert-warning">
                            <?= function_exists('icon') ? icon('alert', '', 18) : '' ?>
                            <div><?= e(getFlash('warning')) ?></div>
                        </div>
                    <?php endif; ?>

                    <?php if (hasFlash('info')): ?>
                        <div class="alert alert-info">
                            <?= function_exists('icon') ? icon('info', '', 18) : '' ?>
                            <div><?= e(getFlash('info')) ?></div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
<?php else: ?>
    <!-- TAMPILAN GUEST (LOGIN) -->
<?php endif; ?>
