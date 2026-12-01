<?php
/**
 * Helper Audit Trail / Kartu Stok (Log Mutasi Stok)
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 *
 * Mencatat setiap pergerakan stok fisik (Stok Awal, Penyesuaian Manual,
 * Pembelian, Pembatalan Pembelian, Penjualan, Pembatalan Penjualan)
 * agar pemilik toko dapat mengaudit selisih stok secara transparan.
 */

defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(dirname(__DIR__)));

/**
 * Pastikan tabel log_stok tersedia (idempoten, dijalankan di luar transaksi aktif).
 */
function ensureStockLogTable(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS log_stok (
            id_log        INT          NOT NULL AUTO_INCREMENT,
            id_varian     INT          NULL,
            id_pengguna   INT          NULL,
            kode_varian   VARCHAR(30)  NOT NULL,
            nama_produk   VARCHAR(255) NOT NULL,
            jenis_mutasi  ENUM('stok_awal', 'penyesuaian', 'pembelian', 'batal_pembelian', 'penjualan', 'batal_penjualan') NOT NULL,
            stok_sebelum  INT          NOT NULL,
            perubahan     INT          NOT NULL,
            stok_sesudah  INT          NOT NULL,
            referensi     VARCHAR(60)  NULL,
            keterangan    TEXT         NULL,
            created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id_log),
            INDEX idx_log_varian (id_varian),
            INDEX idx_log_pengguna (id_pengguna),
            INDEX idx_log_tanggal (created_at),
            CONSTRAINT fk_log_varian
                FOREIGN KEY (id_varian) REFERENCES varian_barang (id_varian)
                ON UPDATE CASCADE ON DELETE SET NULL,
            CONSTRAINT fk_log_pengguna
                FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna)
                ON UPDATE CASCADE ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='Audit trail riwayat perubahan stok fisik barang'
    ");

    $checked = true;
}

/**
 * Catat log perubahan stok ke tabel log_stok.
 */
function recordStockLog(
    PDO $pdo,
    ?int $idVarian,
    ?int $idPengguna,
    string $kodeVarian,
    string $namaProduk,
    string $jenisMutasi,
    int $stokSebelum,
    int $stokSesudah,
    ?string $referensi = null,
    ?string $keterangan = null
): void {
    $perubahan = $stokSesudah - $stokSebelum;

    $stmt = $pdo->prepare("
        INSERT INTO log_stok (
            id_varian, id_pengguna, kode_varian, nama_produk,
            jenis_mutasi, stok_sebelum, perubahan, stok_sesudah,
            referensi, keterangan
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $idVarian,
        $idPengguna,
        mb_substr($kodeVarian, 0, 30),
        mb_substr($namaProduk, 0, 255),
        $jenisMutasi,
        $stokSebelum,
        $perubahan,
        $stokSesudah,
        $referensi !== null ? mb_substr($referensi, 0, 60) : null,
        $keterangan
    ]);
}
