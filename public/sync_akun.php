<?php
/**
 * Helper Sinkronisasi Akun & Struktur Database Otomatis
 * StokTrack - Sistem Manajemen Inventaris
 *
 * KRITERIA KEAMANAN:
 * 1. Hanya dapat diakses saat APP_ENV === 'development'.
 *    Pada lingkungan 'production', akses otomatis ditolak (HTTP 403).
 * 2. Eksekusi reset/sinkronisasi hanya diproses melalui method POST
 *    dengan token CSRF yang valid agar tidak tereksekusi otomatis saat URL dibuka.
 */

define('STOKTRACK_ROOT', dirname(__DIR__));
require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';

// Proteksi Keamanan: Blokir akses jika bukan mode development
if (APP_ENV !== 'development') {
    http_response_code(403);
    renderView('errors/403.php', [
        'pesan' => 'Utilitas sinkronisasi akun telah dinonaktifkan di lingkungan produksi demi keamanan sistem.'
    ]);
    exit;
}

initSession();

$messages = [];
$executed = false;
$success = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        $executed = true;
        $success = false;
        $messages[] = 'Token keamanan formulir tidak valid atau kedaluwarsa. Silakan muat ulang halaman dan coba lagi.';
    } else {
        $executed = true;
        try {
            $pdo = getDbConnection();

            // 1. Periksa dan tambahkan kolom 'role' jika belum ada
            $stmtRole = $pdo->query("SHOW COLUMNS FROM pengguna LIKE 'role'");
            $colRole = $stmtRole->fetch();

            if (!$colRole) {
                $pdo->exec("ALTER TABLE pengguna ADD COLUMN role ENUM('superadmin', 'admin', 'kasir') NOT NULL DEFAULT 'kasir' AFTER nama_lengkap");
                $messages[] = "Kolom 'role' berhasil ditambahkan ke tabel pengguna.";
            } else {
                $pdo->exec("ALTER TABLE pengguna MODIFY COLUMN role ENUM('superadmin', 'admin', 'kasir') NOT NULL DEFAULT 'kasir'");
                $messages[] = "Kolom 'role' sudah siap (superadmin, admin, kasir).";
            }

            // 2. Periksa dan tambahkan kolom 'terakhir_login' jika belum ada
            $stmtLogin = $pdo->query("SHOW COLUMNS FROM pengguna LIKE 'terakhir_login'");
            $colLogin = $stmtLogin->fetch();

            if (!$colLogin) {
                $pdo->exec("ALTER TABLE pengguna ADD COLUMN terakhir_login DATETIME NULL DEFAULT NULL AFTER created_at");
                $messages[] = "Kolom 'terakhir_login' berhasil ditambahkan ke tabel pengguna.";
            } else {
                $messages[] = "Kolom 'terakhir_login' sudah ada.";
            }

            // 3. Pastikan tabel log_stok tersedia
            require_once STOKTRACK_ROOT . '/app/helpers/stock_log.php';
            ensureStockLogTable($pdo);
            $messages[] = "Tabel audit log mutasi stok ('log_stok') siap digunakan.";

            // 4. Reset password akun firman ke 'admin123'
            $validHash = '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2'; // Hash untuk admin123

            $stmtFirman = $pdo->prepare("SELECT id_pengguna FROM pengguna WHERE username = 'firman'");
            $stmtFirman->execute();
            $userFirman = $stmtFirman->fetch();

            if ($userFirman) {
                $stmtUpd = $pdo->prepare("UPDATE pengguna SET password_hash = ?, role = 'superadmin' WHERE username = 'firman'");
                $stmtUpd->execute([$validHash]);
                $messages[] = "Akun 'firman' berhasil diatur: Password = admin123, Role = Super Admin.";
            } else {
                $stmtIns = $pdo->prepare("INSERT INTO pengguna (username, password_hash, nama_lengkap, role) VALUES ('firman', ?, 'Firman', 'superadmin')");
                $stmtIns->execute([$validHash]);
                $messages[] = "Akun 'firman' berhasil dibuat: Password = admin123, Role = Super Admin.";
            }

            // 5. Pastikan akun admin juga siap
            $stmtAdmin = $pdo->prepare("SELECT id_pengguna FROM pengguna WHERE username = 'admin'");
            $stmtAdmin->execute();
            $userAdmin = $stmtAdmin->fetch();

            if ($userAdmin) {
                $stmtUpdAdmin = $pdo->prepare("UPDATE pengguna SET password_hash = ?, role = 'admin' WHERE username = 'admin'");
                $stmtUpdAdmin->execute([$validHash]);
                $messages[] = "Akun 'admin' berhasil disinkronkan: Password = admin123, Role = Admin.";
            } else {
                $stmtInsAdmin = $pdo->prepare("INSERT INTO pengguna (username, password_hash, nama_lengkap, role) VALUES ('admin', ?, 'Administrator', 'admin')");
                $stmtInsAdmin->execute([$validHash]);
                $messages[] = "Akun 'admin' berhasil dibuat: Password = admin123, Role = Admin.";
            }

            regenerateCsrfToken();

        } catch (Throwable $e) {
            $success = false;
            $messages[] = "Error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sinkronisasi Akun - StokTrack</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #F8F5FE;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            padding: 20px;
            color: #292333;
        }
        .box {
            background: #fff;
            padding: 32px;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(111, 66, 193, 0.1);
            max-width: 520px;
            width: 100%;
            border: 1px solid #E9D5FF;
        }
        h2 { margin-top: 0; color: #4C1D95; font-size: 20px; }
        ul { padding-left: 20px; color: #374151; font-size: 14px; line-height: 1.6; }
        .btn {
            display: inline-block;
            background: #6D28D9;
            color: #fff;
            padding: 12px 24px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            font-size: 14px;
            margin-top: 18px;
            text-align: center;
            border: none;
            cursor: pointer;
            width: 100%;
            box-sizing: border-box;
        }
        .btn:hover { background: #5B21B6; }
        .btn-secondary {
            background: #F0EAF8;
            color: #2B1748;
            border: 1px solid #E2D7F0;
            margin-top: 10px;
        }
        .btn-secondary:hover { background: #E4D8F3; }
        .badge {
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 700;
            display: inline-block;
            margin-bottom: 14px;
        }
        .success-badge { background: #ECFDF5; color: #065F46; border: 1px solid #A7F3D0; }
        .error-badge { background: #FEF2F2; color: #991B1B; border: 1px solid #FECACA; }
        .dev-badge { background: #F4EFFF; color: #532F8C; border: 1px solid #DDD0F5; }
    </style>
</head>
<body>
    <div class="box">
        <?php if (!$executed): ?>
            <div class="badge dev-badge">MODE DEVELOPMENT</div>
            <h2>Sinkronisasi Database &amp; Akun Bawaan</h2>
            <p style="color: #524A60; font-size: 14px; line-height: 1.5;">
                Gunakan utilitas ini hanya pada lingkungan lokal (Laragon) setelah melakukan import ulang SQL atau clone repositori baru untuk memastikan struktur tabel serta akun default siap digunakan:
            </p>
            <ul>
                <li>Melengkapi kolom <code>role</code> &amp; <code>terakhir_login</code> pada tabel <code>pengguna</code></li>
                <li>Memastikan tabel audit <code>log_stok</code> tersedia</li>
                <li>Mengatur ulang kata sandi akun <strong>firman</strong> (Super Admin) dan <strong>admin</strong> (Admin) menjadi <code>admin123</code></li>
            </ul>
            <form method="POST" action="sync_akun.php">
                <?= csrfField() ?>
                <button type="submit" class="btn">Jalankan Sinkronisasi Sekarang</button>
            </form>
            <a href="login.php" class="btn btn-secondary">Kembali ke Halaman Login</a>
        <?php elseif ($success): ?>
            <div class="badge success-badge">Sinkronisasi Berhasil</div>
            <h2>Database &amp; Akun Siap Digunakan!</h2>
            <p style="color: #524A60; font-size: 14px;">Struktur tabel telah diperbarui dan kredensial login telah disinkronkan:</p>
            <ul>
                <?php foreach ($messages as $msg): ?>
                    <li><?= e($msg) ?></li>
                <?php endforeach; ?>
            </ul>
            <div style="background: #FAF5FF; border: 1px dashed #C084FC; padding: 14px; border-radius: 8px; margin-top: 16px;">
                <p style="margin: 0; font-size: 13px; color: #581C87;"><strong>Kredensial Login:</strong></p>
                <p style="margin: 4px 0 0 0; font-size: 13px; color: #292333;">Username: <strong>firman</strong> (atau <strong>admin</strong>)<br>Password: <strong>admin123</strong></p>
            </div>
            <a href="login.php" class="btn">Ke Halaman Login Sekarang &rarr;</a>
        <?php else: ?>
            <div class="badge error-badge">Terjadi Kesalahan</div>
            <h2>Gagal Sinkronisasi Database</h2>
            <ul>
                <?php foreach ($messages as $msg): ?>
                    <li><?= e($msg) ?></li>
                <?php endforeach; ?>
            </ul>
            <a href="sync_akun.php" class="btn btn-secondary">Coba Lagi</a>
        <?php endif; ?>
    </div>
</body>
</html>
