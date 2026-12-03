# StokTrack — Sistem Manajemen Inventaris & Kasir Konter HP

Aplikasi web manajemen inventaris, kulakan barang, kasir *Point of Sale* (POS), dan laporan keuangan untuk konter handphone & aksesoris. Dibangun sebagai proyek akhir mata kuliah **Sistem Basis Data (S1 Sistem Informasi — Universitas Lampung)** dengan studi kasus UMKM Konter HP milik Mas Firman.

---

## Fitur Utama

1. **Autentikasi & Hak Akses Berjenjang (Multi-Tier RBAC)**
   * 3 tingkat peran: **Super Admin (Pemilik Toko)**, **Admin (Manajer)**, dan **Kasir (Staf)**.
   * Pembatasan menu dan akses halaman manajerial untuk kasir, serta fitur **Profil & Ganti Kata Sandi Mandiri** (`public/profil.php`).
   * Proteksi *bcrypt password hashing*, session hardening (`HttpOnly`, `SameSite=Lax`), dan token CSRF di seluruh formulir POST.

2. **Master Data Produk Multi-Varian & Auto-SKU (`public/barang.php`)**
   * Manajemen kategori barang (`public/kategori.php`) dan data pemasok/grosir (`public/supplier.php`).
   * Satu produk master dapat memiliki banyak varian warna/model HP lengkap dengan batas stok minimum dan auto-generate `kode_barang` & `kode_varian`.
   * Kasir memiliki akses *read-only* untuk mengecek ketersediaan stok.

3. **Transaksi Barang Masuk / Kulakan (`public/pembelian.php`)**
   * Pencatatan faktur multi-item dari supplier secara atomik (PDO Transaction ACID).
   * Otomatis menambah stok fisik dan memperbarui `harga_beli_terakhir`.
   * Mendukung **Pembatalan Faktur & Rollback Stok (KF-14)** dengan validasi agar stok tidak pernah minus jika sebagian barang sudah terjual.

4. **Terminal Kasir POS (`public/penjualan.php`)**
   * Pencarian cepat & dukungan *barcode scanner* SKU dengan dropdown *autocomplete*, serta **Modal Katalog Barang** dengan refresh stok real-time (AJAX).
   * Kalkulasi otomatis total belanja, tombol nominal uang cepat, perhitungan kembalian, serta dukungan metode bayar **Tunai, QRIS, Transfer Bank, dan Kartu Debit**.
   * Cetak struk thermal 58mm/80mm dan penguncian baris database `SELECT ... FOR UPDATE` + double-lock `WHERE stok >= ?`.
   * Mendukung **Pembatalan Nota Penjualan & Pengembalian Stok (KF-14)** oleh Admin/Pemilik Toko.

5. **Laporan, Valuasi Aset & Audit Mutasi Stok (`public/laporan.php`)**
   * Laporan Stok Inventaris (prioritas `Habis` & `Hampir Habis`, valuasi aset toko).
   * Laporan Penjualan, Rekap Omzet per Metode Pembayaran, dan Estimasi Laba per Produk.
   * Laporan Pembelian per Supplier/Periode.
   * **Audit Log Mutasi Stok (`log_stok`)** untuk mencatat stok awal, penyesuaian manual, pembelian, penjualan, dan pembatalan nota.
   * Mendukung **Export CSV** dan tata letak **Cetak (`@media print`)**.

---

## Teknologi & Struktur Folder

* **Backend:** PHP 8.x Native + PDO (Prepared Statements & ACID Transaction)
* **Database:** MySQL / MariaDB (11 tabel relasional + 3 Views `vw_stok_barang`, `vw_ringkasan_penjualan`, `vw_ringkasan_pembelian` + 2 Stored Functions + 2 Stored Procedures + 2 Triggers)
* **Frontend:** HTML5, CSS3, Vanilla JavaScript
* **Lingkungan:** Laragon / Apache

```text
stocktrack/
├── app/
│   ├── helpers/        # sanitize, session, response, icon, stock_log
│   └── middleware/     # auth & RBAC guard
├── config/             # app.php & database.php
├── database/           # stoktrack_v2.sql DDL & seed data
├── docs/               # 01_rancangan_database.md
├── public/             # Entry points web & assets (CSS/JS)
├── tests/              # Automated test suites (run_all.php)
└── views/              # Header/footer layouts & error pages
```

---

## Cara Instalasi di Lokal (Laragon)

1. Clone repositori ke folder `C:\laragon\www\stocktrack`:
   ```bash
   git clone https://github.com/rudiistatchii/StockStrack---Inventaris-Konter.git stocktrack
   ```
2. Nyalakan **Apache** dan **MySQL** di Laragon (**Start All**).
3. Import file `database/stoktrack_v2.sql` melalui phpMyAdmin (`http://localhost/phpmyadmin`) atau CLI MySQL.
4. Sesuaikan kredensial database pada `config/database.php` bila berbeda dari default Laragon (`root`, password kosong).
5. Buka di browser:
   ```text
   http://localhost/stocktrack/public/
   ```
6. Jika baru clone atau mengalami kendala login awal di mode development, jalankan sinkronisasi akun via:
   ```text
   http://localhost/stocktrack/public/sync_akun.php
   ```

### Akun Default
| Role | Username | Password |
|------|----------|----------|
| Pemilik Toko (`superadmin`) | `firman` | `admin123` |
| Administrator (`admin`) | `admin` | `admin123` |

---

## Menjalankan Pengujian Otomatis

```powershell
php tests/run_all.php
```
