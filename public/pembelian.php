<?php
/**
 * Modul Transaksi: Barang Masuk / Pembelian (Kulakan dari Supplier)
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 * 
 * Tahap 6:
 * - Pencatatan faktur kulakan dari supplier
 * - Input multi-item dinamis (varian barang, kuantitas, harga beli satuan)
 * - Otomatisasi penambahan stok fisik (stok = stok + jumlah)
 * - Pembaruan harga modal terakhir (harga_beli_terakhir)
 * - Transaksi atomik database PDO (ACID) & audit trail pencatat
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/helpers/stock_log.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Wajib Login & Peran Manajerial (Admin / Pemilik Toko)
requireAuth('login.php');
requireAdmin('penjualan.php');

$currentUser = getCurrentUser();
$pdo = getDbConnection();

$action = $_GET['action'] ?? '';

// =========================================================================
// HELPER: Auto-generate Kode Pembelian (Format: BL-YYYYMMDD-XXXX)
// =========================================================================
function generateKodePembelian(PDO $pdo): string
{
    $prefix = 'BL-' . date('Ymd') . '-';
    $stmt = $pdo->prepare("
        SELECT kode_pembelian 
        FROM pembelian 
        WHERE kode_pembelian LIKE ? 
        ORDER BY id_pembelian DESC 
        LIMIT 1
    ");
    $stmt->execute([$prefix . '%']);
    $lastCode = $stmt->fetchColumn();

    if ($lastCode) {
        $lastSeq = (int) substr($lastCode, -4);
        $nextSeq = $lastSeq + 1;
    } else {
        $nextSeq = 1;
    }

    return sprintf('%s%04d', $prefix, $nextSeq);
}

// =========================================================================
// 1. PROSES FORM (POST: CREATE PEMBELIAN)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validasi Keamanan Token CSRF
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.');
        redirect('pembelian.php');
    }

    if ($action === 'create') {
        $idSupplier       = (int) ($_POST['id_supplier'] ?? 0);
        $rawKode          = strtoupper(cleanInput($_POST['kode_pembelian'] ?? ''));
        $tanggalPembelian = cleanInput($_POST['tanggal_pembelian'] ?? date('Y-m-d'));
        $keterangan       = cleanInput($_POST['keterangan'] ?? '');
        $itemsInput       = $_POST['items'] ?? [];

        // 1. Validasi Supplier
        if ($idSupplier <= 0) {
            setFlash('error', 'Pemasok / Toko Grosir wajib dipilih.');
            redirect('pembelian.php');
        }

        $chkSup = $pdo->prepare("SELECT COUNT(*) FROM supplier WHERE id_supplier = ?");
        $chkSup->execute([$idSupplier]);
        if ((int)$chkSup->fetchColumn() === 0) {
            setFlash('error', 'Pemasok yang dipilih tidak terdaftar di sistem.');
            redirect('pembelian.php');
        }

        // 2. Validasi Tanggal
        if ($tanggalPembelian === '' || !strtotime($tanggalPembelian)) {
            setFlash('error', 'Format tanggal pembelian tidak valid.');
            redirect('pembelian.php');
        }

        // 3. Tentukan Kode Pembelian
        if ($rawKode === '') {
            $kodePembelian = generateKodePembelian($pdo);
        } else {
            if (mb_strlen($rawKode) > 30) {
                setFlash('error', 'Kode / Nomor faktur pembelian maksimal 30 karakter.');
                redirect('pembelian.php');
            }
            // Cek duplikasi kode pembelian
            $chkKode = $pdo->prepare("SELECT COUNT(*) FROM pembelian WHERE kode_pembelian = ?");
            $chkKode->execute([$rawKode]);
            if ((int)$chkKode->fetchColumn() > 0) {
                setFlash('error', "Nomor faktur/kode pembelian '{$rawKode}' sudah pernah digunakan.");
                redirect('pembelian.php');
            }
            $kodePembelian = $rawKode;
        }

        // 4. Validasi Item Barang Masuk
        if (!is_array($itemsInput) || empty($itemsInput)) {
            setFlash('error', 'Minimal harus memasukkan satu item barang yang dibeli.');
            redirect('pembelian.php');
        }

        $validItems = [];
        $selectedVariants = [];

        foreach ($itemsInput as $idx => $it) {
            $idVar = (int) ($it['id_varian'] ?? 0);
            $qty   = (int) ($it['jumlah'] ?? 0);
            $rawPrice = cleanInput($it['harga_beli_satuan'] ?? '');

            // Lewati baris yang belum memilih barang dan jumlahnya 0
            if ($idVar <= 0 && $qty <= 0 && $rawPrice === '') {
                continue;
            }

            if ($idVar <= 0) {
                setFlash('error', "Baris #" . ($idx + 1) . ": Barang varian belum dipilih.");
                redirect('pembelian.php');
            }

            if (in_array($idVar, $selectedVariants, true)) {
                setFlash('error', "Terdapat barang varian yang duplikat pada baris rincian. Gabungkan jumlah unitnya dalam satu baris.");
                redirect('pembelian.php');
            }
            $selectedVariants[] = $idVar;

            if ($qty <= 0) {
                setFlash('error', "Baris #" . ($idx + 1) . ": Jumlah unit barang masuk wajib lebih besar dari 0.");
                redirect('pembelian.php');
            }

            if ($rawPrice === '' || !is_numeric($rawPrice) || (float) $rawPrice < 0) {
                setFlash('error', "Baris #" . ($idx + 1) . ": Harga beli satuan tidak boleh bernilai negatif.");
                redirect('pembelian.php');
            }

            $price = (float) $rawPrice;

            $validItems[] = [
                'id_varian'         => $idVar,
                'jumlah'            => $qty,
                'harga_beli_satuan' => $price,
                'subtotal'          => $qty * $price
            ];
        }

        if (empty($validItems)) {
            setFlash('error', 'Belum ada rincian barang masuk yang valid untuk disimpan.');
            redirect('pembelian.php');
        }

        // Hitung total belanja
        $totalBelanja = array_sum(array_column($validItems, 'subtotal'));
        $idPengguna = (int) ($currentUser['id_pengguna'] ?? 1);

        // Pastikan tabel audit log tersedia di luar transaksi
        ensureStockLogTable($pdo);

        // 5. Eksekusi Transaksi Database Atomik (ACID)
        try {
            $pdo->beginTransaction();

            // A. Simpan Header Nota Pembelian
            $stmtHeader = $pdo->prepare("
                INSERT INTO pembelian (kode_pembelian, id_supplier, id_pengguna, tanggal_pembelian, total_harga, keterangan)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmtHeader->execute([
                $kodePembelian,
                $idSupplier,
                $idPengguna,
                $tanggalPembelian,
                $totalBelanja,
                $keterangan !== '' ? $keterangan : null
            ]);
            $idPembelian = (int) $pdo->lastInsertId();

            // B. Simpan Detail Item & Perbarui Stok serta Harga Modal Terakhir
            $stmtDetail = $pdo->prepare("
                INSERT INTO detail_pembelian (id_pembelian, id_varian, jumlah, harga_beli_satuan)
                VALUES (?, ?, ?, ?)
            ");

            $stmtLockVar = $pdo->prepare("
                SELECT v.stok, v.kode_varian, v.nama_varian, b.nama_barang
                FROM varian_barang v
                JOIN barang b ON b.id_barang = v.id_barang
                WHERE v.id_varian = ?
                FOR UPDATE
            ");

            $stmtUpdateStok = $pdo->prepare("
                UPDATE varian_barang 
                SET stok = stok + ?, 
                    harga_beli_terakhir = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id_varian = ?
            ");

            $totalUnitMasuk = 0;
            foreach ($validItems as $item) {
                $stmtLockVar->execute([$item['id_varian']]);
                $varInfo = $stmtLockVar->fetch(PDO::FETCH_ASSOC);
                if (!$varInfo) {
                    throw new RuntimeException("Varian barang ID #{$item['id_varian']} tidak ditemukan.");
                }

                $stmtDetail->execute([
                    $idPembelian,
                    $item['id_varian'],
                    $item['jumlah'],
                    $item['harga_beli_satuan']
                ]);

                $stmtUpdateStok->execute([
                    $item['jumlah'],
                    $item['harga_beli_satuan'],
                    $item['id_varian']
                ]);

                $stokSebelum = (int) $varInfo['stok'];
                $stokSesudah = $stokSebelum + (int) $item['jumlah'];
                recordStockLog(
                    $pdo,
                    (int) $item['id_varian'],
                    $idPengguna,
                    $varInfo['kode_varian'],
                    $varInfo['nama_barang'] . ' - ' . $varInfo['nama_varian'],
                    'pembelian',
                    $stokSebelum,
                    $stokSesudah,
                    $kodePembelian,
                    'Barang masuk dari faktur pembelian'
                );

                $totalUnitMasuk += $item['jumlah'];
            }

            $pdo->commit();

            setFlash('success', "Transaksi barang masuk '{$kodePembelian}' berhasil dicatat! {$totalUnitMasuk} unit barang telah otomatis ditambahkan ke stok fisik toko.");
            redirect('pembelian.php');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[PEMBELIAN_ERROR] " . $e->getMessage());
            setFlash('error', "Gagal menyimpan transaksi barang masuk: " . $e->getMessage());
            redirect('pembelian.php');
        }
    }

    // B. BATALKAN TRANSAKSI PEMBELIAN (KF-14: ROLLBACK STOK AMAN)
    if ($action === 'cancel') {
        $idPembelian = (int) ($_POST['id_pembelian'] ?? 0);
        if ($idPembelian <= 0) {
            setFlash('error', 'ID transaksi pembelian tidak valid.');
            redirect('pembelian.php');
        }

        $idPengguna = (int) ($currentUser['id_pengguna'] ?? 1);
        ensureStockLogTable($pdo);

        try {
            $pdo->beginTransaction();

            $stmtNota = $pdo->prepare("SELECT id_pembelian, kode_pembelian FROM pembelian WHERE id_pembelian = ? FOR UPDATE");
            $stmtNota->execute([$idPembelian]);
            $nota = $stmtNota->fetch(PDO::FETCH_ASSOC);

            if (!$nota) {
                throw new RuntimeException('Nota pembelian tidak ditemukan atau sudah dibatalkan sebelumnya.');
            }

            $stmtDet = $pdo->prepare("SELECT id_varian, jumlah FROM detail_pembelian WHERE id_pembelian = ?");
            $stmtDet->execute([$idPembelian]);
            $items = $stmtDet->fetchAll(PDO::FETCH_ASSOC);

            $stmtLockVar = $pdo->prepare("
                SELECT v.stok, v.kode_varian, v.nama_varian, b.nama_barang
                FROM varian_barang v
                JOIN barang b ON b.id_barang = v.id_barang
                WHERE v.id_varian = ?
                FOR UPDATE
            ");
            $stmtRollbackStok = $pdo->prepare("
                UPDATE varian_barang
                SET stok = stok - ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id_varian = ? AND stok >= ?
            ");

            foreach ($items as $it) {
                $idVar = (int) $it['id_varian'];
                $qty   = (int) $it['jumlah'];

                $stmtLockVar->execute([$idVar]);
                $varInfo = $stmtLockVar->fetch(PDO::FETCH_ASSOC);

                if (!$varInfo || (int) $varInfo['stok'] < $qty) {
                    $namaLabel = $varInfo ? ($varInfo['nama_barang'] . ' - ' . $varInfo['nama_varian']) : ("Varian #{$idVar}");
                    $sisa = $varInfo ? (int) $varInfo['stok'] : 0;
                    throw new RuntimeException("Nota '{$nota['kode_pembelian']}' tidak dapat dibatalkan karena stok '{$namaLabel}' sudah berkurang/terjual (Sisa stok: {$sisa}, qty faktur: {$qty}).");
                }

                $stmtRollbackStok->execute([$qty, $idVar, $qty]);
                if ($stmtRollbackStok->rowCount() === 0) {
                    throw new RuntimeException("Gagal mengurangi stok pada pembatalan faktur '{$nota['kode_pembelian']}'.");
                }

                $stokSebelum = (int) $varInfo['stok'];
                recordStockLog(
                    $pdo,
                    $idVar,
                    $idPengguna,
                    $varInfo['kode_varian'],
                    $varInfo['nama_barang'] . ' - ' . $varInfo['nama_varian'],
                    'batal_pembelian',
                    $stokSebelum,
                    $stokSebelum - $qty,
                    $nota['kode_pembelian'],
                    'Pembatalan nota pembelian (stok dikembalikan)'
                );
            }

            $pdo->prepare("DELETE FROM detail_pembelian WHERE id_pembelian = ?")->execute([$idPembelian]);
            $pdo->prepare("DELETE FROM pembelian WHERE id_pembelian = ?")->execute([$idPembelian]);

            $pdo->commit();

            setFlash('success', "Nota pembelian '{$nota['kode_pembelian']}' berhasil dibatalkan dan stok barang telah disesuaikan kembali.");
            redirect('pembelian.php');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[PEMBELIAN_CANCEL_ERROR] " . $e->getMessage());
            setFlash('error', $e->getMessage());
            redirect('pembelian.php');
        }
    }
}

// =========================================================================
// 2. QUERY DAFTAR RIWAYAT TRANSAKSI PEMBELIAN
// =========================================================================
$searchQuery = cleanInput($_GET['q'] ?? '');
$filterSupplier = (int) ($_GET['id_supplier'] ?? 0);
$filterTglMulai = cleanInput($_GET['tgl_mulai'] ?? '');
$filterTglSelesai = cleanInput($_GET['tgl_selesai'] ?? '');

$sql = "
    SELECT 
        p.id_pembelian,
        p.kode_pembelian,
        p.tanggal_pembelian,
        p.total_harga,
        p.keterangan,
        p.created_at,
        s.nama_supplier,
        pg.nama_lengkap AS nama_petugas,
        COUNT(dp.id_detail_pembelian) AS total_item,
        COALESCE(SUM(dp.jumlah), 0) AS total_unit
    FROM pembelian p
    JOIN supplier s ON s.id_supplier = p.id_supplier
    JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
    LEFT JOIN detail_pembelian dp ON dp.id_pembelian = p.id_pembelian
";

$where = [];
$params = [];

if ($searchQuery !== '') {
    $where[] = "(p.kode_pembelian LIKE ? OR s.nama_supplier LIKE ? OR p.keterangan LIKE ?)";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
}

if ($filterSupplier > 0) {
    $where[] = "p.id_supplier = ?";
    $params[] = $filterSupplier;
}

if ($filterTglMulai !== '') {
    $where[] = "p.tanggal_pembelian >= ?";
    $params[] = $filterTglMulai;
}

if ($filterTglSelesai !== '') {
    $where[] = "p.tanggal_pembelian <= ?";
    $params[] = $filterTglSelesai;
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(" AND ", $where);
}

$sql .= "
    GROUP BY 
        p.id_pembelian, p.kode_pembelian, p.tanggal_pembelian, 
        p.total_harga, p.keterangan, p.created_at, s.nama_supplier, pg.nama_lengkap
    ORDER BY p.tanggal_pembelian DESC, p.id_pembelian DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarPembelian = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Ambil daftar supplier untuk dropdown filter & modal
$listSupplier = $pdo->query("SELECT id_supplier, nama_supplier, no_telepon FROM supplier ORDER BY nama_supplier ASC")->fetchAll(PDO::FETCH_ASSOC);

// Ambil data seluruh varian produk aktif untuk form transaksi barang masuk
$listVarianStmt = $pdo->query("
    SELECT 
        v.id_varian,
        v.kode_varian,
        v.nama_varian,
        v.stok,
        v.harga_beli_terakhir,
        v.harga_jual,
        b.nama_barang,
        k.nama_kategori
    FROM varian_barang v
    JOIN barang b ON b.id_barang = v.id_barang
    JOIN kategori k ON k.id_kategori = b.id_kategori
    ORDER BY b.nama_barang ASC, v.nama_varian ASC
");
$listVarian = $listVarianStmt->fetchAll(PDO::FETCH_ASSOC);

// Jika ada request detail modal via query param ?view_detail=ID
$detailNota = null;
$detailItems = [];
$viewDetailId = (int) ($_GET['view_detail'] ?? 0);
if ($viewDetailId > 0) {
    $stmtNota = $pdo->prepare("
        SELECT 
            p.*,
            s.nama_supplier,
            s.nama_kontak,
            s.no_telepon,
            s.alamat AS alamat_supplier,
            pg.nama_lengkap AS nama_petugas
        FROM pembelian p
        JOIN supplier s ON s.id_supplier = p.id_supplier
        JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
        WHERE p.id_pembelian = ?
    ");
    $stmtNota->execute([$viewDetailId]);
    $detailNota = $stmtNota->fetch(PDO::FETCH_ASSOC);

    if ($detailNota) {
        $stmtItems = $pdo->prepare("
            SELECT 
                dp.*,
                v.kode_varian,
                v.nama_varian,
                b.nama_barang,
                k.nama_kategori
            FROM detail_pembelian dp
            JOIN varian_barang v ON v.id_varian = dp.id_varian
            JOIN barang b ON b.id_barang = v.id_barang
            JOIN kategori k ON k.id_kategori = b.id_kategori
            WHERE dp.id_pembelian = ?
            ORDER BY dp.id_detail_pembelian ASC
        ");
        $stmtItems->execute([$viewDetailId]);
        $detailItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
    }
}

$activeMenu = 'pembelian';
$pageTitle = 'Barang Masuk (Pembelian)';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('masuk', '', 20) ?> Transaksi Barang Masuk (Pembelian)</h1>
            <p>
                Catat nota kulakan barang dari supplier/toko grosir. Stok fisik barang akan otomatis bertambah dan harga modal diperbarui secara atomik.
            </p>
        </div>
        <button type="button" class="btn" onclick="openCreateModal()">
            <?= icon('plus', '', 14) ?> Catat Barang Masuk Baru
        </button>
    </div>

    <!-- Filter & Pencarian -->
    <div class="filter-bar" style="flex-wrap: wrap; gap: 10px;">
        <form action="pembelian.php" method="GET" class="search-form" style="display: flex; gap: 8px; flex-wrap: wrap; width: 100%;">
            <input 
                type="text" 
                name="q" 
                class="search-input" 
                placeholder="Cari no. faktur / supplier / keterangan..." 
                value="<?= e($searchQuery) ?>"
                style="flex: 1; min-width: 220px;"
            >

            <select name="id_supplier" class="form-control" style="width: auto; min-width: 170px;">
                <option value="">-- Semua Supplier --</option>
                <?php foreach ($listSupplier as $sup): ?>
                    <option value="<?= $sup['id_supplier'] ?>" <?= $filterSupplier === (int)$sup['id_supplier'] ? 'selected' : '' ?>>
                        <?= e($sup['nama_supplier']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div style="display: flex; align-items: center; gap: 6px;">
                <label style="font-size: 12px; color: var(--text-secondary); white-space: nowrap;">Dari:</label>
                <input type="date" name="tgl_mulai" class="form-control" value="<?= e($filterTglMulai) ?>" style="width: auto;">
            </div>

            <div style="display: flex; align-items: center; gap: 6px;">
                <label style="font-size: 12px; color: var(--text-secondary); white-space: nowrap;">Sampai:</label>
                <input type="date" name="tgl_selesai" class="form-control" value="<?= e($filterTglSelesai) ?>" style="width: auto;">
            </div>

            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('search', '', 13) ?> Saring</button>
            <?php if ($searchQuery !== '' || $filterSupplier > 0 || $filterTglMulai !== '' || $filterTglSelesai !== ''): ?>
                <a href="pembelian.php" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <span style="font-size: 13px; color: var(--text-secondary); margin-top: 4px;">
            Total: <strong><?= count($daftarPembelian) ?></strong> transaksi tercatat
        </span>
    </div>

    <!-- Tabel Data Transaksi Pembelian -->
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px; text-align: center;">No</th>
                    <th>No. Faktur / Nota</th>
                    <th>Tanggal</th>
                    <th>Supplier / Toko Grosir</th>
                    <th style="text-align: center;">Item &amp; Kuantitas</th>
                    <th style="text-align: right;">Total Biaya Belanja</th>
                    <th>Dicatat Oleh</th>
                    <th style="text-align: center; width: 150px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarPembelian)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; color: var(--text-secondary); padding: 35px;">
                            Belum ada riwayat transaksi barang masuk yang tercatat. Klik tombol <strong>Catat Barang Masuk Baru</strong> di atas untuk memulai kulakan.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarPembelian as $idx => $p): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong style="font-family: monospace; font-size: 13.5px; color: var(--primary-hover);">
                                    <?= e($p['kode_pembelian']) ?>
                                </strong>
                                <?php if (!empty($p['keterangan'])): ?>
                                    <div style="font-size: 11.5px; color: var(--text-muted); margin-top: 2px;">
                                        <?= e($p['keterangan']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="color: var(--text-main); font-weight: 500;">
                                <?= formatTanggal($p['tanggal_pembelian']) ?>
                            </td>
                            <td>
                                <strong style="color: var(--text-main);"><?= e($p['nama_supplier']) ?></strong>
                            </td>
                            <td style="text-align: center;">
                                <span class="badge-count">
                                    <?= (int)$p['total_item'] ?> varian
                                </span>
                                <div style="font-size: 12px; color: var(--text-secondary); font-weight: 600; margin-top: 3px;">
                                    <?= (int)$p['total_unit'] ?> unit masuk
                                </div>
                            </td>
                            <td style="text-align: right; font-weight: 700; color: var(--primary-dark); font-size: 14px;">
                                <?= formatRupiah($p['total_harga']) ?>
                            </td>
                            <td>
                                <span style="font-size: 12.5px; color: var(--text-secondary);">
                                    <?= icon('user', '', 12) ?> <?= e($p['nama_petugas']) ?>
                                </span>
                            </td>
                            <td style="text-align: center;">
                                <div class="action-btns" style="justify-content: center;">
                                    <button 
                                        type="button" 
                                        class="btn btn-secondary btn-sm"
                                        onclick="openDetailModal(<?= (int)$p['id_pembelian'] ?>)"
                                        title="Lihat Rincian Faktur Pembelian"
                                    >
                                        <?= icon('view', '', 13) ?> Detail
                                    </button>
                                    <button 
                                        type="button" 
                                        class="btn btn-danger btn-sm"
                                        onclick="confirmCancelPembelian(<?= (int)$p['id_pembelian'] ?>, <?= htmlspecialchars(json_encode($p['kode_pembelian']), ENT_QUOTES, 'UTF-8') ?>)"
                                        title="Batalkan Faktur &amp; Kembalikan Stok"
                                    >
                                        <?= icon('delete', '', 13) ?>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL TAMBAH BARANG MASUK (PEMBELIAN)                                  -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalCreatePembelian">
    <div class="modal-dialog modal-dialog-large" style="max-width: 900px;">
        <form action="pembelian.php?action=create" method="POST" id="formCreatePembelian" autocomplete="off">
            <?= csrfField() ?>
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('plus', '', 15) ?> Catat Nota Barang Masuk (Kulakan)</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalCreatePembelian')">&times;</button>
            </div>
            <div class="modal-body" style="max-height: calc(85vh - 130px); overflow-y: auto;">
                <!-- 1. INFORMASI NOTA -->
                <h4 style="font-size: 13px; font-weight: 700; color: var(--primary-hover); margin-bottom: 12px; text-transform: uppercase;">
                    1. Informasi Faktur / Nota Pembelian
                </h4>

                <div class="form-row">
                    <div class="form-group">
                        <label for="create_kode_beli" class="form-label">No. Faktur / Nota Pembelian</label>
                        <input 
                            type="text" 
                            id="create_kode_beli" 
                            name="kode_pembelian" 
                            class="form-control" 
                            placeholder="Otomatis bila kosong (BL-YYYYMMDD-XXXX)" 
                            maxlength="30"
                        >
                        <small style="font-size: 11.5px; color: var(--text-muted); margin-top: 3px; display: block;">
                            Bisa disesuaikan dengan nomor nota fisik dari toko grosir.
                        </small>
                    </div>

                    <div class="form-group">
                        <label for="create_id_supplier" class="form-label">Pemasok / Toko Grosir <span style="color:var(--danger)">*</span></label>
                        <select id="create_id_supplier" name="id_supplier" class="form-control" required>
                            <option value="">-- Pilih Supplier --</option>
                            <?php foreach ($listSupplier as $sup): ?>
                                <option value="<?= $sup['id_supplier'] ?>"><?= e($sup['nama_supplier']) ?><?= !empty($sup['no_telepon']) ? ' (' . e($sup['no_telepon']) . ')' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="create_tgl_beli" class="form-label">Tanggal Transaksi <span style="color:var(--danger)">*</span></label>
                        <input 
                            type="date" 
                            id="create_tgl_beli" 
                            name="tanggal_pembelian" 
                            class="form-control" 
                            value="<?= date('Y-m-d') ?>" 
                            required
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="create_keterangan" class="form-label">Keterangan / Catatan Tambahan (Opsional)</label>
                    <input 
                        type="text" 
                        id="create_keterangan" 
                        name="keterangan" 
                        class="form-control" 
                        placeholder="Contoh: Kulakan mingguan grosir Harco / Pengiriman via ekspedisi J&T"
                    >
                </div>

                <!-- 2. RINCIAN ITEM BARANG MASUK -->
                <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px dashed var(--border-color); padding-top: 16px; margin: 20px 0 10px;">
                    <div>
                        <h4 style="font-size: 13px; font-weight: 700; color: var(--primary-hover); margin: 0; text-transform: uppercase;">
                            2. Rincian Barang Masuk
                        </h4>
                        <p style="font-size: 12px; color: var(--text-secondary); margin: 3px 0 0;">
                            Pilih varian produk, masukkan jumlah unit masuk, dan sesuaikan harga beli modalnya.
                        </p>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="addPurchaseRow()" style="font-size: 12px; padding: 5px 12px; white-space: nowrap;">
                        <?= icon('plus', '', 12) ?> Tambah Baris Barang
                    </button>
                </div>

                <div id="purchaseItemsContainer" style="display: flex; flex-direction: column; gap: 10px; margin-bottom: 14px;">
                    <!-- Baris item dinamis akan dimuat oleh JavaScript -->
                </div>

                <!-- RINGKASAN TOTAL BELANJA REALTIME -->
                <div style="background: var(--surface-subtle); border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center; margin-top: 12px;">
                    <div>
                        <div style="font-size: 12px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Total Kuantitas</div>
                        <div style="font-size: 16px; font-weight: 700; color: var(--primary-dark);" id="summaryTotalQty">0 Unit</div>
                    </div>
                    <div style="text-align: right;">
                        <div style="font-size: 12px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Total Biaya Belanja</div>
                        <div style="font-size: 20px; font-weight: 800; color: var(--primary-hover);" id="summaryGrandTotal">Rp 0</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCreatePembelian')">Batal</button>
                <button type="submit" class="btn">Simpan Barang Masuk</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL LIHAT DETAIL NOTA PEMBELIAN                                      -->
<!-- ======================================================================= -->
<div class="modal-overlay <?= $detailNota ? 'active' : '' ?>" id="modalDetailPembelian">
    <div class="modal-dialog modal-dialog-large" style="max-width: 820px;">
        <div class="modal-header">
            <h3 class="modal-title"><?= icon('view', '', 15) ?> Detail Faktur Barang Masuk</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalDetailPembelian')">&times;</button>
        </div>
        <div class="modal-body">
            <?php if ($detailNota): ?>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; background: var(--surface-subtle); border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 18px; margin-bottom: 20px;">
                    <div>
                        <div style="font-size: 11.5px; color: var(--text-secondary); text-transform: uppercase;">No. Faktur / Nota</div>
                        <strong style="font-family: monospace; font-size: 15px; color: var(--primary-hover);"><?= e($detailNota['kode_pembelian']) ?></strong>
                    </div>
                    <div>
                        <div style="font-size: 11.5px; color: var(--text-secondary); text-transform: uppercase;">Pemasok / Toko Grosir</div>
                        <strong style="color: var(--text-main);"><?= e($detailNota['nama_supplier']) ?></strong>
                        <?php if (!empty($detailNota['no_telepon'])): ?>
                            <div style="font-size: 12px; color: var(--text-secondary);"><?= e($detailNota['no_telepon']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div style="font-size: 11.5px; color: var(--text-secondary); text-transform: uppercase;">Tanggal Transaksi</div>
                        <strong><?= formatTanggal($detailNota['tanggal_pembelian']) ?></strong>
                    </div>
                    <div>
                        <div style="font-size: 11.5px; color: var(--text-secondary); text-transform: uppercase;">Petugas Penerima</div>
                        <strong><?= e($detailNota['nama_petugas']) ?></strong>
                    </div>
                </div>

                <?php if (!empty($detailNota['keterangan'])): ?>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-bottom: 16px;">
                        <em>Catatan: <?= e($detailNota['keterangan']) ?></em>
                    </p>
                <?php endif; ?>

                <h4 style="font-size: 13px; font-weight: 700; color: var(--primary-dark); margin-bottom: 10px; text-transform: uppercase;">
                    Rincian Barang yang Diterima:
                </h4>

                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width: 35px; text-align: center;">No</th>
                                <th>Produk &amp; Varian</th>
                                <th>Kode SKU</th>
                                <th style="text-align: center;">Jumlah Masuk</th>
                                <th style="text-align: right;">Harga Modal Satuan</th>
                                <th style="text-align: right;">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($detailItems as $idx => $it): ?>
                                <tr>
                                    <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                                    <td>
                                        <strong><?= e($it['nama_barang']) ?></strong>
                                        <div style="font-size: 12px; color: var(--primary-hover); font-weight: 600;">
                                            <?= e($it['nama_varian']) ?> &bull; <span class="badge-purple" style="font-size: 10.5px;"><?= e($it['nama_kategori']) ?></span>
                                        </div>
                                    </td>
                                    <td style="font-family: monospace; font-size: 12px; color: var(--text-secondary);">
                                        <?= e($it['kode_varian']) ?>
                                    </td>
                                    <td style="text-align: center; font-weight: 700; color: var(--primary-dark);">
                                        <?= (int)$it['jumlah'] ?> unit
                                    </td>
                                    <td style="text-align: right;">
                                        <?= formatRupiah($it['harga_beli_satuan']) ?>
                                    </td>
                                    <td style="text-align: right; font-weight: 700;">
                                        <?= formatRupiah($it['subtotal']) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr style="background: var(--surface-subtle); font-weight: 700;">
                                <td colspan="5" style="text-align: right; padding: 12px; font-size: 14px;">
                                    Total Biaya Faktur:
                                </td>
                                <td style="text-align: right; padding: 12px; font-size: 16px; color: var(--primary-hover);">
                                    <?= formatRupiah($detailNota['total_harga']) ?>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            <?php else: ?>
                <p style="text-align: center; color: var(--text-secondary); padding: 30px;">
                    Data faktur pembelian tidak ditemukan.
                </p>
            <?php endif; ?>
        </div>
        <div class="modal-footer" style="justify-content: space-between;">
            <?php if ($detailNota): ?>
                <button 
                    type="button" 
                    class="btn btn-danger btn-sm" 
                    onclick="closeModal('modalDetailPembelian'); confirmCancelPembelian(<?= (int)$detailNota['id_pembelian'] ?>, <?= htmlspecialchars(json_encode($detailNota['kode_pembelian']), ENT_QUOTES, 'UTF-8') ?>)"
                >
                    <?= icon('delete', '', 13) ?> Batalkan Faktur Ini
                </button>
            <?php else: ?>
                <span></span>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary" onclick="closeModal('modalDetailPembelian')">Tutup</button>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL KONFIRMASI BATALKAN FAKTUR PEMBELIAN (KF-14)                     -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalCancelPembelian">
    <div class="modal-dialog">
        <form action="pembelian.php?action=cancel" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="cancel_pembelian_id" name="id_pembelian" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('alert', '', 15) ?> Batalkan Faktur Pembelian</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalCancelPembelian')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14px; margin-bottom: 12px;">
                    Apakah Anda yakin ingin membatalkan faktur pembelian <strong id="cancel_pembelian_kode" style="font-family: monospace;"></strong>?
                </p>
                <div class="alert alert-warning" style="margin-bottom: 0;">
                    <?= icon('alert', '', 18) ?>
                    <div>
                        Pembatalan akan otomatis <strong>mengurangi stok fisik</strong> sesuai jumlah yang diterima di faktur ini. Pembatalan ditolak jika stok saat ini sudah terlanjur terjual.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCancelPembelian')">Kembali</button>
                <button type="submit" class="btn btn-danger">Ya, Batalkan Faktur</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- JAVASCRIPT LOGIC UNTUK DINAMIS MULTI-ITEM & KALKULASI REALTIME        -->
<!-- ======================================================================= -->
<script>
// Data master varian barang untuk dropdown
const VARIANTS_DATA = <?= json_encode($listVarian, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

let purchaseRowCounter = 0;

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function formatRupiahJs(num) {
    return 'Rp ' + Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
}

function renderPurchaseRowHTML(index) {
    let optionsHTML = '<option value="">-- Pilih Varian Produk --</option>';
    VARIANTS_DATA.forEach(v => {
        const label = escapeHtml(`${v.nama_barang} — ${v.nama_varian} (${v.kode_varian}) [Stok: ${v.stok}]`);
        optionsHTML += `<option value="${parseInt(v.id_varian)}" data-last-price="${Math.round(v.harga_beli_terakhir)}">${label}</option>`;
    });

    return `
    <div class="purchase-item-card" id="purchase_row_${index}" style="background: var(--surface-subtle); border: 1px solid var(--border-color); border-radius: 8px; padding: 12px 14px; position: relative;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span class="row-badge-label" style="font-size: 11.5px; font-weight: 700; color: var(--primary-hover); text-transform: uppercase;">
                Item #${index + 1}
            </span>
            <button type="button" class="btn btn-danger btn-sm" onclick="removePurchaseRow(${index})" style="padding: 2px 8px; font-size: 11px; line-height: 1.2;" title="Hapus baris ini">
                Hapus
            </button>
        </div>
        <div class="form-row" style="margin-bottom: 0;">
            <div class="form-group" style="flex: 2; min-width: 260px; margin-bottom: 0;">
                <label class="form-label" style="font-size: 11.5px;">Produk &amp; Varian <span style="color:var(--danger)">*</span></label>
                <select 
                    name="items[${index}][id_varian]" 
                    class="form-control form-control-sm item-select-varian" 
                    required 
                    onchange="onVariantSelected(${index})"
                >
                    ${optionsHTML}
                </select>
            </div>
            <div class="form-group" style="flex: 1; min-width: 100px; margin-bottom: 0;">
                <label class="form-label" style="font-size: 11.5px;">Jumlah Masuk <span style="color:var(--danger)">*</span></label>
                <input 
                    type="number" 
                    name="items[${index}][jumlah]" 
                    id="item_qty_${index}" 
                    class="form-control form-control-sm item-input-qty" 
                    placeholder="1" 
                    value="1" 
                    min="1" 
                    step="1" 
                    required 
                    oninput="calculateGrandTotal()"
                >
            </div>
            <div class="form-group" style="flex: 1.3; min-width: 140px; margin-bottom: 0;">
                <label class="form-label" style="font-size: 11.5px;">Harga Beli Satuan (Rp) <span style="color:var(--danger)">*</span></label>
                <input 
                    type="number" 
                    name="items[${index}][harga_beli_satuan]" 
                    id="item_price_${index}" 
                    class="form-control form-control-sm item-input-price" 
                    placeholder="0" 
                    min="0" 
                    step="1" 
                    required 
                    oninput="calculateGrandTotal()"
                >
            </div>
            <div class="form-group" style="flex: 1.3; min-width: 140px; margin-bottom: 0;">
                <label class="form-label" style="font-size: 11.5px;">Subtotal (Rp)</label>
                <input 
                    type="text" 
                    id="item_subtotal_${index}" 
                    class="form-control form-control-sm item-subtotal-display" 
                    value="Rp 0" 
                    readonly 
                    style="background: #EFEAF5; font-weight: 700; color: var(--primary-dark); cursor: not-allowed;"
                >
            </div>
        </div>
    </div>
    `;
}

function updateRowLabels() {
    const container = document.getElementById('purchaseItemsContainer');
    if (!container) return;
    const rows = container.querySelectorAll('.purchase-item-card');
    rows.forEach((row, i) => {
        const badge = row.querySelector('.row-badge-label');
        if (badge) badge.textContent = `Item #${i + 1}`;
    });
}

function addPurchaseRow() {
    const container = document.getElementById('purchaseItemsContainer');
    if (!container) return;
    const newIdx = purchaseRowCounter++;
    container.insertAdjacentHTML('beforeend', renderPurchaseRowHTML(newIdx));
    updateRowLabels();
    calculateGrandTotal();
}

function removePurchaseRow(index) {
    const container = document.getElementById('purchaseItemsContainer');
    const row = document.getElementById(`purchase_row_${index}`);
    if (row) {
        row.remove();
        updateRowLabels();
        calculateGrandTotal();
    }
    // Jika semua baris terhapus, otomatis buat 1 baris kosong
    if (container && container.querySelectorAll('.purchase-item-card').length === 0) {
        addPurchaseRow();
    }
}

function onVariantSelected(index) {
    const select = document.querySelector(`#purchase_row_${index} .item-select-varian`);
    const priceInput = document.getElementById(`item_price_${index}`);
    if (!select || !priceInput) return;

    const opt = select.selectedOptions[0];
    if (opt && opt.dataset.lastPrice) {
        const lastP = parseFloat(opt.dataset.lastPrice);
        if (lastP > 0 && priceInput.value === '') {
            priceInput.value = lastP;
        }
    }
    calculateGrandTotal();
}

function calculateGrandTotal() {
    let grandTotal = 0;
    let totalQty = 0;

    const container = document.getElementById('purchaseItemsContainer');
    if (!container) return;

    const rows = container.querySelectorAll('.purchase-item-card');
    rows.forEach(row => {
        const qtyInput = row.querySelector('.item-input-qty');
        const priceInput = row.querySelector('.item-input-price');
        const subtotalDisplay = row.querySelector('.item-subtotal-display');

        const qty = parseFloat(qtyInput ? qtyInput.value : 0) || 0;
        const price = parseFloat(priceInput ? priceInput.value : 0) || 0;
        const subtotal = qty * price;

        grandTotal += subtotal;
        totalQty += qty;

        if (subtotalDisplay) {
            subtotalDisplay.value = formatRupiahJs(subtotal);
        }
    });

    const summaryQty = document.getElementById('summaryTotalQty');
    const summaryTotal = document.getElementById('summaryGrandTotal');
    if (summaryQty) summaryQty.textContent = `${totalQty} Unit`;
    if (summaryTotal) summaryTotal.textContent = formatRupiahJs(grandTotal);
}

function openCreateModal() {
    const container = document.getElementById('purchaseItemsContainer');
    if (container && container.querySelectorAll('.purchase-item-card').length === 0) {
        purchaseRowCounter = 0;
        addPurchaseRow();
    }
    document.getElementById('modalCreatePembelian').classList.add('active');
}

function openDetailModal(idPembelian) {
    window.location.href = `pembelian.php?view_detail=${idPembelian}`;
}

function confirmCancelPembelian(idPembelian, kode) {
    document.getElementById('cancel_pembelian_id').value = idPembelian;
    document.getElementById('cancel_pembelian_kode').textContent = kode;
    document.getElementById('modalCancelPembelian').classList.add('active');
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('active');
    if (id === 'modalDetailPembelian') {
        // Hapus query param view_detail dari URL agar modal tidak muncul terus saat reload
        window.history.replaceState({}, document.title, 'pembelian.php');
    }
}

// Inisialisasi baris pertama saat halaman siap
document.addEventListener('DOMContentLoaded', function() {
    const container = document.getElementById('purchaseItemsContainer');
    if (container && container.querySelectorAll('.purchase-item-card').length === 0) {
        addPurchaseRow();
    }
});

window.addEventListener('click', function(e) {
    ['modalCreatePembelian', 'modalDetailPembelian', 'modalCancelPembelian'].forEach(function(modalId) {
        const el = document.getElementById(modalId);
        if (e.target === el) {
            closeModal(modalId);
        }
    });
});
</script>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
