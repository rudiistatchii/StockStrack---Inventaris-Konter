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

Database `stoktrack_db` (v2.2) terdiri dari **11 tabel** dalam empat kelompok:

- **Master Data:** `pengguna`, `kategori`, `supplier`, `barang`, `varian_barang`
- **Transaksi Pembelian:** `pembelian`, `detail_pembelian`
- **Transaksi Penjualan:** `penjualan`, `detail_penjualan`
- **Audit Trail & Kartu Stok:** `log_stok`, `log_harga`

---

### Tabel 1: `pengguna`

**Tujuan:** Menyimpan akun login multi-peran (`superadmin` pemilik toko, `admin` manajer, dan `kasir` staf konter).

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_pengguna` | `INT` | `PK, AUTO_INCREMENT` | ID unik pengguna |
| `username` | `VARCHAR(50)` | `NOT NULL, UNIQUE` | Nama login, tidak boleh duplikat |
| `password_hash` | `VARCHAR(255)` | `NOT NULL` | Hash bcrypt; tidak pernah simpan plaintext |
| `nama_lengkap` | `VARCHAR(100)` | `NOT NULL` | Nama asli untuk tampilan UI |
| `role` | `ENUM('superadmin', 'admin', 'kasir')` | `NOT NULL, DEFAULT 'kasir'` | Pembatasan hak akses RBAC berjenjang |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu akun dibuat |
| `terakhir_login` | `DATETIME` | `NULL DEFAULT NULL` | Pencatatan waktu login terakhir |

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

### Tabel 10: `log_stok` (Audit Trail Kartu Stok)

**Tujuan:** Menyimpan jejak audit lengkap setiap pergerakan stok (`stok_awal`, `penyesuaian`, `pembelian`, `batal_pembelian`, `penjualan`, `batal_penjualan`) agar pemilik toko dapat melacak selisih stok opname secara transparan. Perubahan stok tetap dikelola atomik oleh PHP PDO Transaction (bukan oleh trigger pengubah stok) sehingga kode nota & user aktif ikut tercatat.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_log` | `INT` | `PK, AUTO_INCREMENT` | ID unik entri log |
| `id_varian` | `INT` | `NULL, FK → varian_barang` | Referensi varian (`ON DELETE SET NULL` agar riwayat tetap tersimpan) |
| `id_pengguna` | `INT` | `NULL, FK → pengguna` | Petugas yang memicu mutasi |
| `kode_varian` | `VARCHAR(30)` | `NOT NULL` | Snapshot SKU varian |
| `nama_produk` | `VARCHAR(255)` | `NOT NULL` | Snapshot nama barang + varian |
| `jenis_mutasi` | `ENUM(...)` | `NOT NULL` | Kategori mutasi (`stok_awal`, `penyesuaian`, `pembelian`, `batal_pembelian`, `penjualan`, `batal_penjualan`) |
| `stok_sebelum` | `INT` | `NOT NULL` | Saldo stok sebelum aksi |
| `perubahan` | `INT` | `NOT NULL` | Selisih unit (`+` masuk / `-` keluar) |
| `stok_sesudah` | `INT` | `NOT NULL` | Saldo stok setelah aksi |
| `referensi` | `VARCHAR(60)` | `NULL` | Nomor nota (`BL-...` / `PJ-...`) atau `OPNAME-...` |
| `keterangan` | `TEXT` | `NULL` | Catatan detail mutasi |
| `created_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu pencatatan audit |

---

### Tabel 11: `log_harga` (Audit Trail Perubahan Harga via Trigger)

**Tujuan:** Mencatat secara otomatis di tingkat DBMS setiap perubahan `harga_beli_terakhir` atau `harga_jual` pada `varian_barang` melalui Trigger `trg_after_update_harga_varian`.

| Nama Kolom | Tipe Data | Constraint | Alasan |
|------------|-----------|------------|--------|
| `id_log_harga` | `INT` | `PK, AUTO_INCREMENT` | ID unik log harga |
| `id_varian` | `INT` | `NULL, FK → varian_barang` | Varian terkait (`ON DELETE SET NULL`) |
| `kode_varian` | `VARCHAR(30)` | `NOT NULL` | Snapshot SKU varian |
| `harga_beli_lama` | `DECIMAL(12,2)` | `NOT NULL, DEFAULT 0.00` | Harga kulakan sebelum update |
| `harga_beli_baru` | `DECIMAL(12,2)` | `NOT NULL, DEFAULT 0.00` | Harga kulakan sesudah update |
| `harga_jual_lama` | `DECIMAL(12,2)` | `NOT NULL, DEFAULT 0.00` | Harga jual sebelum update |
| `harga_jual_baru` | `DECIMAL(12,2)` | `NOT NULL, DEFAULT 0.00` | Harga jual sesudah update |
| `sumber_perubahan` | `VARCHAR(80)` | `NOT NULL` | Penanda pemicu perubahan |
| `changed_at` | `TIMESTAMP` | `DEFAULT CURRENT_TIMESTAMP` | Waktu perubahan harga |

---

## F. ERD (Entity Relationship Diagram)

```mermaid
erDiagram
    pengguna {
        int id_pengguna PK
        varchar username UK
        varchar password_hash
        varchar nama_lengkap
        enum role
        timestamp created_at
        datetime terakhir_login
    }

    kategori {
        int id_kategori PK
        varchar nama_kategori UK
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
        varchar kode_barang UK
        varchar nama_barang
        int id_kategori FK
        text deskripsi
        timestamp created_at
        timestamp updated_at
    }

    varian_barang {
        int id_varian PK
        int id_barang FK
        varchar kode_varian UK
        varchar nama_varian
        decimal harga_beli_terakhir
        decimal harga_jual
        int stok
        int stok_minimum
        timestamp created_at
        timestamp updated_at
    }

    pembelian {
        int id_pembelian PK
        varchar kode_pembelian UK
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
        varchar kode_penjualan UK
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

    log_stok {
        int id_log PK
        int id_varian FK
        int id_pengguna FK
        varchar kode_varian
        varchar nama_produk
        enum jenis_mutasi
        int stok_sebelum
        int perubahan
        int stok_sesudah
        varchar referensi
        text keterangan
        timestamp created_at
    }

    log_harga {
        int id_log_harga PK
        int id_varian FK
        varchar kode_varian
        decimal harga_beli_lama
        decimal harga_beli_baru
        decimal harga_jual_lama
        decimal harga_jual_baru
        varchar sumber_perubahan
        timestamp changed_at
    }

    kategori      ||--o{ barang           : "mengkategorikan (1:N)"
    barang        ||--o{ varian_barang    : "memiliki (1:N)"
    supplier      ||--o{ pembelian        : "memasok (1:N)"
    pengguna      ||--o{ pembelian        : "mencatat (1:N)"
    pengguna      ||--o{ penjualan        : "mencatat (1:N)"
    pembelian     ||--|{ detail_pembelian : "berisi (1:N wajib)"
    penjualan     ||--|{ detail_penjualan : "berisi (1:N wajib)"
    varian_barang ||--o{ detail_pembelian : "dibeli dalam (M:N terurai)"
    varian_barang ||--o{ detail_penjualan : "dijual dalam (M:N terurai)"
    varian_barang ||--o{ log_stok         : "diaudit pada"
    pengguna      ||--o{ log_stok         : "memicu mutasi"
    varian_barang ||--o{ log_harga        : "diaudit harganya"
```

### Penguraian Relasi M:N & Batasan Partisipasi
- **Relasi M:N `pembelian` ↔ `varian_barang`** diurai menjadi entitas asosiatif `detail_pembelian` (`pembelian 1:N detail_pembelian`, `varian_barang 1:N detail_pembelian`). Partisipasi `pembelian` terhadap `detail_pembelian` adalah wajib (*total participation*, minimal 1 item per nota), sedangkan `supplier` wajib memiliki referensi pada `pembelian` (`id_supplier NOT NULL`).
- **Relasi M:N `penjualan` ↔ `varian_barang`** diurai menjadi entitas asosiatif `detail_penjualan` (`penjualan 1:N detail_penjualan`, `varian_barang 1:N detail_penjualan`).
- **Audit Trail (`log_stok`, `log_harga`)** menggunakan *optional participation* (`ON DELETE SET NULL`) terhadap `varian_barang` dan `pengguna` agar riwayat audit tetap utuh walaupun akun staf atau varian non-transaksi dihapus.

---

## G. Analisis Normalisasi (UNF → 1NF → 2NF → 3NF)

Pengujian normalisasi dilakukan pada **dokumen transaksi utama Nota Pembelian/Penjualan Konter HP** (dari struk/faktur mentah konter hingga skema relasional bebas anomali).

### 1. UNF (Unnormalized Form)
Pada pencatatan buku nota manual konter HP sebelum terkomputerisasi, satu baris faktur nota menggabungkan header transaksi, data kasir/supplier, dan daftar barang berulang (*repeating groups*) dalam satu tabel besar:

```text
Faktur_Mentah_UNF (
  kode_nota, tanggal, metode_bayar, nama_kasir, username_kasir, role_kasir,
  [kode_barang, nama_barang, nama_kategori, deskripsi_kategori,
   kode_varian, nama_varian, jumlah, harga_jual_satuan, subtotal] -- grup berulang
)
```

**Masalah UNF:** Kolom barang/varian berisi daftar nilai berulang (*multi-valued / repeating groups*), sulit di-query dengan SQL, dan memicu anomali data besar.

### 2. 1NF (First Normal Form — Atomik & Tanpa Grup Berulang)
**Syarat:** Setiap atribut bernilai atomik (tunggal), tidak ada kolom multi-nilai atau *repeating group*, dan setiap baris teridentifikasi kunci utama komposit `(kode_nota, kode_varian)`.

- **Hasil Dekomposisi 1NF:** Memecah kelompok berulang sehingga setiap baris nota hanya memuat **1 item varian**, dan memecah atribut gabungan (`varian: iPhone 13, iPhone 14` → 1 baris per varian).
- **Anomali yang Masih Terjadi di 1NF:**
  - *Insertion Anomaly:* Tidak dapat menambah varian produk baru atau kategori baru sebelum ada nota transaksi yang mencatatnya.
  - *Update Anomaly:* Jika `nama_barang` atau `nama_kategori` berubah, harus mengubah seluruh baris nota lampau satu per satu.
  - *Deletion Anomaly:* Jika satu-satunya nota yang menjual produk tertentu dihapus, informasi master produk & kategori ikut hilang.

### 3. 2NF (Second Normal Form — Bebas Ketergantungan Parsial)
**Syarat:** Sudah memenuhi 1NF dan **semua atribut non-key bergantung fungsional penuh pada seluruh Primary Key**, bukan hanya sebagian PK komposit `(id_penjualan, id_varian)`.

- **Masalah pada 1NF:** Atribut `tanggal_penjualan`, `id_pengguna`, `nama_kasir` hanya bergantung pada `id_penjualan` (parsial); sedangkan `kode_varian`, `nama_varian`, `nama_barang`, `nama_kategori` hanya bergantung pada `id_varian` (parsial).
- **Solusi 2NF:** Memisahkan header transaksi (`penjualan` / `pembelian`), master produk & varian (`barang`, `varian_barang`), dan tabel asosiatif detail (`detail_penjualan`, `detail_pembelian`) yang hanya menyimpan atribut yang bergantung penuh pada `(id_penjualan, id_varian)` yaitu `jumlah` dan `harga_jual_satuan`.
- **Hasil:** Anomali penyisipan, pembaruan header nota, dan penghapusan detail item kini teratasi.

### 4. 3NF (Third Normal Form — Bebas Ketergantungan Transitif)
**Syarat:** Sudah memenuhi 2NF dan **tidak ada atribut non-key yang bergantung secara transitif pada PK melalui atribut non-key lain**.

- **Contoh Pelanggaran Transitif (jika digabung):**
  1. `barang (id_barang → id_kategori → nama_kategori)` — `nama_kategori` bergantung transitif melalui `id_kategori`.
  2. `penjualan (id_penjualan → id_pengguna → nama_lengkap, role)` — data petugas bergantung transitif melalui `id_pengguna`.
  3. `pembelian (id_pembelian → id_supplier → nama_supplier, no_telepon, alamat)` — data grosir bergantung transitif melalui `id_supplier`.
  4. `varian_barang (id_varian → id_barang → nama_barang, id_kategori)` — identitas induk barang bergantung transitif melalui `id_barang`.
- **Solusi 3NF StokTrack:** Memisahkan entitas referensi ke tabel mandiri `kategori`, `supplier`, `pengguna`, `barang`, dan `varian_barang` sehingga seluruh atribut non-key hanya bergantung langsung pada PK tabelnya masing-masing:
  - *Bebas Insertion Anomaly:* Kategori, supplier, pengguna, dan produk dapat ditambah kapan saja tanpa menunggu transaksi.
  - *Bebas Update Anomaly:* Mengubah nama kategori/supplier/barang cukup dilakukan pada **1 baris** di tabel masternya.
  - *Bebas Deletion Anomaly:* Menghapus nota transaksi (pembatalan) tidak menghapus master barang, kategori, maupun data supplier.

### Controlled Denormalization (Snapshot Harga & Kolom Audit)
Kolom `harga_jual_satuan` (`detail_penjualan`), `harga_beli_satuan` (`detail_pembelian`), serta `kode_varian`/`nama_produk` (`log_stok`) adalah **snapshot historis yang disengaja**:
> Jika harga master pada `varian_barang` berubah di bulan berikutnya, laporan transaksi historis **tetap akurat menggunakan harga saat transaksi terjadi**. Ini merupakan praktik standar akuntansi & POS.

---

## H. Ringkasan Implementasi Skrip SQL Lengkap (v2.2)

Skrip SQL final siap impor beserta seluruh objek lanjutan DBMS dan data sampel (15–20 baris per tabel) tersimpan di [database/stoktrack_v2.sql](../database/stoktrack_v2.sql), meliputi:
- **11 Tabel Relasional:** `pengguna`, `kategori`, `supplier`, `barang`, `varian_barang`, `pembelian`, `detail_pembelian`, `penjualan`, `detail_penjualan`, `log_stok`, `log_harga`.
- **3 Database Views:** `vw_stok_barang`, `vw_ringkasan_penjualan`, `vw_ringkasan_pembelian`.
- **2 Stored Functions:** `fn_status_stok()`, `fn_hitung_margin_persen()`.
- **2 Stored Procedures:** `sp_rekap_kategori_penjualan(p_tgl_mulai, p_tgl_selesai)` (menggunakan `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `GROUP BY`, `HAVING`) dan `sp_barang_perlu_restok(p_batas_tambahan)`.
- **2 Triggers:** `trg_before_detail_penjualan_cek_stok` (penjaga stok sisi DBMS) dan `trg_after_update_harga_varian` (audit perubahan harga ke `log_harga`).
- **Format Auto-Kode PHP:** `kode_barang` (`CSG-0001`, `CHR-0001`), `kode_varian` (`CSG-0001-01`), `kode_pembelian` (`BL-YYYYMMDD-XXXX`), `kode_penjualan` (`PJ-YYYYMMDD-XXXX`).

---

## I. Mekanisme Transaksi Database

### Prinsip Utama

Semua operasi yang mengubah lebih dari satu tabel **wajib** dibungkus dalam PDO Transaction (`beginTransaction`, `commit`, `rollBack`) dengan penguncian baris `FOR UPDATE`. Trigger DBMS digunakan untuk validasi penjaga stok (`trg_before_detail_penjualan_cek_stok`) serta audit perubahan harga (`trg_after_update_harga_varian`), sementara mutasi stok fisik & kartu stok `log_stok` tetap dikelola atomik oleh PHP.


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
