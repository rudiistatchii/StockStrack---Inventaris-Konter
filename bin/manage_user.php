<?php
/**
 * CLI Utility: Manajemen Akun Pengguna StokTrack
 * 
 * Skrip ini HANYA dapat dijalankan melalui terminal/CLI untuk keperluan administratif,
 * tanpa menampilkan password mentah atau hash ke antarmuka publik/browser.
 *
 * Penggunaan:
 *   php bin/manage_user.php status
 *   php bin/manage_user.php set-password <username> [--password=<password>] [--force]
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Akses Ditolak: Skrip ini hanya dapat dijalankan melalui CLI/Terminal.\n";
    exit(1);
}

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/database.php';

function printBanner(): void
{
    echo "========================================================\n";
    echo "  StokTrack - CLI User Account Management Utility\n";
    echo "========================================================\n";
}

function showHelp(): void
{
    printBanner();
    echo "Perintah yang tersedia:\n";
    echo "  php bin/manage_user.php status\n";
    echo "      Memeriksa status akun dan kesiapan password hash tanpa membocorkan hash.\n\n";
    echo "  php bin/manage_user.php set-password <username> [--password=<pass>] [--force]\n";
    echo "      Mengatur atau memperbarui password pengguna secara aman.\n";
    echo "========================================================\n";
}

try {
    $pdo = getDbConnection();
} catch (Exception $e) {
    echo "[ERROR] Gagal terhubung ke database: " . $e->getMessage() . "\n";
    exit(1);
}

$action = $argv[1] ?? 'help';

switch ($action) {
    case 'status':
        printBanner();
        $targetUser = $argv[2] ?? null;

        if ($targetUser) {
            $stmt = $pdo->prepare("SELECT id_pengguna, username, nama_lengkap, password_hash, created_at FROM pengguna WHERE username = ?");
            $stmt->execute([$targetUser]);
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->query("SELECT id_pengguna, username, nama_lengkap, password_hash, created_at FROM pengguna ORDER BY id_pengguna ASC");
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        if (empty($users)) {
            echo "Tidak ada data pengguna ditemukan.\n";
            exit(0);
        }

        echo sprintf("%-4s | %-15s | %-20s | %-25s\n", "ID", "Username", "Nama Lengkap", "Status Keamanan Hash");
        echo str_repeat("-", 72) . "\n";

        foreach ($users as $u) {
            $hash = $u['password_hash'];
            $isPlaceholder = ($hash === '$2y$10$GANTI_DENGAN_HASH_DARI_PHP_PASSWORD_HASH');
            $hashInfo = password_get_info($hash);
            
            if ($isPlaceholder) {
                $status = "[PERLU DIATUR] Placeholder DDL";
            } elseif ($hashInfo['algo'] !== null && $hashInfo['algo'] !== 0) {
                $status = "[SIAP] Bcrypt Valid";
            } else {
                $status = "[INVALID] Format tidak dikenal";
            }

            echo sprintf("%-4d | %-15s | %-20s | %-25s\n", 
                $u['id_pengguna'], 
                $u['username'], 
                $u['nama_lengkap'], 
                $status
            );
        }
        echo str_repeat("-", 72) . "\n";
        echo "Catatan: Nilai password mentah dan hash tidak pernah ditampilkan.\n";
        break;

    case 'set-password':
        printBanner();
        $username = $argv[2] ?? null;
        if (!$username) {
            echo "[ERROR] Masukkan username. Contoh: php bin/manage_user.php set-password firman\n";
            exit(1);
        }

        // Cek apakah user ada di database
        $stmt = $pdo->prepare("SELECT id_pengguna, username, nama_lengkap, password_hash FROM pengguna WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            echo "[ERROR] Pengguna dengan username '{$username}' tidak ditemukan di database.\n";
            exit(1);
        }

        // Parsing opsi --password=... dan --force
        $rawPassword = null;
        $force = false;

        for ($i = 3; $i < count($argv); $i++) {
            $arg = $argv[$i];
            if (str_starts_with($arg, '--password=')) {
                $rawPassword = substr($arg, 11);
            } elseif ($arg === '--force') {
                $force = true;
            }
        }

        // Periksa apakah user sudah memiliki password bcrypt aktif
        $currentHash = $user['password_hash'];
        $isPlaceholder = ($currentHash === '$2y$10$GANTI_DENGAN_HASH_DARI_PHP_PASSWORD_HASH');
        $hashInfo = password_get_info($currentHash);
        $hasActivePassword = (!$isPlaceholder && $hashInfo['algo'] !== null && $hashInfo['algo'] !== 0);

        if ($hasActivePassword && !$force) {
            echo "[PERINGATAN] Akun '{$username}' sudah memiliki password aktif.\n";
            echo "Ketik 'ya' untuk menyetujui perubahan password: ";
            $handle = fopen("php://stdin", "r");
            $confirmation = trim(fgets($handle));
            if (strtolower($confirmation) !== 'ya') {
                echo "[BATAL] Perubahan password dibatalkan tanpa mengubah data.\n";
                exit(0);
            }
        }

        // Jika password belum diberikan via argumen, minta input
        if ($rawPassword === null || $rawPassword === '') {
            echo "Masukkan password baru untuk '{$username}': ";
            $handle = fopen("php://stdin", "r");
            $rawPassword = trim(fgets($handle));

            echo "Konfirmasi password baru: ";
            $confirmPassword = trim(fgets($handle));

            if ($rawPassword !== $confirmPassword) {
                echo "[ERROR] Konfirmasi password tidak cocok. Pembatalan dilakukan.\n";
                exit(1);
            }
        }

        if (strlen($rawPassword) < 6) {
            echo "[ERROR] Password minimal harus terdiri dari 6 karakter.\n";
            exit(1);
        }

        // Buat hash baru dengan algoritma BCRYPT native
        $newHash = password_hash($rawPassword, PASSWORD_BCRYPT, ['cost' => 10]);

        // Simpan ke database via Prepared Statement
        $updateStmt = $pdo->prepare("UPDATE pengguna SET password_hash = ? WHERE username = ?");
        $updateStmt->execute([$newHash, $username]);

        echo "\n[SUKSES] Password untuk pengguna '{$username}' berhasil diperbarui!\n";
        echo "Keamanan: Password disimpan sebagai BCRYPT hash. Teks biasa tidak disimpan.\n";
        break;

    default:
        showHelp();
        break;
}
