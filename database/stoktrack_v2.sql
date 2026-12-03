-- ============================================================
-- StokTrack v2.2 — Database Setup, Fitur Lanjutan & Data Seeding
-- Sistem Manajemen Inventaris Konter HP & Aksesoris (SBD-01)
-- Pemilik: Firman
-- Kompatibel: MySQL 8.0+ / MariaDB 10.3+ (Laragon)
--
-- Mencakup:
--   • 11 Tabel Relasional + PK, FK (ON UPDATE/DELETE), UNIQUE, CHECK, DEFAULT, GENERATED
--   • 3 Database Views (gabungan >= 3 tabel)
--   • 2 Stored Functions (DETERMINISTIC NO SQL)
--   • 2 Stored Procedures (Rekap Agregasi & Restok)
--   • 2 Triggers (Validasi Stok Detail Penjualan & Audit Perubahan Harga)
--   • 15–20 Baris Data Sampel (Data Seeding) per Tabel
--
-- CARA IMPORT:
-- 1. Buka http://localhost/phpmyadmin (atau jalankan lewat CLI MySQL)
-- 2. Klik tab "Import" → pilih file ini → klik "Go"
-- (Catatan: Untuk reset total database sebelum import ulang, jalankan: DROP DATABASE IF EXISTS stoktrack_db;)
-- ============================================================

CREATE DATABASE IF NOT EXISTS stoktrack_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE stoktrack_db;

-- ============================================================
-- 1. PENGGUNA
-- ============================================================
CREATE TABLE IF NOT EXISTS pengguna (
    id_pengguna    INT          NOT NULL AUTO_INCREMENT,
    username       VARCHAR(50)  NOT NULL,
    password_hash  VARCHAR(255) NOT NULL,
    nama_lengkap   VARCHAR(100) NOT NULL,
    role           ENUM('superadmin', 'admin', 'kasir') NOT NULL DEFAULT 'kasir',
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    terakhir_login DATETIME     NULL DEFAULT NULL,

    PRIMARY KEY (id_pengguna),
    UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Akun login superadmin, admin, dan kasir konter';

-- ============================================================
-- 2. KATEGORI
-- ============================================================
CREATE TABLE IF NOT EXISTS kategori (
    id_kategori   INT          NOT NULL AUTO_INCREMENT,
    nama_kategori VARCHAR(100) NOT NULL,
    deskripsi     TEXT         NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_kategori),
    UNIQUE KEY uq_nama_kategori (nama_kategori)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Kategori barang: Casing, Charger, Kabel Data, Handphone, dll';

-- ============================================================
-- 3. SUPPLIER
-- ============================================================
CREATE TABLE IF NOT EXISTS supplier (
    id_supplier   INT          NOT NULL AUTO_INCREMENT,
    nama_supplier VARCHAR(150) NOT NULL,
    nama_kontak   VARCHAR(100) NULL,
    no_telepon    VARCHAR(20)  NULL,
    alamat        TEXT         NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_supplier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Data toko grosir / supplier tempat pembelian barang';

-- ============================================================
-- 4. BARANG (Master Produk — tanpa stok)
-- ============================================================
CREATE TABLE IF NOT EXISTS barang (
    id_barang   INT          NOT NULL AUTO_INCREMENT,
    kode_barang VARCHAR(30)  NOT NULL,
    nama_barang VARCHAR(150) NOT NULL,
    id_kategori INT          NOT NULL,
    deskripsi   TEXT         NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                             ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id_barang),
    UNIQUE KEY uq_kode_barang (kode_barang),
    INDEX idx_barang_kategori (id_kategori),

    CONSTRAINT fk_barang_kategori
        FOREIGN KEY (id_kategori) REFERENCES kategori (id_kategori)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Master produk generik; stok dikelola per varian';

-- ============================================================
-- 5. VARIAN BARANG (Inti inventaris — stok & harga per varian)
-- ============================================================
CREATE TABLE IF NOT EXISTS varian_barang (
    id_varian           INT           NOT NULL AUTO_INCREMENT,
    id_barang           INT           NOT NULL,
    kode_varian         VARCHAR(30)   NOT NULL,
    nama_varian         VARCHAR(100)  NOT NULL,
    harga_beli_terakhir DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    harga_jual          DECIMAL(12,2) NOT NULL,
    stok                INT           NOT NULL DEFAULT 0,
    stok_minimum        INT           NOT NULL DEFAULT 5,
    created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP
                                      ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id_varian),
    UNIQUE KEY uq_kode_varian    (kode_varian),
    UNIQUE KEY uq_barang_varian  (id_barang, nama_varian),
    INDEX idx_varian_barang      (id_barang),

    CONSTRAINT fk_varian_barang
        FOREIGN KEY (id_barang) REFERENCES barang (id_barang)
        ON UPDATE CASCADE ON DELETE RESTRICT,

    CONSTRAINT chk_stok_tidak_negatif  CHECK (stok >= 0),
    CONSTRAINT chk_harga_jual_positif  CHECK (harga_jual > 0),
    CONSTRAINT chk_stok_minimum_valid  CHECK (stok_minimum >= 0),
    CONSTRAINT chk_harga_beli_valid    CHECK (harga_beli_terakhir >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Varian spesifik barang; stok dikelola oleh PHP PDO Transaction';

-- ============================================================
-- 6. PEMBELIAN (Header nota beli dari supplier)
-- ============================================================
CREATE TABLE IF NOT EXISTS pembelian (
    id_pembelian      INT           NOT NULL AUTO_INCREMENT,
    kode_pembelian    VARCHAR(30)   NOT NULL,
    id_supplier       INT           NOT NULL,
    id_pengguna       INT           NOT NULL,
    tanggal_pembelian DATE          NOT NULL,
    total_harga       DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    keterangan        TEXT          NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_pembelian),
    UNIQUE KEY uq_kode_pembelian   (kode_pembelian),
    INDEX idx_pembelian_supplier   (id_supplier),
    INDEX idx_pembelian_pengguna   (id_pengguna),
    INDEX idx_pembelian_tanggal    (tanggal_pembelian),

    CONSTRAINT fk_pembelian_supplier
        FOREIGN KEY (id_supplier) REFERENCES supplier (id_supplier)
        ON UPDATE CASCADE ON DELETE RESTRICT,

    CONSTRAINT fk_pembelian_pengguna
        FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Header nota transaksi pembelian (barang masuk)';

-- ============================================================
-- 7. DETAIL PEMBELIAN (Rincian item per nota beli)
-- ============================================================
CREATE TABLE IF NOT EXISTS detail_pembelian (
    id_detail_pembelian INT           NOT NULL AUTO_INCREMENT,
    id_pembelian        INT           NOT NULL,
    id_varian           INT           NOT NULL,
    jumlah              INT           NOT NULL,
    harga_beli_satuan   DECIMAL(12,2) NOT NULL,
    subtotal            DECIMAL(14,2) GENERATED ALWAYS AS
                        (jumlah * harga_beli_satuan) STORED,

    PRIMARY KEY (id_detail_pembelian),
    INDEX idx_detail_beli_pembelian (id_pembelian),
    INDEX idx_detail_beli_varian    (id_varian),

    CONSTRAINT fk_detail_beli_pembelian
        FOREIGN KEY (id_pembelian) REFERENCES pembelian (id_pembelian)
        ON UPDATE CASCADE ON DELETE CASCADE,

    CONSTRAINT fk_detail_beli_varian
        FOREIGN KEY (id_varian) REFERENCES varian_barang (id_varian)
        ON UPDATE CASCADE ON DELETE RESTRICT,

    CONSTRAINT chk_jumlah_beli_positif       CHECK (jumlah > 0),
    CONSTRAINT chk_harga_beli_satuan_valid   CHECK (harga_beli_satuan >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rincian item per nota pembelian; stok diupdate PHP setelah INSERT';

-- ============================================================
-- 8. PENJUALAN (Header nota jual ke pelanggan)
-- ============================================================
CREATE TABLE IF NOT EXISTS penjualan (
    id_penjualan      INT           NOT NULL AUTO_INCREMENT,
    kode_penjualan    VARCHAR(30)   NOT NULL,
    id_pengguna       INT           NOT NULL,
    tanggal_penjualan DATE          NOT NULL,
    total_harga       DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    keterangan        TEXT          NULL,
    created_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_penjualan),
    UNIQUE KEY uq_kode_penjualan  (kode_penjualan),
    INDEX idx_penjualan_pengguna  (id_pengguna),
    INDEX idx_penjualan_tanggal   (tanggal_penjualan),

    CONSTRAINT fk_penjualan_pengguna
        FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Header nota transaksi penjualan (barang keluar)';

-- ============================================================
-- 9. DETAIL PENJUALAN (Rincian item per nota jual)
-- ============================================================
CREATE TABLE IF NOT EXISTS detail_penjualan (
    id_detail_penjualan INT           NOT NULL AUTO_INCREMENT,
    id_penjualan        INT           NOT NULL,
    id_varian           INT           NOT NULL,
    jumlah              INT           NOT NULL,
    harga_jual_satuan   DECIMAL(12,2) NOT NULL,
    subtotal            DECIMAL(14,2) GENERATED ALWAYS AS
                        (jumlah * harga_jual_satuan) STORED,

    PRIMARY KEY (id_detail_penjualan),
    INDEX idx_detail_jual_penjualan (id_penjualan),
    INDEX idx_detail_jual_varian    (id_varian),

    CONSTRAINT fk_detail_jual_penjualan
        FOREIGN KEY (id_penjualan) REFERENCES penjualan (id_penjualan)
        ON UPDATE CASCADE ON DELETE CASCADE,

    CONSTRAINT fk_detail_jual_varian
        FOREIGN KEY (id_varian) REFERENCES varian_barang (id_varian)
        ON UPDATE CASCADE ON DELETE RESTRICT,

    CONSTRAINT chk_jumlah_jual_positif       CHECK (jumlah > 0),
    CONSTRAINT chk_harga_jual_satuan_positif CHECK (harga_jual_satuan > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rincian item per nota penjualan; stok diupdate PHP setelah INSERT';

-- ============================================================
-- 10. LOG STOK (Audit Trail Pergerakan Stok)
-- ============================================================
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
    INDEX idx_log_varian   (id_varian),
    INDEX idx_log_pengguna (id_pengguna),
    INDEX idx_log_tanggal  (created_at),

    CONSTRAINT fk_log_varian
        FOREIGN KEY (id_varian) REFERENCES varian_barang (id_varian)
        ON UPDATE CASCADE ON DELETE SET NULL,

    CONSTRAINT fk_log_pengguna
        FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Audit trail riwayat perubahan stok fisik barang';

-- ============================================================
-- 11. LOG HARGA (Audit Trail Perubahan Harga oleh Trigger)
-- ============================================================
CREATE TABLE IF NOT EXISTS log_harga (
    id_log_harga     INT           NOT NULL AUTO_INCREMENT,
    id_varian        INT           NULL,
    kode_varian      VARCHAR(30)   NOT NULL,
    harga_beli_lama  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    harga_beli_baru  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    harga_jual_lama  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    harga_jual_baru  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    sumber_perubahan VARCHAR(80)   NOT NULL DEFAULT 'Update Varian Barang',
    changed_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_log_harga),
    INDEX idx_log_harga_varian  (id_varian),
    INDEX idx_log_harga_tanggal (changed_at),

    CONSTRAINT fk_log_harga_varian
        FOREIGN KEY (id_varian) REFERENCES varian_barang (id_varian)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Audit trail otomatis perubahan harga beli/jual oleh Trigger DBMS';

-- ============================================================
-- VIEW 1: Laporan Stok Lengkap (Gabungan 3 Tabel)
-- ============================================================
CREATE OR REPLACE VIEW vw_stok_barang AS
SELECT
    v.id_varian,
    v.kode_varian,
    b.kode_barang,
    b.nama_barang,
    k.nama_kategori,
    v.nama_varian,
    v.stok                                         AS stok_saat_ini,
    v.stok_minimum,
    CASE
        WHEN v.stok  = 0              THEN 'Habis'
        WHEN v.stok <= v.stok_minimum THEN 'Hampir Habis'
        ELSE                               'Aman'
    END                                            AS status_stok,
    v.harga_beli_terakhir,
    v.harga_jual,
    (v.harga_jual - v.harga_beli_terakhir)         AS estimasi_margin,
    (v.stok * v.harga_beli_terakhir)               AS nilai_stok,
    v.updated_at                                   AS terakhir_diperbarui
FROM  varian_barang v
JOIN  barang        b ON v.id_barang   = b.id_barang
JOIN  kategori      k ON b.id_kategori = k.id_kategori
ORDER BY k.nama_kategori, b.nama_barang, v.nama_varian;

-- ============================================================
-- VIEW 2: Ringkasan Penjualan (Gabungan 3 Tabel)
-- ============================================================
CREATE OR REPLACE VIEW vw_ringkasan_penjualan AS
SELECT
    p.id_penjualan,
    p.kode_penjualan,
    pg.nama_lengkap                        AS dicatat_oleh,
    p.tanggal_penjualan,
    COUNT(dp.id_detail_penjualan)          AS total_baris_item,
    COALESCE(SUM(dp.jumlah), 0)            AS total_unit_terjual,
    COALESCE(SUM(dp.subtotal), 0)          AS total_nilai_penjualan,
    p.keterangan,
    p.created_at
FROM  penjualan        p
JOIN  pengguna         pg ON p.id_pengguna  = pg.id_pengguna
LEFT JOIN detail_penjualan dp ON p.id_penjualan = dp.id_penjualan
GROUP BY
    p.id_penjualan, p.kode_penjualan, pg.nama_lengkap,
    p.tanggal_penjualan, p.keterangan, p.created_at
ORDER BY p.tanggal_penjualan DESC;

-- ============================================================
-- VIEW 3: Ringkasan Pembelian (Gabungan 4 Tabel)
-- ============================================================
CREATE OR REPLACE VIEW vw_ringkasan_pembelian AS
SELECT
    pb.id_pembelian,
    pb.kode_pembelian,
    s.nama_supplier,
    pg.nama_lengkap                        AS dicatat_oleh,
    pb.tanggal_pembelian,
    COUNT(dp.id_detail_pembelian)          AS total_baris_item,
    COALESCE(SUM(dp.jumlah), 0)            AS total_unit_masuk,
    COALESCE(SUM(dp.subtotal), 0)          AS total_nilai_pembelian,
    pb.keterangan,
    pb.created_at
FROM  pembelian        pb
JOIN  supplier         s  ON pb.id_supplier  = s.id_supplier
JOIN  pengguna         pg ON pb.id_pengguna  = pg.id_pengguna
LEFT JOIN detail_pembelian dp ON pb.id_pembelian = dp.id_pembelian
GROUP BY
    pb.id_pembelian, pb.kode_pembelian, s.nama_supplier, pg.nama_lengkap,
    pb.tanggal_pembelian, pb.keterangan, pb.created_at
ORDER BY pb.tanggal_pembelian DESC;

-- ============================================================
-- STORED FUNCTIONS, STORED PROCEDURES & TRIGGERS
-- ============================================================
DELIMITER //

-- Stored Function 1: Penentuan Status Stok Produk
DROP FUNCTION IF EXISTS fn_status_stok//
CREATE FUNCTION fn_status_stok(p_stok INT, p_stok_minimum INT)
RETURNS VARCHAR(20)
DETERMINISTIC
NO SQL
BEGIN
    IF p_stok <= 0 THEN
        RETURN 'Habis';
    ELSEIF p_stok <= p_stok_minimum THEN
        RETURN 'Hampir Habis';
    ELSE
        RETURN 'Aman';
    END IF;
END//

-- Stored Function 2: Kalkulasi Persentase Margin Keuntungan
DROP FUNCTION IF EXISTS fn_hitung_margin_persen//
CREATE FUNCTION fn_hitung_margin_persen(p_harga_beli DECIMAL(12,2), p_harga_jual DECIMAL(12,2))
RETURNS DECIMAL(6,2)
DETERMINISTIC
NO SQL
BEGIN
    IF p_harga_beli IS NULL OR p_harga_beli <= 0 THEN
        IF p_harga_jual > 0 THEN
            RETURN 100.00;
        END IF;
        RETURN 0.00;
    END IF;
    RETURN ROUND(((p_harga_jual - p_harga_beli) / p_harga_beli) * 100, 2);
END//

-- Stored Procedure 1: Rekap Omzet & Agregasi Penjualan per Kategori (GROUP BY + HAVING)
DROP PROCEDURE IF EXISTS sp_rekap_kategori_penjualan//
CREATE PROCEDURE sp_rekap_kategori_penjualan(
    IN p_tgl_mulai DATE,
    IN p_tgl_selesai DATE
)
SQL SECURITY INVOKER
BEGIN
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
    WHERE (p_tgl_mulai   IS NULL OR p.tanggal_penjualan >= p_tgl_mulai)
      AND (p_tgl_selesai IS NULL OR p.tanggal_penjualan <= p_tgl_selesai)
    GROUP BY k.id_kategori, k.nama_kategori
    HAVING SUM(dp.subtotal) > 0
    ORDER BY total_omzet DESC;
END//

-- Stored Procedure 2: Daftar Varian Perlu Restok Menggunakan Stored Function
DROP PROCEDURE IF EXISTS sp_barang_perlu_restok//
CREATE PROCEDURE sp_barang_perlu_restok(
    IN p_batas_tambahan INT
)
SQL SECURITY INVOKER
BEGIN
    SELECT
        v.kode_varian,
        b.nama_barang,
        v.nama_varian,
        k.nama_kategori,
        v.stok,
        v.stok_minimum,
        fn_status_stok(v.stok, v.stok_minimum) AS status_stok,
        v.harga_beli_terakhir,
        v.harga_jual,
        fn_hitung_margin_persen(v.harga_beli_terakhir, v.harga_jual) AS margin_persen
    FROM varian_barang v
    JOIN barang   b ON b.id_barang   = v.id_barang
    JOIN kategori k ON k.id_kategori = b.id_kategori
    WHERE v.stok <= (v.stok_minimum + COALESCE(p_batas_tambahan, 0))
    ORDER BY v.stok ASC, b.nama_barang ASC;
END//

-- Trigger 1: Validasi Stok Server-Side Sebelum Detail Penjualan Disimpan
DROP TRIGGER IF EXISTS trg_before_detail_penjualan_cek_stok//
CREATE TRIGGER trg_before_detail_penjualan_cek_stok
BEFORE INSERT ON detail_penjualan
FOR EACH ROW
BEGIN
    DECLARE v_stok_tersedia INT DEFAULT 0;

    SELECT stok INTO v_stok_tersedia
    FROM varian_barang
    WHERE id_varian = NEW.id_varian;

    IF v_stok_tersedia < NEW.jumlah THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Trigger DBMS: Stok varian tidak mencukupi untuk transaksi penjualan.';
    END IF;
END//

-- Trigger 2: Audit Otomatis Perubahan Harga Beli / Harga Jual ke log_harga
DROP TRIGGER IF EXISTS trg_after_update_harga_varian//
CREATE TRIGGER trg_after_update_harga_varian
AFTER UPDATE ON varian_barang
FOR EACH ROW
BEGIN
    IF OLD.harga_beli_terakhir <> NEW.harga_beli_terakhir OR OLD.harga_jual <> NEW.harga_jual THEN
        INSERT INTO log_harga (
            id_varian, kode_varian,
            harga_beli_lama, harga_beli_baru,
            harga_jual_lama, harga_jual_baru,
            sumber_perubahan
        ) VALUES (
            NEW.id_varian, NEW.kode_varian,
            OLD.harga_beli_terakhir, NEW.harga_beli_terakhir,
            OLD.harga_jual, NEW.harga_jual,
            'Trigger Update Varian Barang'
        );
    END IF;
END//

DELIMITER ;

-- ============================================================
-- DATA AWAL & DATA SAMPEL (SEEDING 15-20 BARIS PER TABEL)
-- ============================================================
-- Akun Default Sistem:
--   1. Super Admin (Pemilik Toko): Username 'firman' | Password 'admin123'
--   2. Admin (Manajer Toko):       Username 'admin'  | Password 'admin123'
--   3. Kasir / Staf (kasir1..11):  Password default 'admin123'
-- ============================================================


-- 1. PENGGUNA (15 baris)
INSERT IGNORE INTO pengguna (id_pengguna, username, password_hash, nama_lengkap, role, created_at, terakhir_login) VALUES
    (1, 'firman', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Firman', 'superadmin', '2026-11-01 08:00:00', '2026-12-02 08:30:00'),
    (2, 'admin', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Administrator', 'admin', '2026-11-01 08:05:00', '2026-12-02 08:15:00'),
    (3, 'kasir1', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Rizky Pratama', 'kasir', '2026-11-02 08:00:00', '2026-12-02 09:00:00'),
    (4, 'kasir2', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Nadia Putri', 'kasir', '2026-11-02 08:10:00', '2026-12-01 19:20:00'),
    (5, 'kasir3', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Bagas Saputra', 'kasir', '2026-11-03 09:00:00', '2026-12-01 17:45:00'),
    (6, 'kasir4', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Sinta Maharani', 'kasir', '2026-11-04 09:00:00', '2026-11-30 20:10:00'),
    (7, 'kasir5', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Dimas Aditya', 'kasir', '2026-11-05 09:00:00', '2026-11-29 16:40:00'),
    (8, 'kasir6', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Aulia Rahma', 'kasir', '2026-11-06 09:00:00', '2026-11-28 15:10:00'),
    (9, 'kasir7', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Fajar Nugroho', 'kasir', '2026-11-07 09:00:00', '2026-11-27 18:05:00'),
    (10, 'kasir8', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Dewi Lestari', 'kasir', '2026-11-08 09:00:00', '2026-11-26 14:20:00'),
    (11, 'kasir9', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Hendra Wijaya', 'kasir', '2026-11-09 09:00:00', '2026-11-25 13:50:00'),
    (12, 'kasir10', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Tiara Kusuma', 'kasir', '2026-11-10 09:00:00', '2026-11-24 19:00:00'),
    (13, 'gudang1', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Ilham Ramadhan', 'admin', '2026-11-11 08:30:00', '2026-12-01 11:30:00'),
    (14, 'manajer1', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Rendi Kurniawan', 'admin', '2026-11-12 08:30:00', '2026-11-30 09:15:00'),
    (15, 'kasir11', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Maya Puspita', 'kasir', '2026-11-13 09:00:00', '2026-12-02 08:45:00');

-- 2. KATEGORI (15 baris)
INSERT IGNORE INTO kategori (id_kategori, nama_kategori, deskripsi) VALUES
    (1, 'Casing', 'Pelindung bodi untuk berbagai model handphone'),
    (2, 'Charger', 'Adaptor pengisi daya berbagai watt dan konektor'),
    (3, 'Kabel Data', 'Kabel transfer data dan pengisian daya'),
    (4, 'Handphone', 'Unit handphone baru maupun bekas'),
    (5, 'Aksesoris', 'Aksesoris lain: holder, ring stand, lanyard, dll'),
    (6, 'Tempered Glass', 'Pelindung layar kaca anti gores dan anti spy'),
    (7, 'Powerbank', 'Pengisi daya portabel kapasitas 10000mAh - 20000mAh'),
    (8, 'Audio & TWS', 'Earphone kabel, TWS Bluetooth, dan headset konter'),
    (9, 'Kartu Perdana & Kuota', 'Kartu perdana operator seluler dan paket internet'),
    (10, 'Memori & Flashdisk', 'Kartu MicroSD, OTG, dan USB Flashdisk'),
    (11, 'Baterai & Sparepart', 'Baterai pengganti dan suku cadang ringan HP'),
    (12, 'Holder & Tripod', 'Holder HP motor, dashboard mobil, dan tripod vlog'),
    (13, 'Smartwatch & Strap', 'Jam tangan pintar ekonomis dan tali pengganti'),
    (14, 'Modem & Router', 'MiFi portabel 4G LTE dan router mini'),
    (15, 'Pelindung Lensa & Skin', 'Pelindung kamera belakang dan skin bodi HP');

-- 3. SUPPLIER (15 baris)
INSERT IGNORE INTO supplier (id_supplier, nama_supplier, nama_kontak, no_telepon, alamat) VALUES
    (1, 'Lainnya', NULL, NULL, 'Supplier umum / tidak tercatat'),
    (2, 'PT Distributor Gadget Nusantara', 'Budi Santoso', '081272101101', 'Jl. Raden Intan No. 45, Bandar Lampung'),
    (3, 'CV Sentral Aksesoris Lampung', 'Andi Wijaya', '081369223344', 'Jl. Kartini No. 18, Tanjung Karang'),
    (4, 'Toko Grosir Roxy Mas Jaya', 'Ko Hendra', '081198877665', 'ITC Roxy Mas Lt. 2 Blok B No. 14, Jakarta'),
    (5, 'UD Bintang Timur Cell', 'Siti Aminah', '085267112233', 'Jl. Teuku Umar No. 88, Kedaton'),
    (6, 'PT Vivan Robot Indonesia', 'Rama Putra', '081588990011', 'Kawasan Pergudangan Cikupa Blok C2, Tangerang'),
    (7, 'CV Anugerah Mobile Part', 'Dian Permana', '081279005544', 'Jl. Zaenal Abidin Pagar Alam No. 102, Lampung'),
    (8, 'Grosir Kaca Layar Mandiri', 'Taufik Hidayat', '082188334455', 'Pasar Tengah Lt. 1 No. 27, Bandar Lampung'),
    (9, 'PT Media Komunika Perkasa', 'Lina Marlina', '081377665544', 'Jl. Antasari No. 63, Bandar Lampung'),
    (10, 'CV Sumber Daya Digital', 'Eko Prasetyo', '085699112244', 'Ruko Sukarame Blok D No. 5, Bandar Lampung'),
    (11, 'Toko Mitra Perdana Seluler', 'Agus Salim', '081271223388', 'Jl. Imam Bonjol No. 31, Kemiling'),
    (12, 'PT Indo Storage Teknologi', 'Kevin Halim', '081800991122', 'Mangga Dua Mall Lt. 3 No. 41, Jakarta'),
    (13, 'CV Lensa & Case Kreatif', 'Nia Kurnia', '085788221100', 'Jl. Jend. Sudirman No. 72, Bandar Lampung'),
    (14, 'UD Jaya Perkasa Telecom', 'Yusuf Rahman', '082281990011', 'Jl. P. Diponegoro No. 19, Teluk Betung'),
    (15, 'PT Energi Portabel Sejahtera', 'Ferry Gunawan', '081908776611', 'Jl. Soekarno Hatta Bypass KM 6, Lampung');

-- 4. BARANG (16 baris)
INSERT IGNORE INTO barang (id_barang, kode_barang, nama_barang, id_kategori, deskripsi) VALUES
    (1, 'CSG-0001', 'Casing Silicone Matte', 1, 'Softcase silikon doff anti sidik jari dan anti kuning'),
    (2, 'CSG-0002', 'Casing Armor Shockproof', 1, 'Hardcase kombinasi TPU tahan benturan dengan ring'),
    (3, 'CHR-0001', 'Adaptor Fast Charging 20W PD', 2, 'Charger USB-C Power Delivery kompatibel iPhone & Android'),
    (4, 'CHR-0002', 'Adaptor GaN Super Fast 45W', 2, 'Charger GaN ringkas dual port Type-C + USB-A'),
    (5, 'KBL-0001', 'Kabel Data Braided Type-C 1M', 3, 'Kabel nilon braided arus maksimal 5A fast charging'),
    (6, 'KBL-0002', 'Kabel Data Lightning MFI 1M', 3, 'Kabel pengisian & sinkronisasi data iPhone standar MFI'),
    (7, 'HP-0001', 'Samsung Galaxy A15 LTE', 4, 'Smartphone garansi resmi SEIN layar Super AMOLED'),
    (8, 'HP-0002', 'Xiaomi Redmi Note 13', 4, 'Smartphone garansi resmi TAM kamera 108MP'),
    (9, 'AKS-0001', 'Phone Ring Stand Magnetik', 5, 'Penyangga HP putar 360 derajat berbahan zinc alloy'),
    (10, 'TEM-0001', 'Tempered Glass Full Cover 9H', 6, 'Pelindung layar penuh kaca 9H oleophobic coating'),
    (11, 'POW-0001', 'Powerbank Slim 10000mAh PD', 7, 'Powerbank tipis pengisian cepat 22.5W dual output'),
    (12, 'AUD-0001', 'TWS Bluetooth 5.3 Bass Pro', 8, 'Earphone wireless TWS baterai tahan hingga 24 jam'),
    (13, 'KAR-0001', 'Kartu Perdana Kuota Internet', 9, 'Kartu perdana siap registrasi NIK/KK bonus kuota'),
    (14, 'MEM-0001', 'MicroSD V-Gen Class 10 UHS-I', 10, 'Memori eksternal kecepatan baca hingga 100MB/s'),
    (15, 'BAT-0001', 'Baterai Replacement Double Power', 11, 'Baterai tanam pengganti berkapasitas tinggi + IC'),
    (16, 'HOL-0001', 'Holder HP Stang Motor & Mobil', 12, 'Penjepit HP anti getar untuk pengemudi ojol & mobil');

-- 5. VARIAN BARANG (20 baris)
INSERT IGNORE INTO varian_barang (id_varian, id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum) VALUES
    (1, 1, 'CSG-0001-01', 'iPhone 13 - Hitam', 15000.00, 35000.00, 32, 5),
    (2, 1, 'CSG-0001-02', 'iPhone 14 - Navy', 15000.00, 35000.00, 26, 5),
    (3, 2, 'CSG-0002-01', 'Samsung A55 - Hitam', 22000.00, 49000.00, 18, 5),
    (4, 3, 'CHR-0001-01', 'Putih Single Type-C', 48000.00, 89000.00, 24, 5),
    (5, 4, 'CHR-0002-01', 'Hitam Dual Port 45W', 95000.00, 165000.00, 14, 4),
    (6, 5, 'KBL-0001-01', 'Hitam 1 Meter (Type-C)', 16000.00, 35000.00, 45, 10),
    (7, 5, 'KBL-0001-02', 'Merah 2 Meter (Type-C)', 20000.00, 45000.00, 22, 8),
    (8, 6, 'KBL-0002-01', 'Putih 1 Meter (Lightning)', 28000.00, 60000.00, 20, 5),
    (9, 7, 'HP-0001-01', '8GB/128GB Blue Black', 2350000.00, 2699000.00, 6, 2),
    (10, 7, 'HP-0001-02', '8GB/256GB Yellow', 2650000.00, 2999000.00, 5, 2),
    (11, 8, 'HP-0002-01', '8GB/256GB Midnight Black', 2150000.00, 2499000.00, 7, 2),
    (12, 9, 'AKS-0001-01', 'Silver Metallic', 12000.00, 25000.00, 30, 5),
    (13, 10, 'TEM-0001-01', 'Bening iPhone 13/14', 10000.00, 25000.00, 50, 10),
    (14, 10, 'TEM-0001-02', 'Anti Spy Redmi Note 13', 14000.00, 35000.00, 28, 8),
    (15, 11, 'POW-0001-01', 'Hitam 10000mAh', 115000.00, 175000.00, 15, 4),
    (16, 12, 'AUD-0001-01', 'Putih Pearl TWS', 85000.00, 149000.00, 16, 4),
    (17, 13, 'KAR-0001-01', 'Telkomsel 14GB 30 Hari', 38000.00, 48000.00, 40, 10),
    (18, 14, 'MEM-0001-01', 'MicroSD 64GB Class 10', 52000.00, 79000.00, 3, 5),
    (19, 15, 'BAT-0001-01', 'Redmi Note 9 / BN54', 65000.00, 110000.00, 2, 5),
    (20, 16, 'HOL-0001-01', 'Spion Motor Waterproof', 24000.00, 49000.00, 0, 5);

-- 6. PEMBELIAN (15 baris)
INSERT IGNORE INTO pembelian (id_pembelian, kode_pembelian, id_supplier, id_pengguna, tanggal_pembelian, total_harga, keterangan) VALUES
    (1, 'BL-20261105-0001', 3, 1, '2026-11-05', 525000.00, 'Restok casing silicone seri iPhone'),
    (2, 'BL-20261107-0001', 3, 2, '2026-11-07', 264000.00, 'Kulakan casing armor shockproof'),
    (3, 'BL-20261110-0001', 6, 13, '2026-11-10', 1200000.00, 'Kulakan charger PD 20W & kabel Type-C'),
    (4, 'BL-20261112-0001', 6, 1, '2026-11-12', 950000.00, 'Penambahan stok adaptor GaN 45W'),
    (5, 'BL-20261114-0001', 4, 13, '2026-11-14', 820000.00, 'Stok kabel data 2M & Lightning MFI'),
    (6, 'BL-20261116-0001', 2, 1, '2026-11-16', 9400000.00, 'Unit HP Samsung Galaxy A15 8/128GB'),
    (7, 'BL-20261118-0001', 2, 14, '2026-11-18', 10600000.00, 'Unit HP Samsung Galaxy A15 8/256GB'),
    (8, 'BL-20261120-0001', 2, 1, '2026-11-20', 10750000.00, 'Unit HP Xiaomi Redmi Note 13 resmi'),
    (9, 'BL-20261122-0001', 5, 2, '2026-11-22', 300000.00, 'Kulakan ring stand magnetik aksesoris'),
    (10, 'BL-20261124-0001', 8, 13, '2026-11-24', 680000.00, 'Stok tempered glass bening & anti spy'),
    (11, 'BL-20261126-0001', 15, 1, '2026-11-26', 1380000.00, 'Pengadaan powerbank slim 10000mAh'),
    (12, 'BL-20261127-0001', 6, 2, '2026-11-27', 850000.00, 'Kulakan TWS Bluetooth 5.3'),
    (13, 'BL-20261128-0001', 11, 13, '2026-11-28', 1140000.00, 'Stok kartu perdana kuota 14GB'),
    (14, 'BL-20261130-0001', 12, 14, '2026-11-30', 806000.00, 'Stok MicroSD 64GB & baterai BN54'),
    (15, 'BL-20261201-0001', 13, 2, '2026-12-01', 120000.00, 'Restok holder motor waterproof');

-- 7. DETAIL PEMBELIAN (20 baris)
INSERT IGNORE INTO detail_pembelian (id_detail_pembelian, id_pembelian, id_varian, jumlah, harga_beli_satuan) VALUES
    (1, 1, 1, 20, 15000.00),
    (2, 1, 2, 15, 15000.00),
    (3, 2, 3, 12, 22000.00),
    (4, 3, 4, 15, 48000.00),
    (5, 3, 6, 30, 16000.00),
    (6, 4, 5, 10, 95000.00),
    (7, 5, 7, 20, 20000.00),
    (8, 5, 8, 15, 28000.00),
    (9, 6, 9, 4, 2350000.00),
    (10, 7, 10, 4, 2650000.00),
    (11, 8, 11, 5, 2150000.00),
    (12, 9, 12, 25, 12000.00),
    (13, 10, 13, 40, 10000.00),
    (14, 10, 14, 20, 14000.00),
    (15, 11, 15, 12, 115000.00),
    (16, 12, 16, 10, 85000.00),
    (17, 13, 17, 30, 38000.00),
    (18, 14, 18, 8, 52000.00),
    (19, 14, 19, 6, 65000.00),
    (20, 15, 20, 5, 24000.00);

-- 8. PENJUALAN (15 baris)
INSERT IGNORE INTO penjualan (id_penjualan, kode_penjualan, id_pengguna, tanggal_penjualan, total_harga, keterangan) VALUES
    (1, 'PJ-20261110-0001', 3, '2026-11-10', 120000.00, '[Metode: Tunai | Bayar: Rp 150.000 | Kembali: Rp 30.000] Pasang langsung di konter'),
    (2, 'PJ-20261112-0001', 4, '2026-11-12', 159000.00, '[Metode: QRIS | Bayar: Rp 159.000 | Kembali: Rp 0] Pembayaran QRIS BCA'),
    (3, 'PJ-20261117-0001', 3, '2026-11-17', 2699000.00, '[Metode: Transfer Bank | Bayar: Rp 2.699.000 | Kembali: Rp 0] Unit HP Samsung A15 + aktivasi'),
    (4, 'PJ-20261119-0001', 5, '2026-11-19', 144000.00, '[Metode: Tunai | Bayar: Rp 150.000 | Kembali: Rp 6.000] Registrasi kartu perdana kuota'),
    (5, 'PJ-20261121-0001', 6, '2026-11-21', 225000.00, '[Metode: Tunai | Bayar: Rp 250.000 | Kembali: Rp 25.000] Beli powerbank & ring stand'),
    (6, 'PJ-20261123-0001', 3, '2026-11-23', 2499000.00, '[Metode: Kartu Debit | Bayar: Rp 2.499.000 | Kembali: Rp 0] EDC Mandiri'),
    (7, 'PJ-20261125-0001', 7, '2026-11-25', 98000.00, '[Metode: QRIS | Bayar: Rp 98.000 | Kembali: Rp 0] Pelanggan reguler'),
    (8, 'PJ-20261126-0001', 8, '2026-11-26', 225000.00, '[Metode: Tunai | Bayar: Rp 250.000 | Kembali: Rp 25.000] Charger GaN + kabel MFI'),
    (9, 'PJ-20261128-0001', 4, '2026-11-28', 298000.00, '[Metode: QRIS | Bayar: Rp 298.000 | Kembali: Rp 0] Promo TWS akhir bulan'),
    (10, 'PJ-20261129-0001', 9, '2026-11-29', 105000.00, '[Metode: Tunai | Bayar: Rp 120.000 | Kembali: Rp 15.000] Tempered glass anti spy'),
    (11, 'PJ-20261130-0001', 10, '2026-11-30', 70000.00, '[Metode: Tunai | Bayar: Rp 100.000 | Kembali: Rp 30.000] Softcase iPhone 14'),
    (12, 'PJ-20261201-0001', 3, '2026-12-01', 90000.00, '[Metode: QRIS | Bayar: Rp 90.000 | Kembali: Rp 0] Kabel Type-C 2 meter'),
    (13, 'PJ-20261201-0002', 1, '2026-12-01', 3024000.00, '[Metode: Transfer Bank | Bayar: Rp 3.024.000 | Kembali: Rp 0] Unit HP + bonus tempered glass'),
    (14, 'PJ-20261202-0001', 3, '2026-12-02', 105000.00, '[Metode: Tunai | Bayar: Rp 110.000 | Kembali: Rp 5.000] Transaksi pagi konter'),
    (15, 'PJ-20261202-0002', 15, '2026-12-02', 140000.00, '[Metode: QRIS | Bayar: Rp 140.000 | Kembali: Rp 0] Pembelian kabel grosir kecil');

-- 9. DETAIL PENJUALAN (20 baris)
INSERT IGNORE INTO detail_penjualan (id_detail_penjualan, id_penjualan, id_varian, jumlah, harga_jual_satuan) VALUES
    (1, 1, 1, 2, 35000.00),
    (2, 1, 13, 2, 25000.00),
    (3, 2, 4, 1, 89000.00),
    (4, 2, 6, 2, 35000.00),
    (5, 3, 9, 1, 2699000.00),
    (6, 4, 17, 3, 48000.00),
    (7, 5, 15, 1, 175000.00),
    (8, 5, 12, 2, 25000.00),
    (9, 6, 11, 1, 2499000.00),
    (10, 7, 3, 2, 49000.00),
    (11, 8, 5, 1, 165000.00),
    (12, 8, 8, 1, 60000.00),
    (13, 9, 16, 2, 149000.00),
    (14, 10, 14, 3, 35000.00),
    (15, 11, 2, 2, 35000.00),
    (16, 12, 7, 2, 45000.00),
    (17, 13, 10, 1, 2999000.00),
    (18, 13, 13, 1, 25000.00),
    (19, 14, 1, 3, 35000.00),
    (20, 15, 6, 4, 35000.00);

-- 10. LOG STOK (20 baris)
INSERT IGNORE INTO log_stok (id_log, id_varian, id_pengguna, kode_varian, nama_produk, jenis_mutasi, stok_sebelum, perubahan, stok_sesudah, referensi, keterangan) VALUES
    (1, 1, 1, 'CSG-0001-01', 'Casing Silicone Matte - iPhone 13 - Hitam', 'stok_awal', 0, 17, 17, 'CSG-0001', 'Stok awal pembukaan sistem'),
    (2, 1, 1, 'CSG-0001-01', 'Casing Silicone Matte - iPhone 13 - Hitam', 'pembelian', 17, 20, 37, 'BL-20261105-0001', 'Pembelian faktur kulakan'),
    (3, 1, 3, 'CSG-0001-01', 'Casing Silicone Matte - iPhone 13 - Hitam', 'penjualan', 37, -2, 35, 'PJ-20261110-0001', 'Penjualan kasir (Tunai)'),
    (4, 1, 3, 'CSG-0001-01', 'Casing Silicone Matte - iPhone 13 - Hitam', 'penjualan', 35, -3, 32, 'PJ-20261202-0001', 'Penjualan kasir (Tunai)'),
    (5, 2, 2, 'CSG-0001-02', 'Casing Silicone Matte - iPhone 14 - Navy', 'pembelian', 13, 15, 28, 'BL-20261105-0001', 'Pembelian faktur kulakan'),
    (6, 2, 10, 'CSG-0001-02', 'Casing Silicone Matte - iPhone 14 - Navy', 'penjualan', 28, -2, 26, 'PJ-20261130-0001', 'Penjualan kasir (Tunai)'),
    (7, 3, 2, 'CSG-0002-01', 'Casing Armor Shockproof - Samsung A55 - Hitam', 'pembelian', 8, 12, 20, 'BL-20261107-0001', 'Pembelian faktur kulakan'),
    (8, 3, 7, 'CSG-0002-01', 'Casing Armor Shockproof - Samsung A55 - Hitam', 'penjualan', 20, -2, 18, 'PJ-20261125-0001', 'Penjualan kasir (QRIS)'),
    (9, 4, 13, 'CHR-0001-01', 'Adaptor Fast Charging 20W PD - Putih Single Type-C', 'pembelian', 10, 15, 25, 'BL-20261110-0001', 'Pembelian faktur kulakan'),
    (10, 4, 4, 'CHR-0001-01', 'Adaptor Fast Charging 20W PD - Putih Single Type-C', 'penjualan', 25, -1, 24, 'PJ-20261112-0001', 'Penjualan kasir (QRIS)'),
    (11, 5, 1, 'CHR-0002-01', 'Adaptor GaN Super Fast 45W - Hitam Dual Port 45W', 'pembelian', 5, 10, 15, 'BL-20261112-0001', 'Pembelian faktur kulakan'),
    (12, 5, 8, 'CHR-0002-01', 'Adaptor GaN Super Fast 45W - Hitam Dual Port 45W', 'penjualan', 15, -1, 14, 'PJ-20261126-0001', 'Penjualan kasir (Tunai)'),
    (13, 6, 13, 'KBL-0001-01', 'Kabel Data Braided Type-C 1M - Hitam 1 Meter', 'pembelian', 21, 30, 51, 'BL-20261110-0001', 'Pembelian faktur kulakan'),
    (14, 6, 4, 'KBL-0001-01', 'Kabel Data Braided Type-C 1M - Hitam 1 Meter', 'penjualan', 51, -2, 49, 'PJ-20261112-0001', 'Penjualan kasir (QRIS)'),
    (15, 6, 15, 'KBL-0001-01', 'Kabel Data Braided Type-C 1M - Hitam 1 Meter', 'penjualan', 49, -4, 45, 'PJ-20261202-0002', 'Penjualan kasir (QRIS)'),
    (16, 9, 1, 'HP-0001-01', 'Samsung Galaxy A15 LTE - 8GB/128GB Blue Black', 'pembelian', 3, 4, 7, 'BL-20261116-0001', 'Pembelian unit HP resmi'),
    (17, 9, 3, 'HP-0001-01', 'Samsung Galaxy A15 LTE - 8GB/128GB Blue Black', 'penjualan', 7, -1, 6, 'PJ-20261117-0001', 'Penjualan kasir (Transfer Bank)'),
    (18, 18, 14, 'MEM-0001-01', 'MicroSD V-Gen Class 10 UHS-I - MicroSD 64GB', 'penyesuaian', 5, -2, 3, 'OPNAME-202612', 'Stock opname mingguan (sisa 3)'),
    (19, 19, 14, 'BAT-0001-01', 'Baterai Replacement - Redmi Note 9 / BN54', 'penyesuaian', 4, -2, 2, 'OPNAME-202612', 'Pemakaian servis pelanggan (sisa 2)'),
    (20, 20, 2, 'HOL-0001-01', 'Holder HP Stang Motor - Spion Motor Waterproof', 'penyesuaian', 5, -5, 0, 'OPNAME-202612', 'Terjual offline / stok opname nol');

-- 11. LOG HARGA (15 baris)
INSERT IGNORE INTO log_harga (id_log_harga, id_varian, kode_varian, harga_beli_lama, harga_beli_baru, harga_jual_lama, harga_jual_baru, sumber_perubahan) VALUES
    (1, 1, 'CSG-0001-01', 14000.00, 15000.00, 32000.00, 35000.00, 'Penyesuaian harga kulakan supplier'),
    (2, 2, 'CSG-0001-02', 14000.00, 15000.00, 32000.00, 35000.00, 'Penyesuaian harga kulakan supplier'),
    (3, 3, 'CSG-0002-01', 20000.00, 22000.00, 45000.00, 49000.00, 'Update harga jual armor shockproof'),
    (4, 4, 'CHR-0001-01', 45000.00, 48000.00, 85000.00, 89000.00, 'Pembelian batch baru adaptor 20W'),
    (5, 5, 'CHR-0002-01', 92000.00, 95000.00, 159000.00, 165000.00, 'Update margin charger GaN 45W'),
    (6, 6, 'KBL-0001-01', 15000.00, 16000.00, 33000.00, 35000.00, 'Penyesuaian harga kabel Type-C'),
    (7, 7, 'KBL-0001-02', 18500.00, 20000.00, 42000.00, 45000.00, 'Penyesuaian harga kabel 2 meter'),
    (8, 8, 'KBL-0002-01', 26000.00, 28000.00, 55000.00, 60000.00, 'Update harga kabel MFI Lightning'),
    (9, 9, 'HP-0001-01', 2399000.00, 2350000.00, 2749000.00, 2699000.00, 'Promo potongan harga Samsung A15'),
    (10, 10, 'HP-0001-02', 2699000.00, 2650000.00, 3049000.00, 2999000.00, 'Promo akhir tahun varian 256GB'),
    (11, 11, 'HP-0002-01', 2199000.00, 2150000.00, 2549000.00, 2499000.00, 'Cashback distributor resmi'),
    (12, 12, 'AKS-0001-01', 11000.00, 12000.00, 23000.00, 25000.00, 'Update harga ring stand'),
    (13, 13, 'TEM-0001-01', 9000.00, 10000.00, 20000.00, 25000.00, 'Standarisasi harga pasang kaca 9H'),
    (14, 15, 'POW-0001-01', 110000.00, 115000.00, 169000.00, 175000.00, 'Pembelian batch baru powerbank'),
    (15, 16, 'AUD-0001-01', 82000.00, 85000.00, 145000.00, 149000.00, 'Update harga TWS Bluetooth 5.3');
