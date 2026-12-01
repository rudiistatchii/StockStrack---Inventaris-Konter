<?php
/**
 * Modul Profil & Ganti Kata Sandi Mandiri
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 *
 * Dapat diakses oleh seluruh pengguna yang login (Pemilik Toko, Admin, maupun Kasir)
 * untuk memperbarui nama lengkap profil dan mengganti kata sandi akunnya sendiri.
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

requireAuth('login.php');

$currentUser = getCurrentUser();
$userId = (int) ($currentUser['id_pengguna'] ?? 0);
$pdo = getDbConnection();
$action = $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.');
        redirect('profil.php');
    }

    if ($action === 'update_profile') {
        $namaLengkap = cleanInput($_POST['nama_lengkap'] ?? '');
        if ($namaLengkap === '') {
            setFlash('error', 'Nama lengkap tidak boleh kosong.');
            redirect('profil.php');
        }
        if (mb_strlen($namaLengkap) > 100) {
            setFlash('error', 'Nama lengkap maksimal 100 karakter.');
            redirect('profil.php');
        }

        $stmt = $pdo->prepare("UPDATE pengguna SET nama_lengkap = ? WHERE id_pengguna = ?");
        $stmt->execute([$namaLengkap, $userId]);

        $_SESSION['nama_lengkap'] = $namaLengkap;
        setFlash('success', 'Nama profil akun Anda berhasil diperbarui.');
        redirect('profil.php');
    }

    if ($action === 'change_password') {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword     = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            setFlash('error', 'Seluruh kolom kata sandi wajib diisi.');
            redirect('profil.php');
        }

        $stmt = $pdo->prepare("SELECT password_hash FROM pengguna WHERE id_pengguna = ?");
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();

        if (!$hash || !password_verify($currentPassword, $hash)) {
            setFlash('error', 'Kata sandi saat ini tidak cocok.');
            redirect('profil.php');
        }

        if (strlen($newPassword) < 6) {
            setFlash('error', 'Kata sandi baru minimal 6 karakter.');
            redirect('profil.php');
        }

        if ($newPassword !== $confirmPassword) {
            setFlash('error', 'Konfirmasi kata sandi baru tidak cocok.');
            redirect('profil.php');
        }

        $newHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 10]);
        $upd = $pdo->prepare("UPDATE pengguna SET password_hash = ? WHERE id_pengguna = ?");
        $upd->execute([$newHash, $userId]);

        regenerateCsrfToken();
        setFlash('success', 'Kata sandi akun Anda berhasil diubah.');
        redirect('profil.php');
    }
}

$stmtUser = $pdo->prepare("SELECT id_pengguna, username, nama_lengkap, role, created_at, terakhir_login FROM pengguna WHERE id_pengguna = ?");
$stmtUser->execute([$userId]);
$userData = $stmtUser->fetch(PDO::FETCH_ASSOC);

if (!$userData) {
    clearAuthUser();
    redirect('login.php');
}

$roleText = 'Kasir / Staf';
if ($userData['role'] === 'superadmin') {
    $roleText = 'Pemilik Toko (Super Admin)';
} elseif ($userData['role'] === 'admin') {
    $roleText = 'Administrator';
}

$activeMenu = 'profil';
$pageTitle = 'Profil & Kata Sandi';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('user', '', 20) ?> Profil Akun &amp; Kata Sandi</h1>
            <p>Kelola informasi profil Anda serta ganti kata sandi secara mandiri untuk menjaga keamanan akun.</p>
        </div>
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px;">
        <!-- KARTU INFORMASI PROFIL -->
        <div style="border: 1px solid var(--border-color); border-radius: var(--radius); padding: 20px; background: #FFFFFF;">
            <h2 style="font-size: 16px; color: var(--primary-dark); margin-bottom: 14px; display: flex; align-items: center; gap: 8px;">
                <?= icon('user', '', 17) ?> Informasi Profil
            </h2>

            <form action="profil.php?action=update_profile" method="POST">
                <?= csrfField() ?>
                <div class="form-group">
                    <label class="form-label">Username</label>
                    <input type="text" class="form-control" value="<?= e($userData['username']) ?>" readonly style="background: #F4F1FA; font-family: monospace; font-weight: 600;">
                </div>

                <div class="form-group">
                    <label class="form-label">Peran / Hak Akses</label>
                    <input type="text" class="form-control" value="<?= e($roleText) ?>" readonly style="background: #F4F1FA; font-weight: 600;">
                </div>

                <div class="form-group">
                    <label for="profil_nama" class="form-label">Nama Lengkap <span style="color: var(--danger);">*</span></label>
                    <input type="text" id="profil_nama" name="nama_lengkap" class="form-control" value="<?= e($userData['nama_lengkap']) ?>" required maxlength="100">
                </div>

                <div style="font-size: 12.5px; color: var(--text-secondary); margin-bottom: 16px;">
                    Terakhir login: <strong><?= $userData['terakhir_login'] ? formatTanggal($userData['terakhir_login'], true) : '-' ?></strong>
                </div>

                <button type="submit" class="btn"><?= icon('check', '', 15) ?> Simpan Perubahan Profil</button>
            </form>
        </div>

        <!-- KARTU GANTI KATA SANDI -->
        <div style="border: 1px solid var(--border-color); border-radius: var(--radius); padding: 20px; background: #FFFFFF;">
            <h2 style="font-size: 16px; color: var(--primary-dark); margin-bottom: 14px; display: flex; align-items: center; gap: 8px;">
                <?= icon('key', '', 17) ?> Ganti Kata Sandi
            </h2>

            <form action="profil.php?action=change_password" method="POST" autocomplete="off">
                <?= csrfField() ?>
                <div class="form-group">
                    <label for="current_password" class="form-label">Kata Sandi Saat Ini <span style="color: var(--danger);">*</span></label>
                    <input type="password" id="current_password" name="current_password" class="form-control" placeholder="Masukkan kata sandi lama" required>
                </div>

                <div class="form-group">
                    <label for="new_password" class="form-label">Kata Sandi Baru (Min. 6 karakter) <span style="color: var(--danger);">*</span></label>
                    <input type="password" id="new_password" name="new_password" class="form-control" placeholder="Minimal 6 karakter" minlength="6" required>
                </div>

                <div class="form-group">
                    <label for="confirm_password" class="form-label">Konfirmasi Kata Sandi Baru <span style="color: var(--danger);">*</span></label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control" placeholder="Ulangi kata sandi baru" minlength="6" required>
                </div>

                <button type="submit" class="btn btn-secondary"><?= icon('lock', '', 15) ?> Perbarui Kata Sandi</button>
            </form>
        </div>
    </div>
</div>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
