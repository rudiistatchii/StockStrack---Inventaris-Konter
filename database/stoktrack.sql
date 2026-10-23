-- ========================================================
-- Database: stoktrack_db
-- Sistem Manajemen Inventaris Barang (StokTrack)
-- Mata Kuliah: Sistem Basis Data (SBD)
-- Standar: Normalisasi 3NF & ACID Compliant
-- ========================================================

CREATE DATABASE IF NOT EXISTS `stoktrack_db`
DEFAULT CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE `stoktrack_db`;

-- --------------------------------------------------------
-- 1. Tabel users (Admin & Pengguna Sistem)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id_user` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `nama_lengkap` VARCHAR(100) NOT NULL,
    `role` ENUM('admin', 'petugas') NOT NULL DEFAULT 'admin',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- 2. Tabel kategori (Kategori Barang)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `kategori` (
    `id_kategori` INT AUTO_INCREMENT PRIMARY KEY,
    `nama_kategori` VARCHAR(100) NOT NULL,
    `deskripsi` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- 3. Tabel supplier (Pemasok Barang Masuk)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `supplier` (
    `id_supplier` INT AUTO_INCREMENT PRIMARY KEY,
    `nama_supplier` VARCHAR(100) NOT NULL,
    `kontak` VARCHAR(30) NULL,
    `email` VARCHAR(100) NULL,
    `alamat` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- 4. Tabel barang (Master Data Barang & Informasi Stok)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `barang` (
    `id_barang` INT AUTO_INCREMENT PRIMARY KEY,
    `kode_barang` VARCHAR(50) NOT NULL UNIQUE,
    `nama_barang` VARCHAR(150) NOT NULL,
    `id_kategori` INT NOT NULL,
    `stok` INT NOT NULL DEFAULT 0,
    `satuan` VARCHAR(30) NOT NULL DEFAULT 'pcs',
    `harga_beli` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `harga_jual` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `stok_minimum` INT NOT NULL DEFAULT 5,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `chk_stok_non_negatif` CHECK (`stok` >= 0),
    CONSTRAINT `fk_barang_kategori`
        FOREIGN KEY (`id_kategori`) REFERENCES `kategori` (`id_kategori`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- 5. Tabel transaksi (Header Transaksi Masuk & Keluar)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `transaksi` (
    `id_transaksi` INT AUTO_INCREMENT PRIMARY KEY,
    `kode_transaksi` VARCHAR(50) NOT NULL UNIQUE,
    `jenis_transaksi` ENUM('masuk', 'keluar') NOT NULL,
    `tanggal` DATE NOT NULL,
    `id_supplier` INT NULL,
    `tujuan_penerima` VARCHAR(150) NULL,
    `id_user` INT NOT NULL,
    `keterangan` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_transaksi_supplier`
        FOREIGN KEY (`id_supplier`) REFERENCES `supplier` (`id_supplier`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_transaksi_user`
        FOREIGN KEY (`id_user`) REFERENCES `users` (`id_user`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- 6. Tabel detail_transaksi (Item yang Ditransaksikan)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `detail_transaksi` (
    `id_detail` INT AUTO_INCREMENT PRIMARY KEY,
    `id_transaksi` INT NOT NULL,
    `id_barang` INT NOT NULL,
    `jumlah` INT NOT NULL,
    `harga_satuan` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    CONSTRAINT `chk_jumlah_positif` CHECK (`jumlah` > 0),
    CONSTRAINT `fk_detail_transaksi`
        FOREIGN KEY (`id_transaksi`) REFERENCES `transaksi` (`id_transaksi`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_detail_barang`
        FOREIGN KEY (`id_barang`) REFERENCES `barang` (`id_barang`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- --------------------------------------------------------
-- 7. Trigger Otomatis Pembaruan Stok & Integritas Data
-- --------------------------------------------------------
DELIMITER $$

-- Trigger 1: Validasi sebelum barang keluar agar stok tidak minus
CREATE TRIGGER `trg_before_insert_detail_transaksi`
BEFORE INSERT ON `detail_transaksi`
FOR EACH ROW
BEGIN
    DECLARE v_jenis ENUM('masuk', 'keluar');
    DECLARE v_stok_tersedia INT;

    SELECT `jenis_transaksi` INTO v_jenis
    FROM `transaksi`
    WHERE `id_transaksi` = NEW.id_transaksi;

    IF v_jenis = 'keluar' THEN
        SELECT `stok` INTO v_stok_tersedia
        FROM `barang`
        WHERE `id_barang` = NEW.id_barang;

        IF v_stok_tersedia < NEW.jumlah THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Transaksi gagal: Jumlah barang keluar melebihi stok yang tersedia!';
        END IF;
    END IF;
END$$

-- Trigger 2: Otomatis tambah/kurang stok saat item transaksi ditambahkan
CREATE TRIGGER `trg_after_insert_detail_transaksi`
AFTER INSERT ON `detail_transaksi`
FOR EACH ROW
BEGIN
    DECLARE v_jenis ENUM('masuk', 'keluar');
    
    SELECT `jenis_transaksi` INTO v_jenis
    FROM `transaksi`
    WHERE `id_transaksi` = NEW.id_transaksi;

    IF v_jenis = 'masuk' THEN
        UPDATE `barang`
        SET `stok` = `stok` + NEW.jumlah
        WHERE `id_barang` = NEW.id_barang;
    ELSEIF v_jenis = 'keluar' THEN
        UPDATE `barang`
        SET `stok` = `stok` - NEW.jumlah
        WHERE `id_barang` = NEW.id_barang;
    END IF;
END$$

-- Trigger 3: Otomatis sinkronisasi stok jika kuantitas transaksi di-edit
CREATE TRIGGER `trg_after_update_detail_transaksi`
AFTER UPDATE ON `detail_transaksi`
FOR EACH ROW
BEGIN
    DECLARE v_jenis ENUM('masuk', 'keluar');
    DECLARE selisih INT;

    SELECT `jenis_transaksi` INTO v_jenis
    FROM `transaksi`
    WHERE `id_transaksi` = NEW.id_transaksi;

    SET selisih = NEW.jumlah - OLD.jumlah;

    IF v_jenis = 'masuk' THEN
        UPDATE `barang`
        SET `stok` = `stok` + selisih
        WHERE `id_barang` = NEW.id_barang;
    ELSEIF v_jenis = 'keluar' THEN
        UPDATE `barang`
        SET `stok` = `stok` - selisih
        WHERE `id_barang` = NEW.id_barang;
    END IF;
END$$

-- Trigger 4: Rollback stok saat item transaksi dibatalkan / dihapus
CREATE TRIGGER `trg_after_delete_detail_transaksi`
AFTER DELETE ON `detail_transaksi`
FOR EACH ROW
BEGIN
    DECLARE v_jenis ENUM('masuk', 'keluar');
    
    SELECT `jenis_transaksi` INTO v_jenis
    FROM `transaksi`
    WHERE `id_transaksi` = OLD.id_transaksi;

    IF v_jenis = 'masuk' THEN
        UPDATE `barang`
        SET `stok` = `stok` - OLD.jumlah
        WHERE `id_barang` = OLD.id_barang;
    ELSEIF v_jenis = 'keluar' THEN
        UPDATE `barang`
        SET `stok` = `stok` + OLD.jumlah
        WHERE `id_barang` = OLD.id_barang;
    END IF;
END$$

DELIMITER ;

-- --------------------------------------------------------
-- 8. View untuk Laporan Stok & Ringkasan Transaksi
-- --------------------------------------------------------
CREATE OR REPLACE VIEW `vw_laporan_stok` AS
SELECT 
    b.`id_barang`,
    b.`kode_barang`,
    b.`nama_barang`,
    k.`nama_kategori`,
    b.`stok`,
    b.`satuan`,
    b.`harga_beli`,
    b.`harga_jual`,
    (b.`stok` * b.`harga_beli`) AS `total_nilai_aset`,
    b.`stok_minimum`,
    CASE 
        WHEN b.`stok` <= 0 THEN 'Habis'
        WHEN b.`stok` <= b.`stok_minimum` THEN 'Menipis'
        ELSE 'Aman'
    END AS `status_stok`
FROM `barang` b
JOIN `kategori` k ON b.`id_kategori` = k.`id_kategori`;

-- --------------------------------------------------------
-- 9. Data Awal (Seeding untuk Pengujian)
-- --------------------------------------------------------
-- Password default: 'admin123' (hash bcrypt)
INSERT INTO `users` (`id_user`, `username`, `password`, `nama_lengkap`, `role`) VALUES
(1, 'admin', '$2y$10$4yK2Q1h9a6E5o5Wv2C4t8O2b7g3u1r9Z4w8y0v2x1m6p4k8j2a9be', 'Administrator StokTrack', 'admin')
ON DUPLICATE KEY UPDATE `username` = `username`;

INSERT INTO `kategori` (`id_kategori`, `nama_kategori`, `deskripsi`) VALUES
(1, 'Elektronik', 'Peralatan dan perangkat elektronik'),
(2, 'Alat Tulis Kantor', 'Perlengkapan alat tulis kantor (ATK)'),
(3, 'Perkakas', 'Peralatan mekanik dan perkakas kerja')
ON DUPLICATE KEY UPDATE `nama_kategori` = `nama_kategori`;

INSERT INTO `supplier` (`id_supplier`, `nama_supplier`, `kontak`, `email`, `alamat`) VALUES
(1, 'PT Sinar Maju Jaya', '081234567890', 'info@sinarmaju.com', 'Jl. Sudirman No. 45, Jakarta'),
(2, 'CV Abadi Sentosa', '089876543210', 'sales@abadisentosa.com', 'Jl. Merdeka No. 12, Surabaya')
ON DUPLICATE KEY UPDATE `nama_supplier` = `nama_supplier`;

INSERT INTO `barang` (`id_barang`, `kode_barang`, `nama_barang`, `id_kategori`, `stok`, `satuan`, `harga_beli`, `harga_jual`, `stok_minimum`) VALUES
(1, 'BRG-ELK-001', 'Mouse Optik Wireless', 1, 25, 'unit', 65000.00, 95000.00, 5),
(2, 'BRG-ELK-002', 'Keyboard Mekanikal TKL', 1, 10, 'unit', 250000.00, 350000.00, 3),
(3, 'BRG-ATK-001', 'Kertas HVS A4 80gr', 2, 50, 'rim', 45000.00, 55000.00, 10),
(4, 'BRG-ATK-002', 'Pulpen Gel Hitam 0.5', 2, 120, 'box', 15000.00, 22000.00, 20)
ON DUPLICATE KEY UPDATE `kode_barang` = `kode_barang`;
