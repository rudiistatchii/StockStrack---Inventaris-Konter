-- ============================================================
-- StokTrack v2 — Database Setup
-- Sistem Manajemen Inventaris Konter HP & Aksesoris
-- Pemilik: Firman
-- Kompatibel: MySQL 5.7+ / MariaDB 10.3+ (Laragon)
--
-- CARA IMPORT:
-- 1. Buka http://localhost/phpmyadmin
-- 2. Klik tab "Import" di menu atas
-- 3. Pilih file ini → klik "Go"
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
  COMMENT='Akun login admin/pemilik konter';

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
  COMMENT='Kategori barang: Casing, Charger, Kabel Data, dll';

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

    CONSTRAINT chk_jumlah_beli_positif    CHECK (jumlah > 0),
    CONSTRAINT chk_harga_beli_satuan_valid CHECK (harga_beli_satuan >= 0)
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

    CONSTRAINT chk_jumlah_jual_positif      CHECK (jumlah > 0),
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
-- VIEW: Laporan Stok Lengkap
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
-- VIEW: Ringkasan Penjualan (untuk Dashboard)
-- ============================================================
CREATE OR REPLACE VIEW vw_ringkasan_penjualan AS
SELECT
    p.id_penjualan,
    p.kode_penjualan,
    pg.nama_lengkap                        AS dicatat_oleh,
    p.tanggal_penjualan,
    COUNT(dp.id_detail_penjualan)          AS total_baris_item,
    SUM(dp.jumlah)                         AS total_unit_terjual,
    SUM(dp.subtotal)                       AS total_nilai_penjualan,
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
-- DATA AWAL (Seed)
-- ============================================================

-- Kategori default
INSERT INTO kategori (nama_kategori, deskripsi) VALUES
    ('Casing',     'Pelindung bodi untuk berbagai model handphone'),
    ('Charger',    'Adaptor pengisi daya berbagai watt dan konektor'),
    ('Kabel Data', 'Kabel transfer data dan pengisian daya'),
    ('Handphone',  'Unit handphone baru maupun bekas'),
    ('Aksesoris',  'Aksesoris lain: holder, earphone, dll');

-- Supplier default "Lainnya" — wajib ada, dipakai jika sumber tidak spesifik
INSERT INTO supplier (nama_supplier, nama_kontak, no_telepon, alamat) VALUES
    ('Lainnya', NULL, NULL, 'Supplier umum / tidak tercatat');

-- ============================================================
-- AKUN DEFAULT SISTEM
-- 1. Super Admin (Pemilik Toko): Username 'firman' | Password 'admin123'
-- 2. Admin (Manajer Toko):        Username 'admin'  | Password 'admin123'
-- ============================================================
INSERT INTO pengguna (username, password_hash, nama_lengkap, role) VALUES
    ('firman', '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Firman', 'superadmin'),
    ('admin',  '$2y$10$e7wbe/uHZ98FXJh08I2AouiI.mxQ0pXDobeYax9toxGlan3QrzCf2', 'Administrator', 'admin');
