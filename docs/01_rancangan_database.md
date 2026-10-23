# Rancangan Database StokTrack
## Sistem Manajemen Inventaris Konter HP & Aksesoris

> **Dokumen:** 01_rancangan_database.md
> **Versi:** 2.1 (Konfirmasi Asumsi Bisnis)
> **Dibuat:** Oktober 2026
> **Teknologi:** PHP + PDO, MySQL/MariaDB (Laragon), HTML, CSS, JavaScript
> **Pemilik Sistem:** Firman (Admin Tunggal)

---

## Daftar Perubahan dari Versi 1.0 ke Versi 2.1

| No | Perubahan | Alasan |
|----|-----------|--------|
| 1 | Tambah kolom `id_pengguna` (FK) di tabel `pembelian` dan `penjualan` | Mencatat siapa yang melakukan transaksi; penting untuk audit trail |
| 2 | Tambah kolom `kode_varian` (UNIQUE, auto-generate) di tabel `varian_barang` | Kode dibangkitkan otomatis oleh PHP; tidak diisi manual |
| 3 | **Hapus semua trigger** perubahan stok | Stok dikelola penuh oleh PDO Transaction di PHP; trigger ganda menyebabkan konflik logika |
| 4 | Tambah mekanisme `SELECT ... FOR UPDATE` untuk keamanan transaksi bersamaan | Mencegah race condition jika dua proses baca stok bersamaan sebelum dikurangi |
| 5 | Tambah penjelasan cara masukkan **stok awal** (stok opname) | Kebutuhan nyata saat pertama kali sistem digunakan |
| 6 | Tambah penjelasan cara **membatalkan transaksi** dan rollback stok | Diperlukan jika ada input yang salah |
| 7 | Perjelas mekanisme perhitungan `subtotal` dan `total_harga` | Harus konsisten antara PHP dan database |
| 8 | Semua FK, PK, UNIQUE, CHECK, ON DELETE/UPDATE dilengkapi secara eksplisit | Memastikan tidak ada constraint yang terlewat |
| 9 | `id_supplier` di `pembelian` diubah menjadi **NOT NULL** | Firman selalu beli dari supplier yang tercatat; tambah supplier default "Lainnya" |
| 10 | `kode_barang` dan `kode_varian` dibangkitkan **auto-generate** oleh PHP | Format otomatis; admin tidak perlu mengisi manual |
| 11 | Perbarui ERD dan SQL DDL sesuai semua perubahan di atas | Menjaga konsistensi dokumen dengan implementasi |

---

## A. Hasil Pemeriksaan Folder Proyek

| Item | Status | Keterangan |
|------|--------|------------|
| `database/stoktrack.sql` | ✅ Ada | File SQL versi generik lama, **tidak ditimpa** |
| `docs/01_rancangan_database.v1.bak.md` | 🗄️ Arsip | Versi 1.0 diarsipkan sebelum revisi |
| `docs/01_rancangan_database.md` | 🔄 Ini | Dokumen revisi v2.0 |

---

## B. Analisis Kebutuhan Sistem

### Kebutuhan Fungsional

1. **KF-01** — Login admin dengan username dan password terenkripsi.
2. **KF-02** — CRUD kategori barang (Casing, Charger, Kabel Data, dll).
3. **KF-03** — CRUD data supplier/toko grosir.
4. **KF-04** — CRUD barang master (nama produk generik + kategori).
5. **KF-05** — CRUD varian barang (spesifikasi detail, harga, stok minimum per varian).
6. **KF-06** — Catat pembelian barang dari supplier; stok bertambah setelah disimpan.
7. **KF-07** — Catat penjualan ke pelanggan; stok berkurang setelah disimpan.
8. **KF-08** — Validasi stok: penjualan ditolak jika stok tidak mencukupi.
9. **KF-09** — Stok diperbarui atomik melalui PDO Transaction (bukan trigger).
10. **KF-10** — Laporan stok dengan status Habis / Hampir Habis / Aman.
11. **KF-11** — Riwayat transaksi pembelian dan penjualan.
12. **KF-12** — Dashboard ringkasan inventaris.
13. **KF-13** — Input stok awal (stok opname) saat pertama kali sistem digunakan.
14. **KF-14** — Pembatalan transaksi dengan rollback stok yang aman.

### Kebutuhan Non-Fungsional

1. **KNF-01** — Password disimpan sebagai hash bcrypt; seluruh query menggunakan PDO prepared statements.
2. **KNF-02** — Setiap operasi transaksi menggunakan `beginTransaction / commit / rollBack` agar data selalu konsisten.
3. **KNF-03** — Respons halaman tidak lebih dari 3 detik; kolom FK diberi INDEX.
4. **KNF-04** — Antarmuka mudah digunakan oleh pengguna non-teknis; pesan error dalam bahasa Indonesia.
5. **KNF-05** — Berjalan di Laragon (Apache + PHP + MySQL/MariaDB) pada Windows.
6. **KNF-06** — Struktur database memungkinkan penambahan fitur di masa depan tanpa perombakan besar.

---

## C. Asumsi dan Pertanyaan Terbuka

| No | Asumsi | Dampak Jika Salah | Status |
|----|--------|-------------------|--------|
| A-01 | Satu sesi penjualan = satu transaksi, tidak ada konsep "keranjang" multi-pelanggan | Minimal | ✅ **Diterima** |
| A-02 | Merek barang **tidak dicatat terpisah**; dimasukkan ke `nama_varian` jika perlu | — | ✅ **Dikonfirmasi** |
| A-03 | Harga jual diambil dari master saat input form, lalu di-snapshot di detail | Sudah ditangani dengan desain snapshot | ✅ **Diterima** |
| A-04 | Pembelian **wajib mencatat supplier** (`id_supplier` NOT NULL); tersedia supplier default "Lainnya" untuk pembelian umum | — | ✅ **Dikonfirmasi** |
| A-05 | Stok tidak boleh negatif dalam kondisi apapun | Sudah ditangani dengan `SELECT FOR UPDATE` + CHECK | ✅ **Diterima** |
| A-06 | **Tidak ada fitur retur** di versi pertama | — | ✅ **Dikonfirmasi** |
| A-07 | `kode_barang` dan `kode_varian` dibangkitkan **otomatis** (auto-generate) oleh PHP | — | ✅ **Dikonfirmasi** |
| A-08 | Semua transaksi **tunai**; tidak ada bon, kredit, atau hutang | — | ✅ **Dikonfirmasi** |
| A-09 | Pajak tidak diperhitungkan; harga sudah final | Jika perlu PPN, tambahkan kolom `pajak` | ✅ **Diterima** |
| A-10 | Stok awal dimasukkan via form "Stok Opname" atau langsung edit varian | Mekanisme dijelaskan di bagian tersendiri | ✅ **Diterima** |

---

## D–E. Rancangan Tabel Database

### Gambaran Umum

Database `stoktrack_db` terdiri dari **9 tabel** dalam tiga kelompok:

- **Master Data:** `pengguna`, `kategori`, `supplier`, `barang`, `varian_barang`
- **Transaksi Pembelian:** `pembelian`, `detail_pembelian`
- **Transaksi Penjualan:** `penjualan`, `detail_penjualan`

---

### Tabel 1: `pengguna`

**Tujuan:** Menyimpan akun login admin. Saat ini hanya satu pengguna (Firman), namun dirancang bisa diperluas.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_pengguna` | `INT` | `PK, AUTO_INCREMENT` | ID unik pengguna |
| `username` | `VARCHAR(50)` | `NOT NULL, UNIQUE` | Nama login, tidak boleh duplikat |
| `password_hash` | `VARCHAR(255)` | `NOT NULL` | Hash bcrypt; tidak pernah simpan plaintext |
| `nama_lengkap` | `VARCHAR(100)` | `NOT NULL` | Nama asli untuk tampilan UI |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu akun dibuat |

- **PK:** `id_pengguna`
- **FK:** Tidak ada
- **UNIQUE:** `username`

---

### Tabel 2: `kategori`

**Tujuan:** Kelompok barang dagangan (Casing, Charger, Kabel Data, Handphone, dll).

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_kategori` | `INT` | `PK, AUTO_INCREMENT` | ID unik kategori |
| `nama_kategori` | `VARCHAR(100)` | `NOT NULL, UNIQUE` | Nama kategori tidak boleh duplikat |
| `deskripsi` | `TEXT` | `NULL` | Keterangan opsional |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu dibuat |

- **PK:** `id_kategori`
- **UNIQUE:** `nama_kategori`

---

### Tabel 3: `supplier`

**Tujuan:** Data toko grosir tempat Firman membeli barang.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_supplier` | `INT` | `PK, AUTO_INCREMENT` | ID unik supplier |
| `nama_supplier` | `VARCHAR(150)` | `NOT NULL` | Nama toko/grosir |
| `nama_kontak` | `VARCHAR(100)` | `NULL` | Nama PIC di supplier (opsional) |
| `no_telepon` | `VARCHAR(20)` | `NULL` | Nomor HP/WA (opsional) |
| `alamat` | `TEXT` | `NULL` | Alamat lokasi (opsional) |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu ditambahkan |

- **PK:** `id_supplier`
- Tidak ada UNIQUE pada nama karena bisa ada dua toko berbeda lokasi dengan nama sama

---

### Tabel 4: `barang`

**Tujuan:** Produk master generik. **Tidak menyimpan stok** karena stok ada di varian.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_barang` | `INT` | `PK, AUTO_INCREMENT` | ID unik barang |
| `kode_barang` | `VARCHAR(30)` | `NOT NULL, UNIQUE` | Kode unik manual (misal: CSG-001) |
| `nama_barang` | `VARCHAR(150)` | `NOT NULL` | Nama generik (misal: "Casing HP") |
| `id_kategori` | `INT` | `NOT NULL, FK → kategori` | Kategori barang; wajib diisi |
| `deskripsi` | `TEXT` | `NULL` | Keterangan tambahan (opsional) |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu dibuat |
| `updated_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` | Waktu terakhir diubah |

- **PK:** `id_barang`
- **FK:** `id_kategori → kategori(id_kategori)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
- **UNIQUE:** `kode_barang`

> **Mengapa tidak ada stok di sini?** Karena satu produk "Casing HP" memiliki banyak varian (iPhone 13, iPhone 13 Pro Max) dengan stok berbeda. Menyimpan stok di master akan ambigu.

---

### Tabel 5: `varian_barang` ⭐ (Inti Inventaris)

**Tujuan:** Varian spesifik dari setiap barang beserta stok, harga, dan kode unik per varian.

> **🆕 Perubahan v2.0:** Tambah kolom `kode_varian` dengan constraint UNIQUE.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_varian` | `INT` | `PK, AUTO_INCREMENT` | ID unik varian |
| `id_barang` | `INT` | `NOT NULL, FK → barang` | Produk induk |
| `kode_varian` | `VARCHAR(30)` | `NOT NULL, UNIQUE` | 🆕 Kode unik varian (misal: CSG-001-IP13PM) |
| `nama_varian` | `VARCHAR(100)` | `NOT NULL` | Nama spesifik (misal: "iPhone 13 Pro Max") |
| `harga_beli_terakhir` | `DECIMAL(12,2)` | `NOT NULL, DEFAULT 0.00` | Harga beli terakhir; diupdate manual saat pembelian |
| `harga_jual` | `DECIMAL(12,2)` | `NOT NULL, CHECK > 0` | Harga jual standar ke pelanggan |
| `stok` | `INT` | `NOT NULL, DEFAULT 0, CHECK >= 0` | Stok saat ini; dikelola oleh PDO Transaction di PHP |
| `stok_minimum` | `INT` | `NOT NULL, DEFAULT 5, CHECK >= 0` | Batas peringatan "hampir habis" |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu dibuat |
| `updated_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` | Waktu stok/harga terakhir berubah |

- **PK:** `id_varian`
- **FK:** `id_barang → barang(id_barang)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
- **UNIQUE:** `kode_varian`, dan composite `(id_barang, nama_varian)`
- **CHECK:** `stok >= 0`, `harga_jual > 0`, `stok_minimum >= 0`

> **Tidak ada trigger stok di tabel ini.** Perubahan stok sepenuhnya dikelola oleh PHP menggunakan PDO Transaction dengan `SELECT ... FOR UPDATE` untuk keamanan konkurensi.

---

### Tabel 6: `pembelian`

**Tujuan:** Header nota pembelian dari supplier (barang masuk).

> **🆕 Perubahan v2.0:** Tambah kolom `id_pengguna` sebagai FK ke `pengguna`.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_pembelian` | `INT` | `PK, AUTO_INCREMENT` | ID unik transaksi beli |
| `kode_pembelian` | `VARCHAR(30)` | `NOT NULL, UNIQUE` | Format: `PBL-YYYYMMDD-XXX` |
| `id_supplier` | `INT` | `NOT NULL, FK → supplier` | Wajib diisi; gunakan supplier "Lainnya" jika tidak diketahui |
| `id_pengguna` | `INT` | `NOT NULL, FK → pengguna` | 🆕 Siapa yang mencatat transaksi ini |
| `tanggal_pembelian` | `DATE` | `NOT NULL` | Tanggal transaksi |
| `total_harga` | `DECIMAL(14,2)` | `NOT NULL, DEFAULT 0.00` | Total nilai pembelian; dihitung dan di-UPDATE oleh PHP |
| `keterangan` | `TEXT` | `NULL` | Catatan tambahan (misal: "Beli di Pasar Glodok") |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu dicatat |

- **FK:**
  - `id_supplier → supplier(id_supplier)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
  - `id_pengguna → pengguna(id_pengguna)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
- **UNIQUE:** `kode_pembelian`

> **Catatan:** `id_supplier` sekarang **NOT NULL**. Untuk pembelian tanpa nota resmi, gunakan supplier default bernama **"Lainnya"** yang sudah di-seed saat setup database.

---

### Tabel 7: `detail_pembelian`

**Tujuan:** Rincian item per nota pembelian. Satu nota bisa berisi banyak varian.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_detail_pembelian` | `INT` | `PK, AUTO_INCREMENT` | ID unik baris detail |
| `id_pembelian` | `INT` | `NOT NULL, FK → pembelian` | Relasi ke nota induk |
| `id_varian` | `INT` | `NOT NULL, FK → varian_barang` | Varian yang dibeli |
| `jumlah` | `INT` | `NOT NULL, CHECK > 0` | Jumlah unit dibeli; minimal 1 |
| `harga_beli_satuan` | `DECIMAL(12,2)` | `NOT NULL, CHECK >= 0` | **Snapshot** harga beli saat transaksi |
| `subtotal` | `DECIMAL(14,2)` | `GENERATED ALWAYS AS (jumlah * harga_beli_satuan) STORED` | Dihitung otomatis database; tidak perlu diinput |

- **PK:** `id_detail_pembelian`
- **FK:**
  - `id_pembelian → pembelian(id_pembelian)` — `ON UPDATE CASCADE, ON DELETE CASCADE`
  - `id_varian → varian_barang(id_varian)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
- **CHECK:** `jumlah > 0`, `harga_beli_satuan >= 0`

---

### Tabel 8: `penjualan`

**Tujuan:** Header nota penjualan ke pelanggan (barang keluar).

> **🆕 Perubahan v2.0:** Tambah kolom `id_pengguna` sebagai FK ke `pengguna`.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_penjualan` | `INT` | `PK, AUTO_INCREMENT` | ID unik transaksi jual |
| `kode_penjualan` | `VARCHAR(30)` | `NOT NULL, UNIQUE` | Format: `JL-YYYYMMDD-XXX` |
| `id_pengguna` | `INT` | `NOT NULL, FK → pengguna` | 🆕 Siapa yang mencatat transaksi ini |
| `tanggal_penjualan` | `DATE` | `NOT NULL` | Tanggal transaksi |
| `total_harga` | `DECIMAL(14,2)` | `NOT NULL, DEFAULT 0.00` | Total nilai penjualan; dihitung dan di-UPDATE oleh PHP |
| `keterangan` | `TEXT` | `NULL` | Catatan tambahan (opsional) |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu dicatat |

- **PK:** `id_penjualan`
- **FK:** `id_pengguna → pengguna(id_pengguna)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
- **UNIQUE:** `kode_penjualan`

---

### Tabel 9: `detail_penjualan`

**Tujuan:** Rincian item per nota penjualan. PHP akan mengurangi stok secara eksplisit di dalam transaksi ini.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_detail_penjualan` | `INT` | `PK, AUTO_INCREMENT` | ID unik baris detail |
| `id_penjualan` | `INT` | `NOT NULL, FK → penjualan` | Relasi ke nota induk |
| `id_varian` | `INT` | `NOT NULL, FK → varian_barang` | Varian yang dijual |
| `jumlah` | `INT` | `NOT NULL, CHECK > 0` | Jumlah unit dijual; minimal 1 |
| `harga_jual_satuan` | `DECIMAL(12,2)` | `NOT NULL, CHECK > 0` | **Snapshot** harga jual saat transaksi; tidak berubah meskipun harga master diubah |
| `subtotal` | `DECIMAL(14,2)` | `GENERATED ALWAYS AS (jumlah * harga_jual_satuan) STORED` | Dihitung otomatis database |

- **PK:** `id_detail_penjualan`
- **FK:**
  - `id_penjualan → penjualan(id_penjualan)` — `ON UPDATE CASCADE, ON DELETE CASCADE`
  - `id_varian → varian_barang(id_varian)` — `ON UPDATE CASCADE, ON DELETE RESTRICT`
- **CHECK:** `jumlah > 0`, `harga_jual_satuan > 0`

---

### Mengapa Tidak Ada Tabel `mutasi_stok`?

Histori perubahan stok sudah dapat ditelusuri dari:
- Penambahan stok → `detail_pembelian` (JOIN ke `pembelian` untuk tanggal dan supplier)
- Pengurangan stok → `detail_penjualan` (JOIN ke `penjualan` untuk tanggal)

Menambahkan tabel `mutasi_stok` hanya akan menciptakan duplikasi data (redundansi) yang melanggar prinsip normalisasi. Perubahan stok dikelola atomik oleh PHP, bukan trigger.

---

## F. ERD (Entity Relationship Diagram)

```mermaid
erDiagram
    pengguna {
        int id_pengguna PK
        varchar username
        varchar password_hash
        varchar nama_lengkap
        timestamp created_at
    }

    kategori {
        int id_kategori PK
        varchar nama_kategori
        text deskripsi
        timestamp created_at
    }

    supplier {
        int id_supplier PK
        varchar nama_supplier
        varchar nama_kontak
        varchar no_telepon
        text alamat
        timestamp created_at
    }

    barang {
        int id_barang PK
        varchar kode_barang
        varchar nama_barang
        int id_kategori FK
        text deskripsi
        timestamp created_at
        timestamp updated_at
    }

    varian_barang {
        int id_varian PK
        int id_barang FK
        varchar kode_varian
        varchar nama_varian
        decimal harga_beli_terakhir
        decimal harga_jual
        int stok
        int stok_minimum
        timestamp updated_at
    }

    pembelian {
        int id_pembelian PK
        varchar kode_pembelian
        int id_supplier FK
        int id_pengguna FK
        date tanggal_pembelian
        decimal total_harga
        text keterangan
        timestamp created_at
    }

    detail_pembelian {
        int id_detail_pembelian PK
        int id_pembelian FK
        int id_varian FK
        int jumlah
        decimal harga_beli_satuan
        decimal subtotal
    }

    penjualan {
        int id_penjualan PK
        varchar kode_penjualan
        int id_pengguna FK
        date tanggal_penjualan
        decimal total_harga
        text keterangan
        timestamp created_at
    }

    detail_penjualan {
        int id_detail_penjualan PK
        int id_penjualan FK
        int id_varian FK
        int jumlah
        decimal harga_jual_satuan
        decimal subtotal
    }

    kategori    ||--o{ barang           : "mengkategorikan"
    barang      ||--o{ varian_barang    : "memiliki"
    supplier    |o--o{ pembelian        : "memasok"
    pengguna    ||--o{ pembelian        : "mencatat"
    pengguna    ||--o{ penjualan        : "mencatat"
    pembelian   ||--o{ detail_pembelian : "berisi"
    penjualan   ||--o{ detail_penjualan : "berisi"
    varian_barang ||--o{ detail_pembelian : "dibeli dalam"
    varian_barang ||--o{ detail_penjualan : "dijual dalam"
```

---

## G. Analisis Normalisasi (1NF → 2NF → 3NF)

### 1NF — Tidak Ada Kolom Multi-Nilai

**Syarat:** Setiap kolom hanya menyimpan satu nilai; tidak ada kelompok berulang.

❌ **Melanggar 1NF:**
```
barang_buruk: | id | nama | varian               |
              |  1 | Casing | iPhone13,iPhone14  |  ← satu kolom, banyak nilai
```

✅ **Benar (StokTrack):**
```
barang:        { id=1, nama="Casing HP" }
varian_barang: { id=1, id_barang=1, nama_varian="iPhone 13", stok=10 }
               { id=2, id_barang=1, nama_varian="iPhone 14", stok=5  }
```

### 2NF — Tidak Ada Ketergantungan Parsial

**Syarat:** Semua kolom non-key bergantung penuh pada seluruh PK.

❌ **Melanggar 2NF:**
```
detail_penjualan_buruk: PK = (id_penjualan, id_varian)
Kolom nama_barang hanya bergantung pada id_varian, bukan pada gabungan PK → parsial!
```

✅ **Benar (StokTrack):**
```
detail_penjualan: { id_penjualan, id_varian, jumlah, harga_jual_satuan }
-- nama_barang diambil via JOIN saat dibutuhkan, tidak disimpan ulang
```

### 3NF — Tidak Ada Ketergantungan Transitif

**Syarat:** Tidak ada kolom non-key yang bergantung pada kolom non-key lain.

❌ **Melanggar 3NF:**
```
barang_buruk: | id_barang | nama_barang | id_kategori | nama_kategori |
-- nama_kategori bergantung pada id_kategori, bukan id_barang → transitif!
```

✅ **Benar (StokTrack):**
```
barang:   { id_barang, nama_barang, id_kategori }
kategori: { id_kategori, nama_kategori }
-- nama_kategori diambil via JOIN
```

### Controlled Denormalization (Sengaja, Bukan Pelanggaran)

Kolom `harga_jual_satuan` dan `harga_beli_satuan` di tabel detail adalah **snapshot harga saat transaksi terjadi**. Ini terlihat seperti redundansi, namun merupakan keputusan desain yang disengaja dan benar karena:

> Jika harga master di `varian_barang.harga_jual` diubah bulan depan, laporan penjualan bulan lalu **harus tetap menampilkan harga lama**. Tanpa snapshot, laporan historis akan salah secara permanen.

Ini adalah praktik standar di semua sistem POS (Point of Sale) dan akuntansi.

---

## H. SQL DDL Lengkap (Revisi v2.0)

```sql
-- ============================================================
-- StokTrack Database DDL — Versi 2.1
-- Sistem Manajemen Inventaris Konter HP & Aksesoris
-- Kompatibel: MySQL 5.7+ / MariaDB 10.3+ (Laragon)
-- TIDAK menggunakan trigger untuk perubahan stok.
-- Stok dikelola sepenuhnya oleh PHP PDO Transaction.
-- kode_barang & kode_varian di-generate otomatis oleh PHP.
-- ============================================================

CREATE DATABASE IF NOT EXISTS stoktrack_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE stoktrack_db;

-- ============================================================
-- 1. TABEL PENGGUNA
-- ============================================================
CREATE TABLE IF NOT EXISTS pengguna (
    id_pengguna   INT          NOT NULL AUTO_INCREMENT,
    username      VARCHAR(50)  NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    nama_lengkap  VARCHAR(100) NOT NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_pengguna),
    UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Akun pengguna sistem (admin/pemilik konter)';

-- ============================================================
-- 2. TABEL KATEGORI
-- ============================================================
CREATE TABLE IF NOT EXISTS kategori (
    id_kategori   INT          NOT NULL AUTO_INCREMENT,
    nama_kategori VARCHAR(100) NOT NULL,
    deskripsi     TEXT         NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id_kategori),
    UNIQUE KEY uq_nama_kategori (nama_kategori)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Kategori barang dagangan';

-- ============================================================
-- 3. TABEL SUPPLIER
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
  COMMENT='Data toko grosir / supplier';

-- ============================================================
-- 4. TABEL BARANG (Master Produk)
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
  COMMENT='Master produk generik tanpa stok';

-- ============================================================
-- 5. TABEL VARIAN BARANG — ditambah kode_varian (UNIQUE)
-- ============================================================
CREATE TABLE IF NOT EXISTS varian_barang (
    id_varian           INT            NOT NULL AUTO_INCREMENT,
    id_barang           INT            NOT NULL,
    kode_varian         VARCHAR(30)    NOT NULL,
    nama_varian         VARCHAR(100)   NOT NULL,
    harga_beli_terakhir DECIMAL(12,2)  NOT NULL DEFAULT 0.00,
    harga_jual          DECIMAL(12,2)  NOT NULL,
    stok                INT            NOT NULL DEFAULT 0,
    stok_minimum        INT            NOT NULL DEFAULT 5,
    created_at          TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP
                                       ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id_varian),
    UNIQUE KEY uq_kode_varian (kode_varian),
    UNIQUE KEY uq_barang_varian (id_barang, nama_varian),
    INDEX idx_varian_barang (id_barang),

    CONSTRAINT fk_varian_barang
        FOREIGN KEY (id_barang) REFERENCES barang (id_barang)
        ON UPDATE CASCADE ON DELETE RESTRICT,

    CONSTRAINT chk_stok_tidak_negatif
        CHECK (stok >= 0),
    CONSTRAINT chk_harga_jual_positif
        CHECK (harga_jual > 0),
    CONSTRAINT chk_stok_minimum_valid
        CHECK (stok_minimum >= 0),
    CONSTRAINT chk_harga_beli_valid
        CHECK (harga_beli_terakhir >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Varian spesifik barang dengan stok dan harga; stok dikelola PHP';

-- ============================================================
-- 6. TABEL PEMBELIAN — ditambah id_pengguna (FK)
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
    UNIQUE KEY uq_kode_pembelian (kode_pembelian),
    INDEX idx_pembelian_supplier  (id_supplier),
    INDEX idx_pembelian_pengguna  (id_pengguna),
    INDEX idx_pembelian_tanggal   (tanggal_pembelian),

    CONSTRAINT fk_pembelian_supplier
        FOREIGN KEY (id_supplier) REFERENCES supplier (id_supplier)
        ON UPDATE CASCADE ON DELETE RESTRICT,

    CONSTRAINT fk_pembelian_pengguna
        FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Header nota transaksi pembelian dari supplier (barang masuk)';

-- ============================================================
-- 7. TABEL DETAIL PEMBELIAN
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

    CONSTRAINT chk_jumlah_beli_positif
        CHECK (jumlah > 0),
    CONSTRAINT chk_harga_beli_satuan_valid
        CHECK (harga_beli_satuan >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rincian item per nota pembelian; stok diupdate oleh PHP setelah INSERT';

-- ============================================================
-- 8. TABEL PENJUALAN — ditambah id_pengguna (FK)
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
    UNIQUE KEY uq_kode_penjualan (kode_penjualan),
    INDEX idx_penjualan_pengguna (id_pengguna),
    INDEX idx_penjualan_tanggal  (tanggal_penjualan),

    CONSTRAINT fk_penjualan_pengguna
        FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Header nota transaksi penjualan ke pelanggan (barang keluar)';

-- ============================================================
-- 9. TABEL DETAIL PENJUALAN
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

    CONSTRAINT chk_jumlah_jual_positif
        CHECK (jumlah > 0),
    CONSTRAINT chk_harga_jual_satuan_positif
        CHECK (harga_jual_satuan > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Rincian item per nota penjualan; stok diupdate oleh PHP setelah INSERT';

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
    v.stok                                        AS stok_saat_ini,
    v.stok_minimum,
    CASE
        WHEN v.stok  = 0             THEN 'Habis'
        WHEN v.stok <= v.stok_minimum THEN 'Hampir Habis'
        ELSE                              'Aman'
    END                                           AS status_stok,
    v.harga_beli_terakhir,
    v.harga_jual,
    (v.harga_jual - v.harga_beli_terakhir)        AS estimasi_margin,
    (v.stok * v.harga_beli_terakhir)              AS nilai_stok,
    v.updated_at                                  AS terakhir_diperbarui
FROM  varian_barang v
JOIN  barang        b ON v.id_barang   = b.id_barang
JOIN  kategori      k ON b.id_kategori = k.id_kategori
ORDER BY k.nama_kategori, b.nama_barang, v.nama_varian;

-- ============================================================
-- VIEW: Ringkasan Penjualan (Dashboard)
-- ============================================================
CREATE OR REPLACE VIEW vw_ringkasan_penjualan AS
SELECT
    p.id_penjualan,
    p.kode_penjualan,
    pg.nama_lengkap                       AS dicatat_oleh,
    p.tanggal_penjualan,
    COUNT(dp.id_detail_penjualan)         AS total_baris_item,
    SUM(dp.jumlah)                        AS total_unit_terjual,
    SUM(dp.subtotal)                      AS total_nilai_penjualan,
    p.keterangan,
    p.created_at
FROM  penjualan        p
JOIN  pengguna         pg ON p.id_pengguna   = pg.id_pengguna
LEFT JOIN detail_penjualan dp ON p.id_penjualan = dp.id_penjualan
GROUP BY
    p.id_penjualan, p.kode_penjualan, pg.nama_lengkap,
    p.tanggal_penjualan, p.keterangan, p.created_at
ORDER BY p.tanggal_penjualan DESC;

-- ============================================================
-- DATA AWAL (Seed)
-- ============================================================
INSERT INTO kategori (nama_kategori, deskripsi) VALUES
    ('Casing',     'Pelindung bodi untuk berbagai model handphone'),
    ('Charger',    'Adaptor pengisi daya berbagai watt dan konektor'),
    ('Kabel Data', 'Kabel transfer data dan pengisian daya'),
    ('Handphone',  'Unit handphone baru maupun bekas'),
    ('Aksesoris',  'Aksesoris lain: holder, earphone, dll');

-- Supplier default "Lainnya" — digunakan jika sumber pembelian tidak spesifik
INSERT INTO supplier (nama_supplier, nama_kontak, no_telepon, alamat) VALUES
    ('Lainnya', NULL, NULL, 'Supplier umum / tidak tercatat');

-- Akun admin default — password: admin123
-- PENTING: Generate ulang hash ini dengan PHP sebelum dipakai!
-- Jalankan di terminal: php -r "echo password_hash('admin123', PASSWORD_BCRYPT);"
INSERT INTO pengguna (username, password_hash, nama_lengkap) VALUES
    ('firman', '$2y$10$GantiHashIniDenganOutputPhpPasswordHash', 'Firman');

-- ============================================================
-- FORMAT AUTO-GENERATE KODE (diimplementasikan di PHP)
-- ============================================================
-- kode_barang  : CSG-0001, CHR-0001, KBL-0001, HP-0001, AKS-0001
--                (prefix 3 huruf dari kategori + 4 digit urutan)
-- kode_varian  : CSG-0001-V01, CSG-0001-V02, dst.
--                (kode_barang + -V + nomor urut varian)
-- kode_pembelian : PBL-YYYYMMDD-XXX  (misal: PBL-20261021-001)
-- kode_penjualan : JL-YYYYMMDD-XXX   (misal: JL-20261021-001)
```

---

## I. Mekanisme Transaksi Database

### Prinsip Utama

Semua operasi yang mengubah lebih dari satu tabel **wajib** dibungkus dalam PDO Transaction. Tidak ada trigger untuk perubahan stok — PHP yang bertanggung jawab penuh agar logika bisnis tetap transparan dan mudah di-debug.

---

### 1. Menyimpan Transaksi Penjualan (dengan Pengamanan Stok)

```php
function simpanPenjualan(PDO $pdo, int $idPengguna, array $header, array $items): int
{
    $pdo->beginTransaction();
    try {

        // LANGKAH 1: INSERT header penjualan
        $stmt = $pdo->prepare("
            INSERT INTO penjualan
                (kode_penjualan, id_pengguna, tanggal_penjualan, total_harga, keterangan)
            VALUES
                (:kode, :id_pengguna, :tanggal, 0, :keterangan)
        ");
        $stmt->execute([
            ':kode'        => $header['kode_penjualan'],
            ':id_pengguna' => $idPengguna,
            ':tanggal'     => $header['tanggal'],
            ':keterangan'  => $header['keterangan'] ?? null,
        ]);
        $idPenjualan = $pdo->lastInsertId();

        $totalHarga = 0;
        foreach ($items as $item) {

            // LANGKAH 2: Kunci baris stok dengan SELECT FOR UPDATE
            // Ini mencegah dua proses membaca stok bersamaan sebelum salah satu menguranginya.
            $stmtCek = $pdo->prepare("
                SELECT stok, harga_jual
                FROM   varian_barang
                WHERE  id_varian = :id_varian
                FOR UPDATE
            ");
            $stmtCek->execute([':id_varian' => $item['id_varian']]);
            $varian = $stmtCek->fetch(PDO::FETCH_ASSOC);

            // LANGKAH 3: Validasi stok di PHP sebelum lanjut
            if (!$varian || $varian['stok'] < $item['jumlah']) {
                throw new RuntimeException(
                    "Stok tidak mencukupi untuk varian ID {$item['id_varian']}."
                );
            }

            // LANGKAH 4: INSERT detail penjualan (snapshot harga saat ini)
            $stmtDetail = $pdo->prepare("
                INSERT INTO detail_penjualan
                    (id_penjualan, id_varian, jumlah, harga_jual_satuan)
                VALUES
                    (:id_penjualan, :id_varian, :jumlah, :harga)
            ");
            $stmtDetail->execute([
                ':id_penjualan' => $idPenjualan,
                ':id_varian'    => $item['id_varian'],
                ':jumlah'       => $item['jumlah'],
                ':harga'        => $varian['harga_jual'],  // snapshot harga saat ini
            ]);

            // LANGKAH 5: UPDATE stok secara eksplisit (bersyarat, aman)
            // WHERE stok >= jumlah memastikan tidak pernah negatif meski ada race condition
            $stmtStok = $pdo->prepare("
                UPDATE varian_barang
                SET    stok = stok - :jumlah
                WHERE  id_varian = :id_varian
                  AND  stok >= :jumlah
            ");
            $stmtStok->execute([
                ':jumlah'    => $item['jumlah'],
                ':id_varian' => $item['id_varian'],
            ]);

            // Jika UPDATE tidak mengubah baris (rowCount = 0), stok sudah tidak cukup
            if ($stmtStok->rowCount() === 0) {
                throw new RuntimeException(
                    "Stok tidak mencukupi (race condition) untuk varian ID {$item['id_varian']}."
                );
            }

            $totalHarga += $item['jumlah'] * $varian['harga_jual'];
        }

        // LANGKAH 6: UPDATE total_harga di header
        $pdo->prepare("
            UPDATE penjualan SET total_harga = :total WHERE id_penjualan = :id
        ")->execute([':total' => $totalHarga, ':id' => $idPenjualan]);

        $pdo->commit();
        return $idPenjualan;

    } catch (Exception $e) {
        $pdo->rollBack();
        // Semua INSERT dan UPDATE dibatalkan; stok tidak berubah
        throw $e;
    }
}
```

---

### 2. Menyimpan Transaksi Pembelian

```php
function simpanPembelian(PDO $pdo, int $idPengguna, array $header, array $items): int
{
    $pdo->beginTransaction();
    try {

        // LANGKAH 1: INSERT header pembelian
        $stmt = $pdo->prepare("
            INSERT INTO pembelian
                (kode_pembelian, id_supplier, id_pengguna, tanggal_pembelian, total_harga, keterangan)
            VALUES
                (:kode, :id_supplier, :id_pengguna, :tanggal, 0, :keterangan)
        ");
        $stmt->execute([
            ':kode'        => $header['kode_pembelian'],
            ':id_supplier' => $header['id_supplier'] ?? null,
            ':id_pengguna' => $idPengguna,
            ':tanggal'     => $header['tanggal'],
            ':keterangan'  => $header['keterangan'] ?? null,
        ]);
        $idPembelian = $pdo->lastInsertId();

        $totalHarga = 0;
        foreach ($items as $item) {

            // LANGKAH 2: INSERT detail pembelian (snapshot harga beli)
            $pdo->prepare("
                INSERT INTO detail_pembelian
                    (id_pembelian, id_varian, jumlah, harga_beli_satuan)
                VALUES
                    (:id_pembelian, :id_varian, :jumlah, :harga)
            ")->execute([
                ':id_pembelian' => $idPembelian,
                ':id_varian'    => $item['id_varian'],
                ':jumlah'       => $item['jumlah'],
                ':harga'        => $item['harga_beli_satuan'],
            ]);

            // LANGKAH 3: Tambah stok dan update harga_beli_terakhir
            $pdo->prepare("
                UPDATE varian_barang
                SET stok                = stok + :jumlah,
                    harga_beli_terakhir = :harga
                WHERE id_varian = :id_varian
            ")->execute([
                ':jumlah'    => $item['jumlah'],
                ':harga'     => $item['harga_beli_satuan'],
                ':id_varian' => $item['id_varian'],
            ]);

            $totalHarga += $item['jumlah'] * $item['harga_beli_satuan'];
        }

        // LANGKAH 4: UPDATE total_harga header
        $pdo->prepare("
            UPDATE pembelian SET total_harga = :total WHERE id_pembelian = :id
        ")->execute([':total' => $totalHarga, ':id' => $idPembelian]);

        $pdo->commit();
        return $idPembelian;

    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}
```

---

### 3. Membatalkan Transaksi dan Mengembalikan Stok

```php
function batalkanPenjualan(PDO $pdo, int $idPenjualan): void
{
    $pdo->beginTransaction();
    try {
        // LANGKAH 1: Ambil semua detail sebelum dihapus
        $stmt = $pdo->prepare("
            SELECT id_varian, jumlah
            FROM   detail_penjualan
            WHERE  id_penjualan = :id
        ");
        $stmt->execute([':id' => $idPenjualan]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // LANGKAH 2: Kembalikan stok untuk setiap item
        $stmtRollback = $pdo->prepare("
            UPDATE varian_barang
            SET stok = stok + :jumlah
            WHERE id_varian = :id_varian
        ");
        foreach ($items as $item) {
            $stmtRollback->execute([
                ':jumlah'    => $item['jumlah'],
                ':id_varian' => $item['id_varian'],
            ]);
        }

        // LANGKAH 3: Hapus detail penjualan (ON DELETE CASCADE juga bisa)
        $pdo->prepare("DELETE FROM detail_penjualan WHERE id_penjualan = :id")
            ->execute([':id' => $idPenjualan]);

        // LANGKAH 4: Hapus header penjualan
        $pdo->prepare("DELETE FROM penjualan WHERE id_penjualan = :id")
            ->execute([':id' => $idPenjualan]);

        $pdo->commit();

    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}
```

> **Prinsip yang sama berlaku untuk membatalkan pembelian**, namun langkah 2 adalah **mengurangi stok** (bukan menambah), dan langkah 3–4 menghapus dari `detail_pembelian` dan `pembelian`.

---

### 4. Memasukkan Stok Awal (Stok Opname)

Saat sistem pertama kali digunakan, stok fisik di konter belum tercatat. Ada dua cara:

**Cara A — Edit langsung di form varian barang** *(Paling sederhana)*
```php
// Tidak memerlukan transaksi pembelian; langsung update kolom stok
$pdo->prepare("
    UPDATE varian_barang
    SET stok = :stok_awal
    WHERE id_varian = :id_varian
")->execute([
    ':stok_awal' => $stokFisik,
    ':id_varian' => $idVarian,
]);
```

**Cara B — Buat transaksi pembelian "Stok Awal"** *(Direkomendasikan untuk audit trail)*
- Buat supplier bernama **"Stok Awal / Opname"** di tabel `supplier`.
- Buat transaksi pembelian dengan supplier tersebut dan tanggal hari pertama pakai.
- Seluruh barang dan jumlahnya dimasukkan sebagai detail pembelian.
- Stok akan bertambah melalui mekanisme `simpanPembelian()` seperti biasa.
- Keuntungan: histori perubahan stok tercatat sejak awal.

---

### 5. Perhitungan Subtotal dan Total — Aturan Konsistensi

| Nilai | Di Mana Dihitung | Mekanisme |
|-------|-----------------|-----------|
| `subtotal` per baris | Database | `GENERATED ALWAYS AS (jumlah * harga_satuan) STORED` — otomatis, tidak bisa dimanipulasi |
| `total_harga` per nota | PHP | Dijumlahkan di PHP dari semua item dalam loop, lalu di-`UPDATE` ke tabel header setelah semua detail tersimpan |

> **Aturan:** Jangan pernah menghitung `total_harga` dengan `SUM(subtotal)` di query terpisah setelah commit. Hitung di PHP dalam loop yang sama dengan loop INSERT detail, sehingga jika ada item yang gagal tersimpan, total otomatis ikut di-rollback.

---

### 6. Keamanan Transaksi Bersamaan (Race Condition)

Meskipun StokTrack single-user, ada skenario edge case: dua tab browser terbuka dan keduanya submit form penjualan bersamaan untuk barang yang sama.

**Solusi yang diterapkan (double-lock):**
1. `SELECT ... FOR UPDATE` — mengunci baris di `varian_barang` sehingga proses kedua harus menunggu sampai proses pertama commit atau rollback.
2. `UPDATE ... WHERE stok >= jumlah` — bahkan jika kunci dilewati, kondisi ini memastikan stok tidak pernah dikurangi menjadi negatif (UPDATE akan mempengaruhi 0 baris dan dideteksi via `rowCount()`).

---

## J. Rencana Pengerjaan (Roadmap Implementasi)

| Tahap | Nama Tahap | Cakupan | Estimasi Kesulitan |
|-------|-----------|---------|-------------------|
| **1** | Setup Database | Buat `stoktrack_db`, jalankan DDL, verifikasi tabel & views, buat `config/database.php` dengan PDO | ⭐⭐ Mudah |
| **2** | Autentikasi | Halaman login, `password_verify()`, session management, proteksi halaman, logout | ⭐⭐ Mudah |
| **3** | Master: Kategori & Supplier | CRUD kategori dan supplier, validasi form, pesan sukses/error | ⭐⭐ Mudah |
| **4** | Master: Barang & Varian | CRUD barang (dropdown kategori), CRUD varian per barang (kode_varian, nama, harga, stok_minimum) | ⭐⭐⭐ Sedang |
| **5** | Stok Awal | Form input stok awal per varian (Cara A) atau via transaksi pembelian "Stok Opname" (Cara B) | ⭐⭐ Mudah |
| **6** | Transaksi Pembelian | Form nota beli (header + dynamic rows JS), PDO Transaction, auto-generate kode, histori | ⭐⭐⭐⭐ Agak Sulit |
| **7** | Transaksi Penjualan | Form nota jual, cek stok real-time (AJAX), PDO Transaction + SELECT FOR UPDATE, histori, cetak nota | ⭐⭐⭐⭐ Agak Sulit |
| **8** | Laporan & Dashboard | Dashboard (view stok, penjualan hari ini), laporan stok per status, laporan transaksi per periode | ⭐⭐⭐ Sedang |

```
[1] DB Setup → [2] Login → [3] Kategori & Supplier → [4] Barang & Varian
    → [5] Stok Awal → [6] Pembelian → [7] Penjualan → [8] Laporan
```

---

*Dokumen ini adalah panduan teknis resmi untuk implementasi StokTrack v1.0 (Revisi v2.0). Versi sebelumnya tersimpan di `01_rancangan_database.v1.bak.md`.*

---
**Akhir Dokumen — 01_rancangan_database.md (v2.0)**
