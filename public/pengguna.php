<?php
/**
 * Modul Manajemen Pengguna & Hak Akses (Multi-Tier Hierarchy)
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 * 
 * Hirarki Hak Akses:
 * 1. Super Admin (Pemilik Toko): Kontrol penuh, tidak bisa diubah/dihapus pihak lain.
 * 2. Admin (Manajer Toko): Mengelola inventaris & staf kasir. Tidak bisa menyentuh sesama admin/pemilik.
 * 3. Kasir: Akses operasional kasir & cek stok (halaman ini terkunci bagi kasir).
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Wajib Login
requireAuth('login.php');

$currentUser = getCurrentUser();
$pdo = getDbConnection();

// Batasi Akses: Hanya Super Admin (Pemilik) atau Admin (Manajer) yang boleh membuka halaman ini
if (!function_exists('isAdmin') || !isAdmin()) {
    setFlash('error', 'Akses ditolak: Hanya Administrator atau Pemilik Toko yang berhak mengelola pengguna.');
    redirect('index.php');
}

$callerRole = $currentUser['role'] ?? 'admin';
$isCallerSuperAdmin = ($callerRole === 'superadmin');
$callerId = (int) ($currentUser['id_pengguna'] ?? 0);

$action = $_GET['action'] ?? '';

// =========================================================================
// 1. PROSES FORM (POST: CREATE, UPDATE, RESET_PASSWORD, DELETE)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validasi Keamanan Token CSRF
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan coba lagi.');
        redirect('pengguna.php');
    }

    // A. TAMBAH PENGGUNA BARU
    if ($action === 'create') {
        $username        = strtolower(cleanInput($_POST['username'] ?? ''));
        $namaLengkap     = cleanInput($_POST['nama_lengkap'] ?? '');
        $requestedRole   = cleanInput($_POST['role'] ?? 'kasir');
        $password        = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        // 1. Validasi Username
        if ($username === '') {
            setFlash('error', 'Username wajib diisi.');
            redirect('pengguna.php');
        }

        if (!preg_match('/^[a-z0-9_]{3,30}$/', $username)) {
            setFlash('error', 'Username hanya boleh berupa huruf kecil, angka, atau garis bawah (_) dengan panjang 3–30 karakter.');
            redirect('pengguna.php');
        }

        // Cek keunikan username
        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM pengguna WHERE LOWER(username) = LOWER(?)");
        $checkStmt->execute([$username]);
        if ((int) $checkStmt->fetchColumn() > 0) {
            setFlash('error', "Username '{$username}' sudah terdaftar. Silakan pilih username lain.");
            redirect('pengguna.php');
        }

        // 2. Validasi Nama Lengkap
        if ($namaLengkap === '') {
            setFlash('error', 'Nama lengkap pengguna wajib diisi.');
            redirect('pengguna.php');
        }

        if (mb_strlen($namaLengkap) > 100) {
            setFlash('error', 'Nama lengkap maksimal 100 karakter.');
            redirect('pengguna.php');
        }

        // 3. Validasi Hak Akses Pembuatan Peran
        // Superadmin boleh membuat 'admin' atau 'kasir'. Admin biasa HANYA boleh membuat 'kasir'.
        if ($requestedRole === 'superadmin') {
            setFlash('error', 'Hanya boleh ada satu akun Pemilik Toko utama di dalam sistem.');
            redirect('pengguna.php');
        }

        if ($requestedRole === 'admin' && !$isCallerSuperAdmin) {
            setFlash('error', 'Akses ditolak: Hanya Pemilik Toko (Super Admin) yang berhak mengangkat Administrator baru.');
            redirect('pengguna.php');
        }

        $finalRole = in_array($requestedRole, ['admin', 'kasir'], true) ? $requestedRole : 'kasir';

        // 4. Validasi Password
        if (strlen($password) < 6) {
            setFlash('error', 'Kata sandi minimal terdiri dari 6 karakter.');
            redirect('pengguna.php');
        }

        if ($password !== $confirmPassword) {
            setFlash('error', 'Konfirmasi kata sandi tidak cocok.');
            redirect('pengguna.php');
        }

        // Simpan ke database dengan hash BCrypt
        $passwordHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);

        $insertStmt = $pdo->prepare("
            INSERT INTO pengguna (username, password_hash, nama_lengkap, role)
            VALUES (?, ?, ?, ?)
        ");
        $insertStmt->execute([$username, $passwordHash, $namaLengkap, $finalRole]);

        $roleText = ($finalRole === 'admin') ? 'Administrator' : 'Kasir / Staf';
        setFlash('success', "Akun {$roleText} baru '{$username}' ({$namaLengkap}) berhasil didaftarkan.");
        redirect('pengguna.php');
    }

    // B. UBAH DATA PENGGUNA (NAMA & PERAN)
    if ($action === 'update') {
        $idPengguna    = (int) ($_POST['id_pengguna'] ?? 0);
        $namaLengkap   = cleanInput($_POST['nama_lengkap'] ?? '');
        $requestedRole = cleanInput($_POST['role'] ?? '');

        if ($idPengguna <= 0) {
            setFlash('error', 'ID pengguna tidak valid.');
            redirect('pengguna.php');
        }

        // Ambil data target
        $getStmt = $pdo->prepare("SELECT id_pengguna, username, nama_lengkap, role FROM pengguna WHERE id_pengguna = ?");
        $getStmt->execute([$idPengguna]);
        $targetUser = $getStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            setFlash('error', 'Data pengguna tidak ditemukan.');
            redirect('pengguna.php');
        }

        $targetRole = $targetUser['role'];
        $isSelf = ($idPengguna === $callerId);

        // Aturan Keamanan Hirarki untuk Update:
        // 1. Akun superadmin tidak boleh diubah oleh admin lain
        if ($targetRole === 'superadmin' && !$isCallerSuperAdmin) {
            setFlash('error', 'Akses ditolak: Akun Pemilik Toko tidak dapat diubah oleh Administrator.');
            redirect('pengguna.php');
        }

        // 2. Akun sesama admin tidak boleh diubah oleh admin lain (hanya oleh superadmin atau dirinya sendiri)
        if ($targetRole === 'admin' && !$isCallerSuperAdmin && !$isSelf) {
            setFlash('error', 'Akses ditolak: Anda tidak memiliki wewenang untuk mengubah data sesama Administrator.');
            redirect('pengguna.php');
        }

        if ($namaLengkap === '') {
            setFlash('error', 'Nama lengkap pengguna wajib diisi.');
            redirect('pengguna.php');
        }

        if (mb_strlen($namaLengkap) > 100) {
            setFlash('error', 'Nama lengkap maksimal 100 karakter.');
            redirect('pengguna.php');
        }

        // Tentukan peran akhir
        $finalRole = $targetRole;
        if ($targetRole === 'superadmin') {
            // Peran superadmin permanen
            $finalRole = 'superadmin';
        } elseif ($isCallerSuperAdmin) {
            // Superadmin bebas menentukan peran target (admin atau kasir)
            if (in_array($requestedRole, ['admin', 'kasir'], true)) {
                $finalRole = $requestedRole;
            }
        } else {
            // Admin biasa tidak boleh mengubah peran siapapun
            $finalRole = $targetRole;
        }

        $updateStmt = $pdo->prepare("UPDATE pengguna SET nama_lengkap = ?, role = ? WHERE id_pengguna = ?");
        $updateStmt->execute([$namaLengkap, $finalRole, $idPengguna]);

        setFlash('success', "Data pengguna '{$targetUser['username']}' berhasil diperbarui.");
        redirect('pengguna.php');
    }

    // C. RESET / GANTI KATA SANDI
    if ($action === 'reset_password') {
        $idPengguna      = (int) ($_POST['id_pengguna'] ?? 0);
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword     = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($idPengguna <= 0) {
            setFlash('error', 'ID pengguna tidak valid.');
            redirect('pengguna.php');
        }

        $getStmt = $pdo->prepare("SELECT id_pengguna, username, role, password_hash FROM pengguna WHERE id_pengguna = ?");
        $getStmt->execute([$idPengguna]);
        $targetUser = $getStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            setFlash('error', 'Data pengguna tidak ditemukan.');
            redirect('pengguna.php');
        }

        $targetRole = $targetUser['role'];
        $isSelf = ($idPengguna === $callerId);

        // KASUS 1: Ganti Kata Sandi Akun Sendiri (Wajib Verifikasi Sandi Lama)
        if ($isSelf) {
            if ($currentPassword === '') {
                setFlash('error', 'Kata sandi saat ini (lama) wajib dimasukkan untuk verifikasi.');
                redirect('pengguna.php');
            }

            if (!password_verify($currentPassword, $targetUser['password_hash'])) {
                setFlash('error', 'Kata sandi saat ini (lama) yang Anda masukkan salah.');
                redirect('pengguna.php');
            }
        } 
        // KASUS 2: Reset Sandi Akun Orang Lain oleh Atasan
        else {
            // A. Tidak ada yang boleh mereset sandi Pemilik Toko (superadmin)
            if ($targetRole === 'superadmin') {
                setFlash('error', 'Akses ditolak: Kata sandi Pemilik Toko tidak dapat direset oleh pihak lain.');
                redirect('pengguna.php');
            }

            // B. Sesama admin dilarang saling mereset sandi
            if ($targetRole === 'admin' && !$isCallerSuperAdmin) {
                setFlash('error', 'Akses ditolak: Administrator tidak berhak mereset kata sandi sesama Administrator. Hubungi Pemilik Toko.');
                redirect('pengguna.php');
            }

            // C. Superadmin boleh mereset admin & kasir; Admin boleh mereset kasir
        }

        if (strlen($newPassword) < 6) {
            setFlash('error', 'Kata sandi baru minimal terdiri dari 6 karakter.');
            redirect('pengguna.php');
        }

        if ($newPassword !== $confirmPassword) {
            setFlash('error', 'Konfirmasi kata sandi baru tidak cocok.');
            redirect('pengguna.php');
        }

        $newHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 10]);
        $updateStmt = $pdo->prepare("UPDATE pengguna SET password_hash = ? WHERE id_pengguna = ?");
        $updateStmt->execute([$newHash, $idPengguna]);

        if ($isSelf) {
            setFlash('success', 'Kata sandi akun Anda berhasil diperbarui.');
        } else {
            setFlash('success', "Kata sandi untuk pengguna '{$targetUser['username']}' berhasil diatur ulang.");
        }
        redirect('pengguna.php');
    }

    // D. HAPUS PENGGUNA
    if ($action === 'delete') {
        $idPengguna = (int) ($_POST['id_pengguna'] ?? 0);

        if ($idPengguna <= 0) {
            setFlash('error', 'ID pengguna tidak valid.');
            redirect('pengguna.php');
        }

        // Proteksi: Tidak boleh menghapus akun yang sedang dipakai login
        if ($idPengguna === $callerId) {
            setFlash('error', 'Anda tidak dapat menghapus akun Anda sendiri yang sedang aktif digunakan.');
            redirect('pengguna.php');
        }

        $getStmt = $pdo->prepare("SELECT username, nama_lengkap, role FROM pengguna WHERE id_pengguna = ?");
        $getStmt->execute([$idPengguna]);
        $targetUser = $getStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            setFlash('error', 'Data pengguna tidak ditemukan.');
            redirect('pengguna.php');
        }

        $targetRole = $targetUser['role'];

        // 1. Akun Super Admin tidak boleh dihapus dalam kondisi apa pun
        if ($targetRole === 'superadmin') {
            setFlash('error', 'Akses ditolak: Akun Pemilik Toko tidak dapat dihapus dari sistem.');
            redirect('pengguna.php');
        }

        // 2. Admin biasa tidak boleh menghapus sesama admin
        if ($targetRole === 'admin' && !$isCallerSuperAdmin) {
            setFlash('error', 'Akses ditolak: Administrator tidak berhak menghapus akun sesama Administrator. Hubungi Pemilik Toko.');
            redirect('pengguna.php');
        }

        // 3. Cek Foreign Key: Apakah pengguna memiliki riwayat transaksi pembelian atau penjualan?
        $relBeli = (int) $pdo->query("SELECT COUNT(*) FROM pembelian WHERE id_pengguna = {$idPengguna}")->fetchColumn();
        $relJual = (int) $pdo->query("SELECT COUNT(*) FROM penjualan WHERE id_pengguna = {$idPengguna}")->fetchColumn();
        $totalRel = $relBeli + $relJual;

        if ($totalRel > 0) {
            setFlash('error', "Pengguna '{$targetUser['username']}' tidak dapat dihapus karena tercatat dalam {$totalRel} riwayat transaksi toko (Audit Trail).");
            redirect('pengguna.php');
        }

        $delStmt = $pdo->prepare("DELETE FROM pengguna WHERE id_pengguna = ?");
        $delStmt->execute([$idPengguna]);

        setFlash('success', "Pengguna '{$targetUser['username']}' ({$targetUser['nama_lengkap']}) berhasil dihapus.");
        redirect('pengguna.php');
    }
}

// =========================================================================
// 2. QUERY DAFTAR PENGGUNA
// =========================================================================
$searchQuery = cleanInput($_GET['q'] ?? '');

$sql = "SELECT id_pengguna, username, nama_lengkap, role, created_at, terakhir_login FROM pengguna";
$params = [];

if ($searchQuery !== '') {
    $sql .= " WHERE username LIKE ? OR nama_lengkap LIKE ?";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
}

// Urutkan superadmin paling atas, kemudian admin, lalu kasir
$sql .= " ORDER BY FIELD(role, 'superadmin', 'admin', 'kasir') ASC, id_pengguna ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarPengguna = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeMenu = 'pengguna';
$pageTitle = 'Manajemen Pengguna';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('user', '', 20) ?> Manajemen Pengguna &amp; Hak Akses</h1>
            <p>
                Kelola akun Pemilik Toko, Administrator/Manajer, dan Staf Kasir dengan pembatasan wewenang berjenjang (*Role Hierarchy*).
            </p>
        </div>
        <button type="button" class="btn" onclick="openCreateModal()">
            <?= icon('plus', '', 14) ?> Tambah Pengguna Baru
        </button>
    </div>

    <!-- Filter & Pencarian -->
    <div class="filter-bar">
        <form action="pengguna.php" method="GET" class="search-form">
            <input 
                type="text" 
                name="q" 
                class="search-input" 
                placeholder="Cari username atau nama staf..." 
                value="<?= e($searchQuery) ?>"
            >
            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('search', '', 13) ?> Cari</button>
            <?php if ($searchQuery !== ''): ?>
                <a href="pengguna.php" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <span style="font-size: 13px; color: var(--text-secondary);">
            Total: <strong><?= count($daftarPengguna) ?></strong> akun terdaftar
        </span>
    </div>

    <!-- Tabel Data Pengguna -->
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>Username</th>
                    <th>Nama Lengkap</th>
                    <th style="text-align: center;">Tingkatan Peran (*Role*)</th>
                    <th>Terakhir Login</th>
                    <th>Terdaftar</th>
                    <th style="text-align: center; width: 220px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarPengguna)): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; color: var(--text-secondary); padding: 30px;">
                            Tidak ada data pengguna yang ditemukan.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarPengguna as $idx => $u): ?>
                        <?php 
                            $targetId = (int) $u['id_pengguna'];
                            $targetRole = $u['role'];
                            $isSelf = ($targetId === $callerId);

                            // Label & badge peran
                            if ($targetRole === 'superadmin') {
                                $roleLabel = 'Pemilik Toko (Super Admin)';
                                $badgeStyle = 'background: #3B1B54; color: #F7F3FF; border: 1px solid #9873D0;';
                            } elseif ($targetRole === 'admin') {
                                $roleLabel = 'Administrator';
                                $badgeStyle = 'background: #EDE6F7; color: #4A2B70; border: 1px solid #D6CCE8;';
                            } else {
                                $roleLabel = 'Kasir / Staf';
                                $badgeStyle = 'background: #EAF8EE; color: #1E7E34; border: 1px solid #C3E6CB;';
                            }

                            // Aturan Izin Akses Tombol:
                            // 1. Izin Edit Data:
                            // - superadmin target: hanya superadmin caller (dirinya)
                            // - admin target: hanya superadmin caller atau admin caller yang bersangkutan (dirinya)
                            // - kasir target: superadmin & admin
                            $canEdit = false;
                            $editTooltip = '';
                            if ($targetRole === 'superadmin') {
                                $canEdit = $isSelf;
                                $editTooltip = $canEdit ? 'Ubah Nama Profil Anda' : 'Hanya Pemilik Toko yang berhak mengedit akun ini';
                            } elseif ($targetRole === 'admin') {
                                $canEdit = ($isCallerSuperAdmin || $isSelf);
                                $editTooltip = $canEdit ? 'Ubah Profil & Peran' : 'Hanya Pemilik Toko yang berhak mengedit sesama Administrator';
                            } else {
                                $canEdit = true;
                                $editTooltip = 'Ubah Profil & Peran Kasir';
                            }

                            // 2. Izin Reset Sandi:
                            // - self: selalu bisa (dengan memasukkan sandi lama)
                            // - target superadmin: dilarang bagi caller lain
                            // - target admin: hanya superadmin caller
                            // - target kasir: superadmin & admin
                            $canReset = false;
                            $resetTooltip = '';
                            if ($isSelf) {
                                $canReset = true;
                                $resetTooltip = 'Ganti Kata Sandi Akun Anda (Perlu Sandi Lama)';
                            } elseif ($targetRole === 'superadmin') {
                                $canReset = false;
                                $resetTooltip = 'Kata sandi Pemilik Toko tidak dapat direset oleh pihak lain';
                            } elseif ($targetRole === 'admin') {
                                $canReset = $isCallerSuperAdmin;
                                $resetTooltip = $canReset ? 'Reset Kata Sandi Administrator Ini' : 'Hanya Pemilik Toko yang berhak mereset sandi sesama Administrator';
                            } else {
                                $canReset = true;
                                $resetTooltip = 'Reset Kata Sandi Kasir Ini';
                            }

                            // 3. Izin Hapus Akun:
                            // - target self: dilarang
                            // - target superadmin: dilarang
                            // - target admin: hanya superadmin caller
                            // - target kasir: superadmin & admin
                            $canDelete = false;
                            $deleteTooltip = '';
                            if ($isSelf) {
                                $canDelete = false;
                                $deleteTooltip = 'Anda tidak dapat menghapus akun Anda sendiri yang sedang aktif';
                            } elseif ($targetRole === 'superadmin') {
                                $canDelete = false;
                                $deleteTooltip = 'Akun Pemilik Toko permanen dan tidak dapat dihapus';
                            } elseif ($targetRole === 'admin') {
                                $canDelete = $isCallerSuperAdmin;
                                $deleteTooltip = $canDelete ? 'Hapus Akun Administrator' : 'Hanya Pemilik Toko yang berhak menghapus akun Administrator';
                            } else {
                                $canDelete = true;
                                $deleteTooltip = 'Hapus Akun Kasir Ini';
                            }
                        ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong style="font-family: monospace; font-size: 13.5px; color: var(--primary-hover);">
                                    <?= e($u['username']) ?>
                                </strong>
                                <?php if ($isSelf): ?>
                                    <span style="font-size: 11px; background: rgba(152, 115, 208, 0.15); color: var(--primary-hover); padding: 2px 6px; border-radius: 4px; margin-left: 6px; font-weight: 600;">
                                        Akun Anda
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="font-weight: 500; color: var(--text-main);">
                                <?= e($u['nama_lengkap']) ?>
                            </td>
                            <td style="text-align: center;">
                                <span style="display: inline-block; padding: 3px 9px; border-radius: 6px; font-size: 11.5px; font-weight: 600; <?= $badgeStyle ?>">
                                    <?= $roleLabel ?>
                                </span>
                            </td>
                            <td style="font-size: 13px;">
                                <?php if (!empty($u['terakhir_login'])): ?>
                                    <span style="color: var(--primary-dark); font-weight: 600;">
                                        <?= formatTanggal($u['terakhir_login'], true) ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color: var(--text-muted); font-size: 12px; font-style: italic;">
                                        Belum pernah login
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="color: var(--text-secondary); font-size: 13px;">
                                <?= formatTanggal($u['created_at'], true) ?>
                            </td>
                            <td style="text-align: center;">
                                <div style="display: inline-flex; gap: 6px; align-items: center;">
                                    <!-- TOMBOL EDIT -->
                                    <?php if ($canEdit): ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-secondary btn-sm"
                                            onclick="openEditModal(
                                                <?= $targetId ?>,
                                                <?= htmlspecialchars(json_encode($u['username']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= htmlspecialchars(json_encode($u['nama_lengkap']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= htmlspecialchars(json_encode($targetRole), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= $isSelf ? 'true' : 'false' ?>,
                                                <?= $isCallerSuperAdmin ? 'true' : 'false' ?>
                                            )"
                                            title="<?= e($editTooltip) ?>"
                                        >
                                            <?= icon('edit', '', 13) ?> Edit
                                        </button>
                                    <?php else: ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-secondary btn-sm" 
                                            disabled 
                                            style="opacity: 0.35; cursor: not-allowed;" 
                                            title="<?= e($editTooltip) ?>"
                                        >
                                            <?= icon('edit', '', 13) ?> Edit
                                        </button>
                                    <?php endif; ?>

                                    <!-- TOMBOL RESET SANDI -->
                                    <?php if ($canReset): ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-secondary btn-sm"
                                            onclick="openResetPasswordModal(
                                                <?= $targetId ?>,
                                                <?= htmlspecialchars(json_encode($u['username']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= htmlspecialchars(json_encode($u['nama_lengkap']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= $isSelf ? 'true' : 'false' ?>
                                            )"
                                            title="<?= e($resetTooltip) ?>"
                                            style="color: var(--primary-hover);"
                                        >
                                            <?= icon('key', '', 13) ?> Sandi
                                        </button>
                                    <?php else: ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-secondary btn-sm" 
                                            disabled 
                                            style="opacity: 0.35; cursor: not-allowed;" 
                                            title="<?= e($resetTooltip) ?>"
                                        >
                                            <?= icon('key', '', 13) ?> Sandi
                                        </button>
                                    <?php endif; ?>

                                    <!-- TOMBOL HAPUS -->
                                    <?php if ($canDelete): ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-danger btn-sm"
                                            onclick="confirmDelete(
                                                <?= $targetId ?>,
                                                <?= htmlspecialchars(json_encode($u['username']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= htmlspecialchars(json_encode($u['nama_lengkap']), ENT_QUOTES, 'UTF-8') ?>
                                            )"
                                            title="<?= e($deleteTooltip) ?>"
                                        >
                                            <?= icon('delete', '', 13) ?>
                                        </button>
                                    <?php else: ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-danger btn-sm"
                                            disabled 
                                            style="opacity: 0.35; cursor: not-allowed;"
                                            title="<?= e($deleteTooltip) ?>"
                                        >
                                            <?= icon('delete', '', 13) ?>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL TAMBAH PENGGUNA                                                  -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalCreate">
    <div class="modal-dialog">
        <form action="pengguna.php?action=create" method="POST" autocomplete="off">
            <?= csrfField() ?>
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('plus', '', 15) ?> Tambah Pengguna Baru</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalCreate')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="create_username" class="form-label">Username <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="create_username" 
                        name="username" 
                        class="form-control" 
                        placeholder="Contoh: kasir1, budi_stok" 
                        required 
                        maxlength="30"
                        pattern="^[a-zA-Z0-9_]{3,30}$"
                        title="3–30 karakter huruf kecil, angka, atau garis bawah"
                    >
                    <small style="font-size: 11.5px; color: var(--text-muted); margin-top: 4px; display: block;">
                        Digunakan untuk login. Huruf kecil, angka, dan garis bawah (_) tanpa spasi.
                    </small>
                </div>

                <div class="form-group">
                    <label for="create_nama_lengkap" class="form-label">Nama Lengkap <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="create_nama_lengkap" 
                        name="nama_lengkap" 
                        class="form-control" 
                        placeholder="Contoh: Budi Santoso" 
                        required 
                        maxlength="100"
                    >
                </div>

                <div class="form-group">
                    <label for="create_role" class="form-label">Peran / Hak Akses <span style="color:var(--danger)">*</span></label>
                    <select id="create_role" name="role" class="form-control" required>
                        <option value="kasir" selected>Kasir / Staf (Transaksi Penjualan &amp; Cek Stok)</option>
                        <?php if ($isCallerSuperAdmin): ?>
                            <option value="admin">Administrator / Manajer (Akses Kelola Toko &amp; Inventaris)</option>
                        <?php endif; ?>
                    </select>
                    <?php if (!$isCallerSuperAdmin): ?>
                        <small style="font-size: 11.5px; color: var(--text-muted); margin-top: 4px; display: block;">
                            Hanya Pemilik Toko (Super Admin) yang berhak menambahkan akun Administrator baru.
                        </small>
                    <?php endif; ?>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="create_password" class="form-label">Kata Sandi Awal <span style="color:var(--danger)">*</span></label>
                        <input 
                            type="password" 
                            id="create_password" 
                            name="password" 
                            class="form-control" 
                            placeholder="Minimal 6 karakter" 
                            required 
                            minlength="6"
                        >
                    </div>
                    <div class="form-group">
                        <label for="create_confirm_password" class="form-label">Konfirmasi Kata Sandi <span style="color:var(--danger)">*</span></label>
                        <input 
                            type="password" 
                            id="create_confirm_password" 
                            name="confirm_password" 
                            class="form-control" 
                            placeholder="Ulangi kata sandi" 
                            required 
                            minlength="6"
                        >
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCreate')">Batal</button>
                <button type="submit" class="btn">Simpan Pengguna</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL EDIT DATA PENGGUNA                                               -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalEdit">
    <div class="modal-dialog">
        <form action="pengguna.php?action=update" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="edit_id" name="id_pengguna" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('edit', '', 15) ?> Edit Data Pengguna</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalEdit')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="edit_username" class="form-label">Username (Permanen)</label>
                    <input 
                        type="text" 
                        id="edit_username" 
                        class="form-control" 
                        disabled 
                        style="background: var(--surface-subtle); color: var(--text-muted); cursor: not-allowed;"
                    >
                </div>

                <div class="form-group">
                    <label for="edit_nama_lengkap" class="form-label">Nama Lengkap <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="edit_nama_lengkap" 
                        name="nama_lengkap" 
                        class="form-control" 
                        required 
                        maxlength="100"
                    >
                </div>

                <div class="form-group" id="edit_role_group">
                    <label for="edit_role" class="form-label">Peran / Hak Akses <span style="color:var(--danger)">*</span></label>
                    <select id="edit_role" name="role" class="form-control" required>
                        <option value="kasir">Kasir / Staf</option>
                        <option value="admin">Administrator</option>
                        <option value="superadmin" id="opt_superadmin" style="display:none;">Pemilik Toko (Super Admin)</option>
                    </select>
                    <small id="edit_role_note" style="display: none; font-size: 11.5px; color: var(--primary-hover); margin-top: 4px;"></small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalEdit')">Batal</button>
                <button type="submit" class="btn">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL RESET KATA SANDI (DILENGKAPI DUKUNGAN SANDI LAMA JIKA AKUN SENDIRI) -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalResetPassword">
    <div class="modal-dialog">
        <form action="pengguna.php?action=reset_password" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="reset_id" name="id_pengguna" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('key', '', 15) ?> Atur Kata Sandi Pengguna</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalResetPassword')">&times;</button>
            </div>
            <div class="modal-body">
                <p id="reset_desc_text" style="font-size: 13.5px; color: var(--text-secondary); margin-bottom: 14px;">
                    Atur ulang kata sandi untuk akun <strong id="reset_nama" style="color: var(--primary-dark);"></strong> (<code id="reset_username" style="color: var(--primary-hover);"></code>):
                </p>

                <!-- FIELD SANDI LAMA (HANYA DITAMPILKAN JIKA GANTI SANDI SENDIRI) -->
                <div class="form-group" id="group_current_password" style="display: none;">
                    <label for="reset_current_password" class="form-label">Kata Sandi Saat Ini (Lama) <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="password" 
                        id="reset_current_password" 
                        name="current_password" 
                        class="form-control" 
                        placeholder="Masukkan kata sandi lama Anda" 
                    >
                    <small style="font-size: 11.5px; color: var(--text-muted); margin-top: 4px; display: block;">
                        Wajib dimasukkan demi keamanan untuk membuktikan kepemilikan akun Anda.
                    </small>
                </div>

                <div class="form-group">
                    <label for="reset_new_password" class="form-label">Kata Sandi Baru <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="password" 
                        id="reset_new_password" 
                        name="new_password" 
                        class="form-control" 
                        placeholder="Minimal 6 karakter" 
                        required 
                        minlength="6"
                    >
                </div>

                <div class="form-group">
                    <label for="reset_confirm_password" class="form-label">Konfirmasi Kata Sandi Baru <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="password" 
                        id="reset_confirm_password" 
                        name="confirm_password" 
                        class="form-control" 
                        placeholder="Ulangi kata sandi baru" 
                        required 
                        minlength="6"
                    >
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalResetPassword')">Batal</button>
                <button type="submit" class="btn">Simpan Sandi Baru</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL KONFIRMASI HAPUS                                                 -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalDelete">
    <div class="modal-dialog">
        <form action="pengguna.php?action=delete" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="delete_id" name="id_pengguna" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('delete', '', 15) ?> Konfirmasi Penghapusan Akun</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalDelete')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14.5px; margin-bottom: 12px;">
                    Apakah Anda yakin ingin menghapus akun pengguna <strong id="delete_username" style="color: var(--danger);"></strong> (<span id="delete_nama"></span>)?
                </p>
                <div class="alert alert-warning" style="margin-bottom: 0;">
                    <?= icon('alert', '', 18) ?>
                    <div>
                        Akun yang sudah tercatat dalam riwayat transaksi kasir tidak dapat dihapus demi integritas data laporan toko (*Audit Trail*).
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalDelete')">Batal</button>
                <button type="submit" class="btn btn-danger">Hapus Akun</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('modalCreate').classList.add('active');
    document.getElementById('create_username').focus();
}

function openEditModal(id, username, namaLengkap, targetRole, isSelf, isCallerSuperAdmin) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_username').value = username;
    document.getElementById('edit_nama_lengkap').value = namaLengkap;
    
    const roleSelect = document.getElementById('edit_role');
    const roleNote = document.getElementById('edit_role_note');
    const optSuper = document.getElementById('opt_superadmin');

    if (targetRole === 'superadmin') {
        optSuper.style.display = 'block';
        roleSelect.value = 'superadmin';
        roleSelect.disabled = true;
        roleNote.textContent = 'Peran Pemilik Toko (Super Admin) bersifat permanen.';
        roleNote.style.display = 'block';
    } else {
        optSuper.style.display = 'none';
        roleSelect.value = targetRole;

        if (isCallerSuperAdmin) {
            // Superadmin bebas menentukan peran target (admin atau kasir)
            roleSelect.disabled = false;
            roleNote.style.display = 'none';
        } else {
            // Admin biasa tidak bisa mengubah peran
            roleSelect.disabled = true;
            roleNote.textContent = 'Hanya Pemilik Toko yang berhak mengubah tingkatan peran.';
            roleNote.style.display = 'block';
        }
    }
    
    document.getElementById('modalEdit').classList.add('active');
    document.getElementById('edit_nama_lengkap').focus();
}

function openResetPasswordModal(id, username, namaLengkap, isSelf) {
    document.getElementById('reset_id').value = id;
    document.getElementById('reset_username').textContent = username;
    document.getElementById('reset_nama').textContent = namaLengkap;
    document.getElementById('reset_new_password').value = '';
    document.getElementById('reset_confirm_password').value = '';

    const currentPassGroup = document.getElementById('group_current_password');
    const currentPassInput = document.getElementById('reset_current_password');
    const descText = document.getElementById('reset_desc_text');

    if (isSelf) {
        // Ganti sandi akun sendiri: wajib sandi lama
        currentPassGroup.style.display = 'block';
        currentPassInput.required = true;
        currentPassInput.value = '';
        descText.innerHTML = 'Ganti kata sandi untuk akun Anda sendiri (<strong>' + username + '</strong>):';
        document.getElementById('modalResetPassword').classList.add('active');
        currentPassInput.focus();
    } else {
        // Reset sandi bawahan: tidak perlu sandi lama bawahan
        currentPassGroup.style.display = 'none';
        currentPassInput.required = false;
        currentPassInput.value = '';
        descText.innerHTML = 'Atur ulang kata sandi baru untuk staf <strong>' + namaLengkap + '</strong> (<code>' + username + '</code>):';
        document.getElementById('modalResetPassword').classList.add('active');
        document.getElementById('reset_new_password').focus();
    }
}

function confirmDelete(id, username, namaLengkap) {
    document.getElementById('delete_id').value = id;
    document.getElementById('delete_username').textContent = username;
    document.getElementById('delete_nama').textContent = namaLengkap;
    document.getElementById('modalDelete').classList.add('active');
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('active');
}

window.addEventListener('click', function(e) {
    ['modalCreate', 'modalEdit', 'modalResetPassword', 'modalDelete'].forEach(function(modalId) {
        const el = document.getElementById(modalId);
        if (e.target === el) {
            closeModal(modalId);
        }
    });
});
</script>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
