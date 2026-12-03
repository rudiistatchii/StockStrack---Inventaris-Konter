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
├── bin/                # Utilitas akun melalui CLI
├── database/           # stoktrack_v2.sql DDL & seed data
├── docs/               # Rancangan, diagram, laporan, presentasi & screenshot
├── public/             # Entry points web & assets (CSS/JS)
├── storage/logs/       # Log error aplikasi
├── tests/              # Automated test suites (run_all.php)
└── views/              # Header/footer layouts & error pages
```

---

## Cara Instalasi di Lokal (Laragon)

### Persyaratan

* Git untuk clone repositori.
* Laragon dengan Apache dan MySQL/MariaDB. Header skrip SQL mencantumkan target MySQL 8.0+ atau MariaDB 10.3+.
* PHP 8.x dengan ekstensi `pdo_mysql`. Runner pengujian saat ini dikonfigurasi untuk PHP 8.3.33.
* Ekstensi PHP `curl` untuk pengujian autentikasi HTTP.
* Folder `storage/logs` dapat ditulis oleh proses PHP.

Jalankan `php -v` dan `php -m` di terminal untuk memeriksa versi dan ekstensi aktif. Jika perintah `php` belum dikenali, gunakan terminal Laragon atau tambahkan folder PHP yang dipakai ke PATH.

### Langkah Instalasi

1. Buka PowerShell dan clone repositori ke folder `C:\laragon\www\stocktrack`.
   ```powershell
   Set-Location C:\laragon\www
   git clone https://github.com/rudiistatchii/StockStrack---Inventaris-Konter.git stocktrack
   Set-Location stocktrack
   ```
2. Nyalakan **Apache** dan **MySQL** di Laragon (**Start All**).
3. Import file `database/stoktrack_v2.sql` melalui phpMyAdmin (`http://localhost/phpmyadmin`) atau CLI MySQL.
   Skrip ini membuat database `stoktrack_db`, struktur tabel, objek database, dan data contoh. Untuk instalasi baru, gunakan database kosong agar data contoh tidak berbenturan dengan data sebelumnya.

   Alternatif melalui klien MySQL dari terminal Laragon, lalu jalankan `SOURCE` di prompt MySQL.
   ```text
   mysql -u root -p
   ```
   ```sql
   SOURCE C:/laragon/www/stocktrack/database/stoktrack_v2.sql;
   ```
   Tekan Enter saat diminta password jika akun root lokal memakai password kosong.
4. Sesuaikan kredensial database pada `config/database.php` bila berbeda dari default Laragon (`root`, password kosong).
5. Buka di browser:
   ```text
   http://localhost/stocktrack/public/
   ```
6. Jika baru clone atau mengalami kendala login awal di mode development, jalankan sinkronisasi akun via:
   ```text
   http://localhost/stocktrack/public/sync_akun.php
   ```
   Klik **Jalankan Sinkronisasi Sekarang** pada halaman tersebut. Proses ini melengkapi struktur akun dan tabel log stok serta mengatur ulang password akun `firman` dan `admin` menjadi `admin123`. Utilitas ini tersedia saat `APP_ENV` bernilai `development` di `config/app.php`.

### Konfigurasi

Pengaturan koneksi berada di `config/database.php`.

| Pengaturan | Nilai bawaan |
|---|---|
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | `3306` |
| `DB_NAME` | `stoktrack_db` |
| `DB_USER` | `root` |
| `DB_PASS` | String kosong |
| `DB_CHARSET` | `utf8mb4` |

Lingkungan aplikasi diatur melalui `APP_ENV` pada `config/app.php`. Nilai awalnya `development`, dan zona waktu aplikasi adalah `Asia/Jakarta`. Nilai `production` menonaktifkan utilitas sinkronisasi akun.

### Akun Default

| Role | Username | Password |
|------|----------|----------|
| Pemilik Toko (`superadmin`) | `firman` | `admin123` |
| Administrator (`admin`) | `admin` | `admin123` |

Kredensial di atas berlaku setelah sinkronisasi akun. Setelah login, gunakan menu Profil untuk mengganti password. Pengelolaan akun tersedia pada halaman `public/pengguna.php` sesuai hak akses pengguna.

Status akun juga dapat diperiksa dari direktori utama proyek dengan utilitas CLI.

```powershell
php bin/manage_user.php status
php bin/manage_user.php set-password firman
```

Perintah kedua meminta password baru secara interaktif.

---

## Menjalankan Pengujian Otomatis

Jalankan pengujian pada database pengembangan berisi data contoh. Sejumlah pengujian membuat, mengubah, dan menghapus data melalui koneksi di `config/database.php`.

1. Aktifkan Apache dan MySQL, lalu import `database/stoktrack_v2.sql`.
2. Pastikan alamat `http://localhost/stocktrack/public/` dapat diakses. Pengujian HTTP memakai alamat tersebut secara langsung.
3. Aktifkan ekstensi `pdo_mysql` dan `curl` pada PHP CLI.
4. Periksa variabel `$php` di `tests/run_all.php`. Sesuaikan dengan lokasi `php.exe` di komputer Anda. Nilai saat ini adalah `C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe`.
5. Jalankan perintah berikut dari direktori utama proyek.

```powershell
php tests/run_all.php
```

Jika PHP belum tersedia di PATH, gunakan path lengkap, misalnya pada instalasi yang sesuai dengan konfigurasi runner.

```powershell
& 'C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe' tests/run_all.php
```

Pengujian tertentu dapat dijalankan secara terpisah.

```powershell
php tests/test_pembelian_transaksi.php
php tests/test_penjualan_transaksi.php
php tests/test_db_advanced_features.php
```

Runner menjalankan semua berkas `tests/test_*.php` dan menampilkan status berdasarkan exit code setiap proses. Periksa juga keluaran pengujian individual saat menelusuri kegagalan assertion.

## Dokumentasi Proyek

* Rancangan tabel, relasi, dan fitur database tersedia dalam dokumen rancangan. [Rancangan database](docs/01_rancangan_database.md)
* Diagram hubungan entitas tersedia sebagai gambar. [ERD](docs/erd_stoktrack_formal.png)
* Susunan komponen aplikasi tersedia dalam diagram arsitektur. [Arsitektur sistem](docs/arsitektur_stoktrack_formal.png)
* Laporan teknis UAS tersedia dalam format PDF dan Word. [PDF](docs/Laporan_Teknis_UAS_StokTrack.pdf) · [Word](docs/Laporan_Teknis_UAS_StokTrack.docx)
* Materi presentasi UAS tersedia dalam format PDF dan PowerPoint. [PDF](docs/Presentasi_UAS_StokTrack.pdf) · [PowerPoint](docs/Presentasi_UAS_StokTrack.pptx)
* Riwayat laporan pengerjaan tersedia dalam folder laporan progres. [Laporan progres](docs/laporan_progres/)

### Tampilan Aplikasi

Dashboard menampilkan ringkasan aktivitas toko.

![Dashboard StokTrack](docs/screenshots/ss_dashboard.png)

Terminal kasir digunakan untuk mencatat transaksi penjualan.

![Terminal kasir StokTrack](docs/screenshots/ss_kasir_pos.png)

Laporan stok menampilkan kondisi persediaan barang.

![Laporan stok StokTrack](docs/screenshots/ss_laporan_stok.png)

## Penanganan Kendala

| Kendala | Langkah pemeriksaan |
|---|---|
| `php` tidak dikenali | Gunakan terminal Laragon, tambahkan folder PHP ke PATH, atau jalankan `php.exe` melalui path lengkap. |
| `could not find driver` | Aktifkan `pdo_mysql` pada `php.ini` yang digunakan. Periksa lokasi konfigurasi PHP CLI dengan `php --ini`. |
| `curl_init` tidak ditemukan saat tes | Aktifkan ekstensi `curl` pada PHP CLI dan periksa hasil `php -m`. |
| Koneksi database gagal | Pastikan MySQL aktif, database `stoktrack_db` sudah dibuat, serta host, port, username, dan password pada `config/database.php` sesuai. |
| Login akun bawaan gagal | Pada lingkungan development, buka `sync_akun.php` dan jalankan sinkronisasi. Proses ini mengatur ulang password kedua akun bawaan. |
| Sinkronisasi menampilkan HTTP 403 | Periksa `APP_ENV` di `config/app.php`. Utilitas sinkronisasi tersedia pada mode `development`. |
| Halaman aplikasi atau tes HTTP menghasilkan 404 | Pastikan Apache aktif, proyek berada di `C:\laragon\www\stocktrack`, dan URL menyertakan `/stocktrack/public/`. |
| View, function, procedure, atau trigger belum tersedia | Periksa hasil import `database/stoktrack_v2.sql` dan izin akun database untuk membuat objek tersebut. |
| Runner gagal menemukan PHP | Sesuaikan variabel `$php` pada `tests/run_all.php` dengan lokasi PHP yang terpasang. |
| Halaman menampilkan kesalahan server | Periksa `storage/logs/app_error.log` dan pastikan folder log dapat ditulis. |
