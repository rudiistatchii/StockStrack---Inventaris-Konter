<?php
/**
 * Modul Transaksi: Penjualan Kasir / Point of Sale (POS)
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 * 
 * Tahap 7:
 * - Kasir Point of Sale (POS) cepat dengan dukungan scan barcode / SKU / cari nama
 * - Keranjang belanja interaktif dinamis dengan proteksi stok fisik real-time
 * - Kalkulasi otomatis total belanja, uang diterima, dan kembalian
 * - Transaksi atomik database PDO (ACID) pemotongan stok otomatis (stok = stok - jumlah)
 * - Cetak struk belanja pelanggan standar printer thermal (58mm / 80mm)
 * - Riwayat transaksi kasir dengan filter tanggal dan rekap omzet
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/helpers/stock_log.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Wajib Login
requireAuth('login.php');

$currentUser = getCurrentUser();
$isUserAdmin = function_exists('isAdmin') && isAdmin();
$pdo = getDbConnection();

$action = $_GET['action'] ?? '';
$tab = $_GET['tab'] ?? 'pos'; // 'pos' atau 'history'

// =========================================================================
// AJAX ENDPOINT: DATA STOK VARIAN TERBARU REAL-TIME (?action=variants_json)
// =========================================================================
if ($action === 'variants_json' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmtLive = $pdo->query("
        SELECT 
            v.id_varian,
            v.kode_varian,
            v.nama_varian,
            v.stok,
            v.stok_minimum,
            v.harga_jual,
            b.id_barang,
            b.kode_barang,
            b.nama_barang,
            k.nama_kategori
        FROM varian_barang v
        JOIN barang b ON b.id_barang = v.id_barang
        JOIN kategori k ON k.id_kategori = b.id_kategori
        ORDER BY b.nama_barang ASC, v.nama_varian ASC
    ");
    jsonResponse(['variants' => $stmtLive->fetchAll(PDO::FETCH_ASSOC)]);
}

// =========================================================================
// HELPER: Auto-generate Kode Penjualan (Format: PJ-YYYYMMDD-XXXX)
// =========================================================================
function generateKodePenjualan(PDO $pdo): string
{
    $prefix = 'PJ-' . date('Ymd') . '-';
    $stmt = $pdo->prepare("
        SELECT kode_penjualan 
        FROM penjualan 
        WHERE kode_penjualan LIKE ? 
        ORDER BY id_penjualan DESC 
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
// ACTION: CETAK STRUK THERMAL KASIR (?action=print&id=...)
// =========================================================================
if ($action === 'print') {
    $idPenjualan = (int) ($_GET['id'] ?? 0);
    if ($idPenjualan <= 0) {
        setFlash('error', 'ID transaksi penjualan tidak valid.');
        redirect('penjualan.php?tab=history');
    }

    $stmtNota = $pdo->prepare("
        SELECT 
            p.*,
            pg.nama_lengkap AS nama_kasir,
            pg.username AS username_kasir,
            pg.role AS role_kasir
        FROM penjualan p
        JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
        WHERE p.id_penjualan = ?
    ");
    $stmtNota->execute([$idPenjualan]);
    $nota = $stmtNota->fetch(PDO::FETCH_ASSOC);

    if (!$nota) {
        setFlash('error', 'Data transaksi penjualan tidak ditemukan.');
        redirect('penjualan.php?tab=history');
    }

    $stmtItems = $pdo->prepare("
        SELECT 
            dp.*,
            v.kode_varian,
            v.nama_varian,
            b.nama_barang,
            k.nama_kategori
        FROM detail_penjualan dp
        JOIN varian_barang v ON v.id_varian = dp.id_varian
        JOIN barang b ON b.id_barang = v.id_barang
        JOIN kategori k ON k.id_kategori = b.id_kategori
        WHERE dp.id_penjualan = ?
        ORDER BY dp.id_detail_penjualan ASC
    ");
    $stmtItems->execute([$idPenjualan]);
    $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    $totalUnit = 0;
    foreach ($items as $it) {
        $totalUnit += (int) $it['jumlah'];
    }

    // Parsing info pembayaran dari keterangan jika tersedia
    $metodeBayar = 'Tunai';
    $nominalBayar = (float) $nota['total_harga'];
    $nominalKembali = 0.0;
    $catatanTambahan = '';

    if (!empty($nota['keterangan'])) {
        $rawKet = $nota['keterangan'];
        // Format standar: [Metode: Tunai | Bayar: Rp 100.000 | Kembali: Rp 15.000] Catatan...
        if (preg_match('/\[Metode:\s*([^\|\]]+?)\s*(?:\|\s*Bayar:\s*Rp\s*([\d\.,]+)\s*)?(?:\|\s*Kembali:\s*Rp\s*([\d\.,]+)\s*)?\]\s*(.*)/i', $rawKet, $m)) {
            $metodeBayar = trim($m[1] ?? 'Tunai');
            if (isset($m[2]) && $m[2] !== '') {
                $nominalBayar = (float) str_replace(['.', ','], ['', '.'], $m[2]);
            }
            if (isset($m[3]) && $m[3] !== '') {
                $nominalKembali = (float) str_replace(['.', ','], ['', '.'], $m[3]);
            }
            $catatanTambahan = trim($m[4] ?? '');
        } else {
            $catatanTambahan = $rawKet;
        }
    }

    $autoPrint = isset($_GET['autoprint']) && $_GET['autoprint'] === '1';
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Struk Belanja - <?= e($nota['kode_penjualan']) ?> - StokTrack</title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700&family=Space+Mono:wght@400;700&display=swap" rel="stylesheet">
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body {
                background: #F3F4F6;
                font-family: 'Space Mono', monospace, Courier, sans-serif;
                color: #111827;
                display: flex;
                flex-direction: column;
                align-items: center;
                padding: 24px 16px;
                min-height: 100vh;
            }
            .no-print-toolbar {
                display: flex;
                gap: 12px;
                margin-bottom: 20px;
                width: 100%;
                max-width: 380px;
                justify-content: center;
            }
            .btn-action {
                font-family: 'Plus Jakarta Sans', sans-serif;
                font-size: 13px;
                font-weight: 600;
                padding: 10px 18px;
                border-radius: 8px;
                text-decoration: none;
                cursor: pointer;
                border: none;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: all 0.2s ease;
            }
            .btn-primary { background: #7C3AED; color: #fff; }
            .btn-primary:hover { background: #6D28D9; }
            .btn-secondary { background: #E5E7EB; color: #374151; }
            .btn-secondary:hover { background: #D1D5DB; }

            /* THERMAL RECEIPT SLIP (Lebar 58mm ~ 80mm) */
            .receipt-ticket {
                background: #FFFFFF;
                width: 100%;
                max-width: 340px;
                padding: 24px 20px;
                border-radius: 8px;
                box-shadow: 0 4px 20px rgba(0,0,0,0.06);
                font-size: 12px;
                line-height: 1.45;
                color: #000;
            }
            .receipt-header {
                text-align: center;
                margin-bottom: 12px;
            }
            .receipt-brand {
                font-family: 'Plus Jakarta Sans', sans-serif;
                font-size: 18px;
                font-weight: 800;
                letter-spacing: 1px;
                color: #1F2937;
            }
            .receipt-sub {
                font-size: 11px;
                color: #4B5563;
                margin-top: 2px;
            }
            .dashed-line {
                border-top: 1px dashed #9CA3AF;
                margin: 10px 0;
            }
            .double-line {
                border-top: 2px dashed #4B5563;
                margin: 12px 0;
            }
            .meta-row {
                display: flex;
                justify-content: space-between;
                font-size: 11px;
                margin-bottom: 3px;
            }
            .meta-label { color: #4B5563; }
            .meta-val { font-weight: 600; text-align: right; }

            .item-row {
                margin-bottom: 8px;
            }
            .item-name {
                font-weight: 700;
                font-size: 12px;
                word-break: break-word;
            }
            .item-sub {
                display: flex;
                justify-content: space-between;
                font-size: 11px;
                color: #374151;
                margin-top: 2px;
            }
            .calc-row {
                display: flex;
                justify-content: space-between;
                font-size: 12px;
                margin-bottom: 4px;
            }
            .calc-row.grand-total {
                font-size: 14px;
                font-weight: 700;
                margin-top: 4px;
            }
            .receipt-footer {
                text-align: center;
                font-size: 10.5px;
                color: #4B5563;
                margin-top: 14px;
                line-height: 1.4;
            }
            .receipt-footer strong {
                display: block;
                color: #111827;
                font-size: 11.5px;
                margin-top: 6px;
            }

            @media print {
                body {
                    background: transparent;
                    padding: 0;
                    margin: 0;
                }
                .no-print-toolbar {
                    display: none !important;
                }
                .receipt-ticket {
                    box-shadow: none;
                    max-width: 100%;
                    width: 100%;
                    padding: 4px 6px;
                    border-radius: 0;
                }
                @page {
                    size: 80mm auto;
                    margin: 0;
                }
            }
        </style>
    </head>
    <body>
        <div class="no-print-toolbar">
            <button type="button" class="btn-action btn-primary" onclick="window.print()">
                <?= function_exists('icon') ? icon('printer', '', 16) : '' ?> Cetak Struk (Ctrl+P)
            </button>
            <a href="penjualan.php" class="btn-action btn-secondary">
                &larr; Transaksi Baru
            </a>
            <a href="penjualan.php?tab=history" class="btn-action btn-secondary">
                Riwayat
            </a>
        </div>

        <div class="receipt-ticket" id="receiptPrintArea">
            <div class="receipt-header">
                <div class="receipt-brand">STOKTRACK</div>
                <div class="receipt-sub">Konter Handphone &amp; Aksesoris</div>
                <div class="receipt-sub">Solusi Lengkap Gadget &amp; Sparepart</div>
            </div>

            <div class="dashed-line"></div>

            <div class="meta-row">
                <span class="meta-label">No. Nota</span>
                <span class="meta-val"><?= e($nota['kode_penjualan']) ?></span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Tanggal</span>
                <span class="meta-val"><?= date('d/m/Y H:i', strtotime($nota['created_at'])) ?></span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Kasir</span>
                <span class="meta-val"><?= e($nota['nama_kasir']) ?></span>
            </div>

            <div class="dashed-line"></div>

            <!-- RINCIAN ITEM -->
            <div class="items-list">
                <?php foreach ($items as $it): ?>
                    <div class="item-row">
                        <div class="item-name"><?= e($it['nama_barang']) ?></div>
                        <div class="item-sub">
                            <span><?= e($it['nama_varian']) ?> (<?= (int)$it['jumlah'] ?> &times; Rp <?= number_format($it['harga_jual_satuan'], 0, ',', '.') ?>)</span>
                            <span style="font-weight: 700;">Rp <?= number_format($it['subtotal'], 0, ',', '.') ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="double-line"></div>

            <div class="calc-row grand-total">
                <span>TOTAL (<?= $totalUnit ?> unit)</span>
                <span>Rp <?= number_format($nota['total_harga'], 0, ',', '.') ?></span>
            </div>
            <div class="calc-row">
                <span class="meta-label">Metode Pembayaran</span>
                <span><?= e($metodeBayar) ?></span>
            </div>
            <div class="calc-row">
                <span class="meta-label">Bayar</span>
                <span>Rp <?= number_format($nominalBayar, 0, ',', '.') ?></span>
            </div>
            <div class="calc-row">
                <span class="meta-label">Kembalian</span>
                <span style="font-weight: 700;">Rp <?= number_format($nominalKembali, 0, ',', '.') ?></span>
            </div>

            <?php if (!empty($catatanTambahan)): ?>
                <div class="dashed-line"></div>
                <div style="font-size: 11px; color: #4B5563;">
                    <strong>Catatan:</strong> <?= e($catatanTambahan) ?>
                </div>
            <?php endif; ?>

            <div class="dashed-line"></div>

            <div class="receipt-footer">
                <div>Barang yang sudah dibeli tidak dapat ditukar atau dikembalikan kecuali ada perjanjian garansi.</div>
                <strong>TERIMA KASIH ATAS KUNJUNGAN ANDA!</strong>
            </div>
        </div>

        <?php if ($autoPrint): ?>
            <script>
                window.addEventListener('DOMContentLoaded', function() {
                    setTimeout(function() {
                        window.print();
                    }, 400);
                });
            </script>
        <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

// =========================================================================
// 1. PROSES FORM (POST: CREATE PENJUALAN)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validasi Keamanan Token CSRF
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.');
        redirect('penjualan.php');
    }

    if ($action === 'create') {
        $rawKode          = strtoupper(cleanInput($_POST['kode_penjualan'] ?? ''));
        $tanggalPenjualan = cleanInput($_POST['tanggal_penjualan'] ?? date('Y-m-d'));
        $metodeBayar      = cleanInput($_POST['metode_pembayaran'] ?? 'Tunai');
        $rawBayar         = cleanInput($_POST['nominal_bayar'] ?? '0');
        $keteranganUser   = cleanInput($_POST['keterangan'] ?? '');
        $itemsInput       = $_POST['items'] ?? [];

        // 1. Validasi Tanggal
        if ($tanggalPenjualan === '' || !strtotime($tanggalPenjualan)) {
            setFlash('error', 'Format tanggal transaksi tidak valid.');
            redirect('penjualan.php');
        }

        // 2. Tentukan Kode Penjualan
        if ($rawKode === '') {
            $kodePenjualan = generateKodePenjualan($pdo);
        } else {
            if (mb_strlen($rawKode) > 30) {
                setFlash('error', 'Kode nota transaksi maksimal 30 karakter.');
                redirect('penjualan.php');
            }
            $chkKode = $pdo->prepare("SELECT COUNT(*) FROM penjualan WHERE kode_penjualan = ?");
            $chkKode->execute([$rawKode]);
            if ((int)$chkKode->fetchColumn() > 0) {
                setFlash('error', "Nomor nota '{$rawKode}' sudah pernah digunakan.");
                redirect('penjualan.php');
            }
            $kodePenjualan = $rawKode;
        }

        // 3. Validasi Rincian Item Keranjang Belanja
        if (!is_array($itemsInput) || empty($itemsInput)) {
            setFlash('error', 'Keranjang kasir masih kosong! Minimal harus memilih satu barang untuk dijual.');
            redirect('penjualan.php');
        }

        $validItems = [];
        $selectedVariants = [];

        foreach ($itemsInput as $idx => $it) {
            $idVar = (int) ($it['id_varian'] ?? 0);
            $qty   = (int) ($it['jumlah'] ?? 0);

            if ($idVar <= 0 && $qty <= 0) {
                continue;
            }

            if ($idVar <= 0) {
                setFlash('error', "Baris #" . ($idx + 1) . ": Barang varian belum dipilih.");
                redirect('penjualan.php');
            }

            if (in_array($idVar, $selectedVariants, true)) {
                setFlash('error', "Terdapat barang varian yang duplikat pada keranjang kasir. Gabungkan kuantitas unitnya dalam satu baris.");
                redirect('penjualan.php');
            }
            $selectedVariants[] = $idVar;

            if ($qty <= 0) {
                setFlash('error', "Baris #" . ($idx + 1) . ": Kuantitas unit yang dijual wajib lebih besar dari 0.");
                redirect('penjualan.php');
            }

            $validItems[] = [
                'id_varian' => $idVar,
                'jumlah'    => $qty,
            ];
        }

        if (empty($validItems)) {
            setFlash('error', 'Belum ada item belanja kasir yang valid untuk disimpan.');
            redirect('penjualan.php');
        }

        $idPengguna = (int) ($currentUser['id_pengguna'] ?? 1);

        // Pastikan tabel audit log tersedia di luar transaksi
        ensureStockLogTable($pdo);

        // 4. Eksekusi Transaksi Database Atomik (ACID) dengan Penguncian Baris (FOR UPDATE)
        try {
            $pdo->beginTransaction();

            $totalBelanja = 0.0;
            $itemsToInsert = [];

            // Kunci baris varian dan periksa stok aktual
            $stmtCheckVar = $pdo->prepare("
                SELECT 
                    v.id_varian,
                    v.kode_varian,
                    v.stok,
                    v.harga_jual,
                    v.nama_varian,
                    b.nama_barang
                FROM varian_barang v
                JOIN barang b ON b.id_barang = v.id_barang
                WHERE v.id_varian = ?
                FOR UPDATE
            ");

            foreach ($validItems as $it) {
                $stmtCheckVar->execute([$it['id_varian']]);
                $var = $stmtCheckVar->fetch(PDO::FETCH_ASSOC);

                if (!$var) {
                    throw new RuntimeException("Varian barang dengan ID #{$it['id_varian']} tidak ditemukan dalam database.");
                }

                $stokAktual = (int) $var['stok'];
                $mintaQty   = (int) $it['jumlah'];
                $hargaJual  = (float) $var['harga_jual'];

                // VALIDASI KRUSIAL: Stok tidak boleh kurang dari kuantitas yang diminta!
                if ($stokAktual < $mintaQty) {
                    throw new RuntimeException("Stok tidak mencukupi untuk '{$var['nama_barang']} - {$var['nama_varian']}'. Sisa stok: {$stokAktual} unit, diminta kasir: {$mintaQty} unit.");
                }

                $subtotal = $mintaQty * $hargaJual;
                $totalBelanja += $subtotal;

                $itemsToInsert[] = [
                    'id_varian'         => $it['id_varian'],
                    'kode_varian'       => $var['kode_varian'],
                    'nama_produk'       => $var['nama_barang'] . ' - ' . $var['nama_varian'],
                    'stok_sebelum'      => $stokAktual,
                    'jumlah'            => $mintaQty,
                    'harga_jual_satuan' => $hargaJual,
                    'subtotal'          => $subtotal,
                ];
            }

            // Validasi Pembayaran
            $nominalBayar = (float) str_replace(['.', ','], ['', '.'], $rawBayar);
            if ($metodeBayar === 'Tunai') {
                if ($nominalBayar < $totalBelanja) {
                    throw new RuntimeException("Uang tunai yang diterima kurang! Total Belanja: Rp " . number_format($totalBelanja, 0, ',', '.') . ", Uang Diterima: Rp " . number_format($nominalBayar, 0, ',', '.') . ".");
                }
            } else {
                // Untuk non-tunai (QRIS / Transfer), setel bayar sama dengan total belanja jika kosong
                if ($nominalBayar <= 0) {
                    $nominalBayar = $totalBelanja;
                }
            }

            $kembalian = max(0.0, $nominalBayar - $totalBelanja);

            // Format Keterangan Terstruktur untuk Nota & Audit
            $formattedKeterangan = sprintf(
                "[Metode: %s | Bayar: Rp %s | Kembali: Rp %s] %s",
                $metodeBayar,
                number_format($nominalBayar, 0, ',', '.'),
                number_format($kembalian, 0, ',', '.'),
                $keteranganUser !== '' ? trim($keteranganUser) : ''
            );

            // A. Simpan Header Nota Penjualan
            $stmtHeader = $pdo->prepare("
                INSERT INTO penjualan (kode_penjualan, id_pengguna, tanggal_penjualan, total_harga, keterangan)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmtHeader->execute([
                $kodePenjualan,
                $idPengguna,
                $tanggalPenjualan,
                $totalBelanja,
                $formattedKeterangan
            ]);
            $idPenjualan = (int) $pdo->lastInsertId();

            // B. Simpan Detail Item Penjualan & Kurangi Stok Fisik
            $stmtDetail = $pdo->prepare("
                INSERT INTO detail_penjualan (id_penjualan, id_varian, jumlah, harga_jual_satuan)
                VALUES (?, ?, ?, ?)
            ");

            $stmtDeductStok = $pdo->prepare("
                UPDATE varian_barang 
                SET stok = stok - ?, 
                    updated_at = CURRENT_TIMESTAMP
                WHERE id_varian = ? AND stok >= ?
            ");

            $totalUnitTerjual = 0;
            foreach ($itemsToInsert as $item) {
                $stmtDetail->execute([
                    $idPenjualan,
                    $item['id_varian'],
                    $item['jumlah'],
                    $item['harga_jual_satuan']
                ]);

                $stmtDeductStok->execute([
                    $item['jumlah'],
                    $item['id_varian'],
                    $item['jumlah']
                ]);

                if ($stmtDeductStok->rowCount() === 0) {
                    throw new RuntimeException("Stok untuk '{$item['nama_produk']}' berubah atau tidak mencukupi (perlindungan transaksi bersamaan).");
                }

                recordStockLog(
                    $pdo,
                    (int) $item['id_varian'],
                    $idPengguna,
                    $item['kode_varian'],
                    $item['nama_produk'],
                    'penjualan',
                    (int) $item['stok_sebelum'],
                    (int) $item['stok_sebelum'] - (int) $item['jumlah'],
                    $kodePenjualan,
                    'Penjualan kasir (' . $metodeBayar . ')'
                );

                $totalUnitTerjual += $item['jumlah'];
            }

            // Komit transaksi atomik
            $pdo->commit();

            setFlash('success', "Transaksi '{$kodePenjualan}' berhasil disimpan! Total Belanja: Rp " . number_format($totalBelanja, 0, ',', '.') . " ({$totalUnitTerjual} unit).");

            // Redirect langsung ke struk cetak
            redirect("penjualan.php?action=print&id={$idPenjualan}&autoprint=1");

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[PENJUALAN_ERROR] " . $e->getMessage());
            setFlash('error', "Gagal memproses transaksi kasir: " . $e->getMessage());
            redirect('penjualan.php');
        }
    }

    // B. BATALKAN TRANSAKSI PENJUALAN (KF-14: KHUSUS ADMIN / PEMILIK TOKO)
    if ($action === 'cancel') {
        if (!$isUserAdmin) {
            setFlash('error', 'Akses ditolak: Hanya Pemilik Toko atau Administrator yang berhak membatalkan nota penjualan.');
            redirect('penjualan.php?tab=history');
        }

        $idPenjualan = (int) ($_POST['id_penjualan'] ?? 0);
        if ($idPenjualan <= 0) {
            setFlash('error', 'ID transaksi penjualan tidak valid.');
            redirect('penjualan.php?tab=history');
        }

        $idPengguna = (int) ($currentUser['id_pengguna'] ?? 1);
        ensureStockLogTable($pdo);

        try {
            $pdo->beginTransaction();

            $stmtNota = $pdo->prepare("SELECT id_penjualan, kode_penjualan FROM penjualan WHERE id_penjualan = ? FOR UPDATE");
            $stmtNota->execute([$idPenjualan]);
            $nota = $stmtNota->fetch(PDO::FETCH_ASSOC);

            if (!$nota) {
                throw new RuntimeException('Transaksi penjualan tidak ditemukan atau sudah dibatalkan sebelumnya.');
            }

            $stmtDet = $pdo->prepare("SELECT id_varian, jumlah FROM detail_penjualan WHERE id_penjualan = ?");
            $stmtDet->execute([$idPenjualan]);
            $items = $stmtDet->fetchAll(PDO::FETCH_ASSOC);

            $stmtLockVar = $pdo->prepare("
                SELECT v.stok, v.kode_varian, v.nama_varian, b.nama_barang
                FROM varian_barang v
                JOIN barang b ON b.id_barang = v.id_barang
                WHERE v.id_varian = ?
                FOR UPDATE
            ");
            $stmtRestoreStok = $pdo->prepare("
                UPDATE varian_barang
                SET stok = stok + ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id_varian = ?
            ");

            foreach ($items as $it) {
                $idVar = (int) $it['id_varian'];
                $qty   = (int) $it['jumlah'];

                $stmtLockVar->execute([$idVar]);
                $varInfo = $stmtLockVar->fetch(PDO::FETCH_ASSOC);

                $stmtRestoreStok->execute([$qty, $idVar]);

                if ($varInfo) {
                    $stokSebelum = (int) $varInfo['stok'];
                    recordStockLog(
                        $pdo,
                        $idVar,
                        $idPengguna,
                        $varInfo['kode_varian'],
                        $varInfo['nama_barang'] . ' - ' . $varInfo['nama_varian'],
                        'batal_penjualan',
                        $stokSebelum,
                        $stokSebelum + $qty,
                        $nota['kode_penjualan'],
                        'Pembatalan nota penjualan (stok dikembalikan)'
                    );
                }
            }

            $pdo->prepare("DELETE FROM detail_penjualan WHERE id_penjualan = ?")->execute([$idPenjualan]);
            $pdo->prepare("DELETE FROM penjualan WHERE id_penjualan = ?")->execute([$idPenjualan]);

            $pdo->commit();

            setFlash('success', "Transaksi penjualan '{$nota['kode_penjualan']}' berhasil dibatalkan dan seluruh stok barang telah dikembalikan.");
            redirect('penjualan.php?tab=history');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[PENJUALAN_CANCEL_ERROR] " . $e->getMessage());
            setFlash('error', 'Gagal membatalkan transaksi penjualan: ' . $e->getMessage());
            redirect('penjualan.php?tab=history');
        }
    }
}

// =========================================================================
// 2. QUERY DAFTAR RIWAYAT TRANSAKSI PENJUALAN
// =========================================================================
$searchQuery = cleanInput($_GET['q'] ?? '');
$filterTglMulai = cleanInput($_GET['tgl_mulai'] ?? '');
$filterTglSelesai = cleanInput($_GET['tgl_selesai'] ?? '');

$sql = "
    SELECT 
        p.id_penjualan,
        p.kode_penjualan,
        p.tanggal_penjualan,
        p.total_harga,
        p.keterangan,
        p.created_at,
        pg.nama_lengkap AS nama_kasir,
        COUNT(dp.id_detail_penjualan) AS total_item,
        COALESCE(SUM(dp.jumlah), 0) AS total_unit
    FROM penjualan p
    JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
    LEFT JOIN detail_penjualan dp ON dp.id_penjualan = p.id_penjualan
";

$where = [];
$params = [];

if ($searchQuery !== '') {
    $where[] = "(p.kode_penjualan LIKE ? OR pg.nama_lengkap LIKE ? OR p.keterangan LIKE ?)";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
}

if ($filterTglMulai !== '') {
    $where[] = "p.tanggal_penjualan >= ?";
    $params[] = $filterTglMulai;
}

if ($filterTglSelesai !== '') {
    $where[] = "p.tanggal_penjualan <= ?";
    $params[] = $filterTglSelesai;
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(" AND ", $where);
}

$sql .= "
    GROUP BY 
        p.id_penjualan, p.kode_penjualan, p.tanggal_penjualan, 
        p.total_harga, p.keterangan, p.created_at, pg.nama_lengkap
    ORDER BY p.tanggal_penjualan DESC, p.id_penjualan DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarPenjualan = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =========================================================================
// 3. STATISTIK PENJUALAN HARI INI
// =========================================================================
$statHariIniStmt = $pdo->query("
    SELECT 
        COUNT(DISTINCT p.id_penjualan) AS total_transaksi,
        COALESCE(SUM(p.total_harga), 0) AS omzet_hari_ini,
        COALESCE(SUM(dp.jumlah), 0) AS unit_terjual_hari_ini
    FROM penjualan p
    LEFT JOIN detail_penjualan dp ON dp.id_penjualan = p.id_penjualan
    WHERE p.tanggal_penjualan = CURDATE()
");
$statHariIni = $statHariIniStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total_transaksi' => 0,
    'omzet_hari_ini' => 0,
    'unit_terjual_hari_ini' => 0
];

// =========================================================================
// 4. DATA PRODUK AKTIF UNTUK KATALOG & SCAN BARCODE KASIR
// =========================================================================
$listVarianStmt = $pdo->query("
    SELECT 
        v.id_varian,
        v.kode_varian,
        v.nama_varian,
        v.stok,
        v.stok_minimum,
        v.harga_jual,
        b.id_barang,
        b.kode_barang,
        b.nama_barang,
        k.nama_kategori
    FROM varian_barang v
    JOIN barang b ON b.id_barang = v.id_barang
    JOIN kategori k ON k.id_kategori = b.id_kategori
    ORDER BY b.nama_barang ASC, v.nama_varian ASC
");
$listVarian = $listVarianStmt->fetchAll(PDO::FETCH_ASSOC);

// Ambil data detail untuk modal riwayat jika ada (?view_detail=ID)
$detailNota = null;
$detailItems = [];
$viewDetailId = (int) ($_GET['view_detail'] ?? 0);
if ($viewDetailId > 0) {
    $stmtNota = $pdo->prepare("
        SELECT 
            p.*,
            pg.nama_lengkap AS nama_kasir
        FROM penjualan p
        JOIN pengguna pg ON pg.id_pengguna = p.id_pengguna
        WHERE p.id_penjualan = ?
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
            FROM detail_penjualan dp
            JOIN varian_barang v ON v.id_varian = dp.id_varian
            JOIN barang b ON b.id_barang = v.id_barang
            JOIN kategori k ON k.id_kategori = b.id_kategori
            WHERE dp.id_penjualan = ?
            ORDER BY dp.id_detail_penjualan ASC
        ");
        $stmtItems->execute([$viewDetailId]);
        $detailItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
    }
}

$nextKodePenjualan = generateKodePenjualan($pdo);

$activeMenu = 'penjualan';
$pageTitle = 'Penjualan (Kasir / POS)';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<style>
/* =========================================================================
   STYLE KHUSUS POS / KASIR PENJUALAN (HIGH CONTRAST & RESPONSIVE)
   ========================================================================= */
.pos-wrapper {
    --pos-text-main: #292333;
    --pos-text-secondary: #524A60;
    --pos-text-muted: #5C546B;
}

.pos-container {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 400px;
    gap: 20px;
    align-items: start;
}
@media (max-width: 1360px) {
    .pos-container {
        grid-template-columns: minmax(0, 1fr) 360px;
    }
}
@media (max-width: 1140px) {
    .pos-container {
        grid-template-columns: 1fr;
    }
}

.pos-tab-nav {
    display: flex;
    gap: 8px;
    border-bottom: 2px solid var(--border-color);
    margin-bottom: 20px;
    flex-wrap: wrap;
}
.pos-tab-btn {
    padding: 10px 20px;
    font-size: 14px;
    font-weight: 600;
    color: var(--pos-text-secondary);
    text-decoration: none;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.2s ease;
}
.pos-tab-btn:hover {
    color: var(--primary-hover);
}
.pos-tab-btn.active {
    color: #5B21B6;
    border-bottom-color: #5B21B6;
    font-weight: 700;
}

/* SEARCH & SCANNER BAR */
.pos-scanner-box {
    background: #FAF8FF;
    border: 2px solid #E9D5FF;
    border-radius: var(--radius);
    padding: 14px 16px;
    margin-bottom: 18px;
    position: relative;
}
.pos-scanner-input-wrap {
    display: flex;
    gap: 10px;
    align-items: stretch;
}
.pos-search-field {
    position: relative;
    flex: 1;
    min-width: 0;
}
.pos-scanner-input {
    width: 100%;
    font-size: 14.5px;
    font-weight: 500;
    padding: 12px 14px 12px 44px;
    border: 1px solid #D8CEE8;
    border-radius: var(--radius-sm);
    background: #FFFFFF;
    color: var(--pos-text-main);
    box-shadow: 0 2px 6px rgba(43, 23, 72, 0.04);
    transition: border-color 0.15s, box-shadow 0.15s;
}
.pos-scanner-input::placeholder {
    color: var(--pos-text-muted);
    font-weight: 400;
}
.pos-scanner-input:focus {
    border-color: #6D28D9;
    outline: none;
    box-shadow: 0 0 0 3px rgba(109, 40, 217, 0.16);
}
.pos-scanner-icon {
    position: absolute;
    left: 14px;
    top: 50%;
    transform: translateY(-50%);
    color: #5B21B6;
    pointer-events: none;
    display: inline-flex;
    align-items: center;
}
.btn-pos-catalog {
    font-size: 14px;
    font-weight: 600;
    padding: 10px 16px;
    white-space: nowrap;
    justify-content: center;
}
.pos-dropdown-results {
    position: absolute;
    top: calc(100% + 4px);
    left: 0;
    right: 0;
    background: #FFFFFF;
    border: 1px solid #D8CEE8;
    border-radius: var(--radius-sm);
    box-shadow: 0 14px 32px rgba(43, 23, 72, 0.14);
    max-height: 360px;
    overflow-y: auto;
    z-index: 250;
    display: none;
}
.pos-dropdown-item {
    padding: 11px 14px;
    border-bottom: 1px solid #F3F0F8;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    cursor: pointer;
    transition: background 0.15s;
}
.pos-dropdown-item:last-child {
    border-bottom: none;
}
.pos-dropdown-item:hover,
.pos-dropdown-item.is-highlighted {
    background: #F5F3FF;
}
.pos-dropdown-item.disabled {
    opacity: 0.65;
    cursor: not-allowed;
    background: #F9FAFB;
}

@media (max-width: 640px) {
    .pos-scanner-input-wrap {
        flex-direction: column;
    }
    .btn-pos-catalog {
        width: 100%;
    }
}

/* CART TABLE */
.pos-cart-card {
    background: #FFFFFF;
    border: 1px solid var(--border-color);
    border-radius: var(--radius);
    overflow: hidden;
    box-shadow: var(--shadow-sm);
}
.pos-cart-header {
    padding: 14px 18px;
    border-bottom: 1px solid var(--border-color);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.pos-cart-title {
    font-weight: 700;
    font-size: 15px;
    color: var(--pos-text-main);
    display: flex;
    align-items: center;
    gap: 8px;
}
.pos-cart-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 14px;
}
.pos-cart-table th {
    background: #F8F5FD;
    color: #3B285A;
    font-size: 13px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.3px;
    padding: 11px 10px;
    border-bottom: 2px solid var(--border-color);
}
.pos-cart-table td {
    padding: 12px 10px;
    border-bottom: 1px solid #EFEBF6;
    vertical-align: middle;
    font-size: 14px;
    color: var(--pos-text-main);
}
.pos-cart-table tr:last-child td {
    border-bottom: none;
}
.pos-qty-ctrl {
    display: inline-flex;
    align-items: center;
    border: 1px solid #D8CEE8;
    border-radius: 6px;
    overflow: hidden;
    background: #FFFFFF;
}
.pos-qty-btn {
    background: #F5F3FF;
    color: #2B1748;
    border: none;
    width: 32px;
    height: 32px;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: background-color 0.15s;
}
.pos-qty-btn:hover {
    background: #E9D5FF;
}
.pos-qty-input {
    width: 48px;
    height: 32px;
    border: none;
    text-align: center;
    font-weight: 700;
    font-size: 14px;
    color: var(--pos-text-main);
    -moz-appearance: textfield;
}
.pos-qty-input::-webkit-outer-spin-button,
.pos-qty-input::-webkit-inner-spin-button {
    -webkit-appearance: none;
    margin: 0;
}

/* CHECKOUT SUMMARY CARD */
.pos-checkout-card {
    background: #FFFFFF;
    border: 1px solid var(--border-color);
    border-radius: var(--radius);
    padding: 20px;
    position: sticky;
    top: calc(var(--topbar-height) + 16px);
    box-shadow: var(--shadow-sm);
}
@media (max-width: 1140px) {
    .pos-checkout-card {
        position: static;
    }
}
.pos-total-display {
    background: linear-gradient(135deg, #4C1D95 0%, #6D28D9 100%);
    color: #FFFFFF;
    padding: 18px 20px;
    border-radius: 10px;
    text-align: right;
    margin-bottom: 18px;
}
.pos-total-label {
    font-size: 13px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.8px;
    color: #EDE9FE;
}
.pos-total-val {
    font-size: 30px;
    font-weight: 800;
    font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
    line-height: 1.15;
    margin-top: 4px;
    color: #FFFFFF;
}
.pos-total-qty {
    font-size: 13.5px;
    font-weight: 500;
    color: #EDE9FE;
    margin-top: 4px;
}

.pos-meta-box {
    font-size: 13.5px;
    margin-bottom: 16px;
    padding-bottom: 14px;
    border-bottom: 1px dashed var(--border-color);
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.pos-meta-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
}
.pos-meta-label {
    font-size: 13px;
    color: var(--pos-text-secondary);
    font-weight: 500;
}
.pos-meta-value {
    font-size: 14px;
    color: var(--pos-text-main);
    font-weight: 600;
}

/* INPUT & SELECT WITH SVG ICON */
.pos-form-label {
    display: block;
    font-size: 13.5px;
    font-weight: 600;
    color: var(--pos-text-main);
    margin-bottom: 6px;
}
.pos-select-wrap {
    position: relative;
    display: flex;
    align-items: center;
}
.pos-select-icon {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: #5B21B6;
    pointer-events: none;
    display: inline-flex;
    align-items: center;
}
.pos-select-input {
    padding-left: 38px;
    font-size: 14px;
    font-weight: 600;
    min-height: 42px;
    color: var(--pos-text-main);
}

.quick-cash-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-top: 8px;
    margin-bottom: 14px;
}
@media (max-width: 480px) {
    .quick-cash-grid {
        grid-template-columns: repeat(2, 1fr);
    }
}
.btn-quick-cash {
    background: #F5F3FF;
    border: 1px solid #DDD6FE;
    border-radius: 6px;
    padding: 8px 6px;
    font-size: 13px;
    font-weight: 600;
    color: #292333;
    cursor: pointer;
    text-align: center;
    transition: all 0.15s ease;
}
.btn-quick-cash:hover {
    background: #EDE9FE;
    color: #4C1D95;
    border-color: #A78BFA;
}

.kembalian-box {
    padding: 13px 14px;
    border-radius: 8px;
    background: #F9FAFB;
    border: 1px solid var(--border-color);
    margin-bottom: 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 14px;
}
.kembalian-box.sukses {
    background: #ECFDF5;
    border-color: #A7F3D0;
    color: #065F46;
}
.kembalian-box.kurang {
    background: #FEF2F2;
    border-color: #FECACA;
    color: #991B1B;
}

/* TOMBOL BAYAR (STATUS AKTIF VS DISABLED JELAS) */
.btn-pos-pay {
    width: 100%;
    padding: 14px 16px;
    font-size: 15px;
    font-weight: 700;
    justify-content: center;
    gap: 8px;
    border-radius: var(--radius-sm);
    background: linear-gradient(135deg, #5B21B6 0%, #6D28D9 100%);
    color: #FFFFFF;
    border: 1px solid #4C1D95;
    box-shadow: 0 4px 14px rgba(91, 33, 182, 0.34);
    cursor: pointer;
    transition: background 0.18s ease, transform 0.12s ease, box-shadow 0.18s ease;
}
.btn-pos-pay:not(:disabled):hover {
    background: linear-gradient(135deg, #4C1D95 0%, #5B21B6 100%);
    color: #FFFFFF;
    transform: translateY(-1px);
    box-shadow: 0 6px 18px rgba(76, 29, 149, 0.44);
}
.btn-pos-pay:not(:disabled):active {
    background: #3B0764;
    transform: translateY(0);
}
.btn-pos-pay:disabled {
    background: #D1D5DB;
    color: #4B5563;
    border: 1px solid #9CA3AF;
    box-shadow: none;
    cursor: not-allowed;
    transform: none;
}
.pos-pay-hint {
    margin-top: 8px;
    text-align: center;
    font-size: 13px;
    font-weight: 500;
    color: var(--pos-text-secondary);
}

/* MODAL KATALOG & DETAIL TRANSAKSI */
.modal-dialog-catalog {
    max-width: 720px;
    width: 100%;
    display: flex;
    flex-direction: column;
    max-height: 88vh;
}
.catalog-search-bar {
    padding: 14px 20px;
    border-bottom: 1px solid var(--border-color);
    background: #FFFFFF;
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
}
.catalog-search-input-wrap {
    position: relative;
    flex: 1;
    min-width: 220px;
}
.catalog-search-input {
    width: 100%;
    padding: 10px 14px 10px 38px;
    font-size: 14px;
    border: 1px solid #D8CEE8;
    border-radius: var(--radius-sm);
    color: var(--pos-text-main);
    background: #FAF9FC;
}
.catalog-search-input:focus {
    outline: none;
    border-color: #6D28D9;
    background: #FFFFFF;
    box-shadow: 0 0 0 3px rgba(109, 40, 217, 0.14);
}
.catalog-list-scroll {
    flex: 1;
    overflow-y: auto;
    max-height: 55vh;
    padding: 14px 20px;
    background: #FAF9FC;
}
.catalog-item-card {
    background: #FFFFFF;
    border: 1px solid var(--border-color);
    border-radius: 8px;
    padding: 14px 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    margin-bottom: 10px;
    transition: background 0.15s, border-color 0.15s, box-shadow 0.15s;
}
.catalog-item-card:last-child {
    margin-bottom: 0;
}
.catalog-item-card:hover {
    background: #FAF5FF;
    border-color: #C4B5FD;
    box-shadow: 0 2px 8px rgba(91, 33, 182, 0.08);
}
@media (max-width: 560px) {
    .catalog-item-card {
        flex-direction: column;
        align-items: stretch;
    }
}

.pos-badge-ok {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 5px;
    font-size: 13px;
    font-weight: 600;
    background: #ECFDF5;
    color: #065F46;
    border: 1px solid #A7F3D0;
}
.pos-badge-danger {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 5px;
    font-size: 13px;
    font-weight: 600;
    background: #FEE2E2;
    color: #991B1B;
    border: 1px solid #FECACA;
}
.pos-badge-cart {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 5px;
    font-size: 13px;
    font-weight: 600;
    background: #EDE9FE;
    color: #4C1D95;
    border: 1px solid #DDD6FE;
}
</style>

<div class="pos-wrapper">
<!-- NAVIGASI TAB POS VS RIWAYAT -->
<div class="pos-tab-nav">
    <a href="penjualan.php" class="pos-tab-btn <?= $tab === 'pos' ? 'active' : '' ?>">
        <?= icon('cart', '', 18) ?> Terminal Kasir (POS)
    </a>
    <a href="penjualan.php?tab=history" class="pos-tab-btn <?= $tab === 'history' ? 'active' : '' ?>">
        <?= icon('receipt', '', 18) ?> Riwayat Penjualan
    </a>
</div>

<?php if ($tab === 'pos'): ?>
<!-- =========================================================================
     TAB 1: TERMINAL KASIR (POINT OF SALE)
     ========================================================================= -->
<form action="penjualan.php?action=create" method="POST" id="formKasir">
    <?= csrfField() ?>
    <div class="pos-container">

        <!-- SISI KIRI: PENCARIAN & KERANJANG BELANJA -->
        <div>
            <!-- SCANNER & SEARCH BAR -->
            <div class="pos-scanner-box">
                <div class="pos-scanner-input-wrap">
                    <div class="pos-search-field">
                        <span class="pos-scanner-icon"><?= icon('search', '', 20) ?></span>
                        <input 
                            type="text" 
                            id="barcodeScannerInput" 
                            class="pos-scanner-input" 
                            placeholder="Scan Barcode / Ketik SKU / Nama Produk Konter... (Tekan Enter)" 
                            autocomplete="off" 
                            autofocus
                        >
                        <!-- Hasil Rekomendasi Live Autocomplete tepat di bawah kolom search -->
                        <div id="dropdownResults" class="pos-dropdown-results" role="listbox" aria-label="Hasil pencarian barang"></div>
                    </div>
                    <button type="button" class="btn btn-secondary btn-pos-catalog" onclick="openCatalogModal()" title="Buka daftar barang lengkap">
                        <?= icon('box', '', 16) ?> Katalog Barang
                    </button>
                </div>
            </div>

            <!-- TABEL KERANJANG KASIR -->
            <div class="pos-cart-card">
                <div class="pos-cart-header">
                    <div class="pos-cart-title">
                        <?= icon('cart', '', 18) ?> Keranjang Belanja Kasir
                        <span id="badgeTotalItems" class="badge-purple" style="font-size: 13px;">0 Item</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-secondary" onclick="clearCart()" style="color: #9B1C1C; font-size: 13px; padding: 6px 12px;">
                        <?= icon('delete', '', 14) ?> Kosongkan
                    </button>
                </div>

                <div class="table-responsive" style="border: none; border-radius: 0;">
                    <table class="pos-cart-table">
                        <thead>
                            <tr>
                                <th style="width: 36px; text-align: center;">#</th>
                                <th>Produk / Varian</th>
                                <th style="width: 110px; text-align: right;">Harga Satuan</th>
                                <th style="width: 118px; text-align: center;">Jumlah (Qty)</th>
                                <th style="width: 115px; text-align: right;">Subtotal</th>
                                <th style="width: 48px; text-align: center;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="cartTableBody">
                            <tr id="emptyCartRow">
                                <td colspan="6" style="text-align: center; padding: 48px 16px; color: var(--pos-text-secondary);">
                                    <div style="margin-bottom: 10px; color: #6D28D9;"><?= icon('cart', '', 42) ?></div>
                                    <div style="font-size: 15px; font-weight: 700; color: var(--pos-text-main);">Keranjang Kasir Masih Kosong</div>
                                    <div style="font-size: 13.5px; margin-top: 6px; color: var(--pos-text-secondary);">
                                        Scan barcode fisik, cari barang di atas, atau buka Katalog Barang untuk memulai transaksi.
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SISI KANAN: RINGKASAN PEMBAYARAN -->
        <div>
            <div class="pos-checkout-card">
                <!-- DISPLAY TOTAL HARGA -->
                <div class="pos-total-display">
                    <div class="pos-total-label">Total Tagihan Belanja</div>
                    <div class="pos-total-val" id="displayGrandTotal">Rp 0</div>
                    <div class="pos-total-qty" id="displayTotalQty">0 Unit Barang</div>
                </div>

                <!-- INFO META TRANSAKSI -->
                <div class="pos-meta-box">
                    <div class="pos-meta-row">
                        <span class="pos-meta-label">No. Struk</span>
                        <span class="pos-meta-value" style="font-family: monospace; color: #5B21B6; font-weight: 700;"><?= e($nextKodePenjualan) ?></span>
                        <input type="hidden" name="kode_penjualan" value="<?= e($nextKodePenjualan) ?>">
                    </div>
                    <div class="pos-meta-row">
                        <span class="pos-meta-label">Kasir Bertugas</span>
                        <span class="pos-meta-value"><?= e($currentUser['nama_lengkap']) ?></span>
                    </div>
                    <div class="pos-meta-row">
                        <span class="pos-meta-label">Tanggal</span>
                        <span class="pos-meta-value"><?= date('d M Y') ?></span>
                        <input type="hidden" name="tanggal_penjualan" value="<?= date('Y-m-d') ?>">
                    </div>
                </div>

                <!-- METODE PEMBAYARAN (TANPA EMOJI, IKON SVG GARIS) -->
                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="metodePembayaran" class="pos-form-label">Metode Pembayaran</label>
                    <div class="pos-select-wrap">
                        <span class="pos-select-icon" id="paymentMethodIcon"><?= icon('cash', '', 17) ?></span>
                        <select name="metode_pembayaran" id="metodePembayaran" class="form-control pos-select-input" onchange="onPaymentMethodChanged()">
                            <option value="Tunai">Uang Tunai (Cash)</option>
                            <option value="QRIS">QRIS (GoPay / OVO / Dana / BCA)</option>
                            <option value="Transfer Bank">Transfer Bank</option>
                            <option value="Kartu Debit">Kartu Debit / EDC</option>
                        </select>
                    </div>
                </div>

                <!-- NOMINAL UANG DITERIMA -->
                <div class="form-group" style="margin-bottom: 6px;">
                    <label for="nominalBayarInput" class="pos-form-label">Uang Diterima / Bayar (Rp)</label>
                    <input 
                        type="text" 
                        name="nominal_bayar" 
                        id="nominalBayarInput" 
                        class="form-control" 
                        placeholder="0" 
                        style="font-size: 16px; font-weight: 700; text-align: right; min-height: 44px;"
                        oninput="onNominalBayarInput(this)"
                    >
                </div>

                <!-- TOMBOL CEPAT UANG PAS & NOMINAL TUNAI -->
                <div class="quick-cash-grid" id="quickCashButtons">
                    <button type="button" class="btn-quick-cash" onclick="setExactCash()">Uang Pas</button>
                    <button type="button" class="btn-quick-cash" onclick="addCash(10000)">+10.000</button>
                    <button type="button" class="btn-quick-cash" onclick="addCash(20000)">+20.000</button>
                    <button type="button" class="btn-quick-cash" onclick="addCash(50000)">+50.000</button>
                    <button type="button" class="btn-quick-cash" onclick="addCash(100000)">+100.000</button>
                    <button type="button" class="btn-quick-cash" onclick="clearCash()">Reset</button>
                </div>

                <!-- KEMBALIAN DISPLAY -->
                <div class="kembalian-box sukses" id="kembalianBox">
                    <span style="font-size: 13.5px; font-weight: 600;">Kembalian</span>
                    <span id="displayKembalian" style="font-size: 16px; font-weight: 800;">Rp 0</span>
                </div>

                <!-- CATATAN TAMBAHAN (OPSIONAL) -->
                <div class="form-group" style="margin-bottom: 16px;">
                    <label for="posCatatanInput" class="pos-form-label">Catatan Struk (Opsional)</label>
                    <input type="text" id="posCatatanInput" name="keterangan" class="form-control" placeholder="Catatan transaksi..." style="font-size: 14px;">
                </div>

                <!-- TOMBOL BAYAR SEKARANG -->
                <button type="submit" id="btnSubmitBayar" class="btn btn-pos-pay" disabled>
                    <?= icon('check', '', 18) ?> Bayar &amp; Cetak Struk (F9)
                </button>
                <div id="payStatusHint" class="pos-pay-hint">Tambahkan barang ke keranjang terlebih dahulu</div>
            </div>
        </div>

    </div>
</form>

<!-- MODAL KATALOG PRODUK (OVERLAY MODAL DENGAN SCROLL INTERNAL) -->
<div class="modal-overlay modal" id="modalKatalog" role="dialog" aria-modal="true" aria-labelledby="modalKatalogTitle">
    <div class="modal-dialog modal-dialog-large modal-content modal-dialog-catalog">
        <div class="modal-header">
            <h2 class="modal-title" id="modalKatalogTitle" style="display: flex; align-items: center; gap: 8px;">
                <?= icon('box', '', 18) ?> Katalog Barang Konter
            </h2>
            <button type="button" class="modal-close" onclick="closeModal('modalKatalog')" aria-label="Tutup Katalog" title="Tutup (Esc)">&times;</button>
        </div>
        <div class="catalog-search-bar">
            <div class="catalog-search-input-wrap">
                <span class="pos-scanner-icon" style="left: 12px;"><?= icon('search', '', 16) ?></span>
                <input 
                    type="text" 
                    id="catalogSearchInput" 
                    class="catalog-search-input" 
                    placeholder="Cari nama barang, varian, kategori, atau kode SKU..." 
                    autocomplete="off"
                    oninput="filterCatalogModal(this.value)"
                >
            </div>
            <span id="catalogCountInfo" style="font-size: 13px; font-weight: 600; color: var(--pos-text-secondary); white-space: nowrap;"></span>
        </div>
        <div id="catalogModalList" class="catalog-list-scroll">
            <!-- Diisi secara dinamis via JS -->
        </div>
        <div class="modal-footer" style="justify-content: space-between; align-items: center;">
            <div style="font-size: 13.5px; color: var(--pos-text-secondary);">
                Keranjang saat ini: <strong id="catalogFooterCartSummary" style="color: #4C1D95;">0 Item (0 Unit)</strong>
            </div>
            <button type="button" class="btn" onclick="closeModal('modalKatalog')">Selesai &amp; Tutup</button>
        </div>
    </div>
</div>

<?php else: ?>
<!-- =========================================================================
     TAB 2: RIWAYAT PENJUALAN KASIR
     ========================================================================= -->
<div class="card" style="margin-bottom: 20px;">
    <!-- KARTU STATISTIK RINGKAS HARI INI -->
    <div class="stats-grid" style="margin-bottom: 20px;">
        <div class="stat-card">
            <div class="stat-icon"><?= icon('receipt', '', 22) ?></div>
            <div>
                <div class="stat-num"><?= (int)$statHariIni['total_transaksi'] ?></div>
                <div class="stat-label" style="font-size: 13px; color: var(--pos-text-secondary);">Transaksi Hari Ini</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><?= icon('cart', '', 22) ?></div>
            <div>
                <div class="stat-num"><?= (int)$statHariIni['unit_terjual_hari_ini'] ?></div>
                <div class="stat-label" style="font-size: 13px; color: var(--pos-text-secondary);">Aksesoris Terjual (Unit)</div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><?= icon('penjualan', '', 22) ?></div>
            <div>
                <div class="stat-num" style="font-size: 20px; color: #5B21B6;">
                    Rp <?= number_format($statHariIni['omzet_hari_ini'], 0, ',', '.') ?>
                </div>
                <div class="stat-label" style="font-size: 13px; color: var(--pos-text-secondary);">Omzet Kasir Hari Ini</div>
            </div>
        </div>
    </div>

    <!-- FILTER PENCARIAN -->
    <div class="filter-bar" style="flex-wrap: wrap; gap: 10px;">
        <form action="penjualan.php" method="GET" class="search-form" style="display: flex; gap: 8px; flex-wrap: wrap; width: 100%;">
            <input type="hidden" name="tab" value="history">
            <input 
                type="text" 
                name="q" 
                class="search-input" 
                placeholder="Cari no. struk / kasir / catatan..." 
                value="<?= e($searchQuery) ?>"
                style="flex: 1; min-width: 220px; font-size: 14px;"
            >
            <input 
                type="date" 
                name="tgl_mulai" 
                class="form-control" 
                value="<?= e($filterTglMulai) ?>"
                style="width: auto; font-size: 14px;"
                title="Tanggal Mulai"
            >
            <input 
                type="date" 
                name="tgl_selesai" 
                class="form-control" 
                value="<?= e($filterTglSelesai) ?>"
                style="width: auto; font-size: 14px;"
                title="Tanggal Selesai"
            >
            <button type="submit" class="btn btn-secondary" style="font-size: 13.5px;">
                <?= icon('search', '', 14) ?> Filter
            </button>
            <?php if ($searchQuery !== '' || $filterTglMulai !== '' || $filterTglSelesai !== ''): ?>
                <a href="penjualan.php?tab=history" class="btn btn-secondary" style="color: #9B1C1C; font-size: 13.5px;">Reset</a>
            <?php endif; ?>
        </form>
    </div>

    <!-- TABEL DAFTAR RIWAYAT PENJUALAN -->
    <div class="table-responsive">
        <table class="data-table" style="font-size: 14px;">
            <thead>
                <tr>
                    <th style="width: 155px; font-size: 13px;">No. Struk</th>
                    <th style="width: 145px; font-size: 13px;">Waktu</th>
                    <th style="font-size: 13px;">Kasir</th>
                    <th style="text-align: center; font-size: 13px;">Item / Qty</th>
                    <th style="text-align: right; font-size: 13px;">Total Transaksi</th>
                    <th style="font-size: 13px;">Metode / Keterangan</th>
                    <th style="text-align: center; width: 130px; font-size: 13px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarPenjualan)): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; padding: 32px; color: var(--pos-text-secondary); font-size: 14px;">
                            Belum ada riwayat transaksi penjualan yang sesuai dengan filter pencarian.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarPenjualan as $pj): ?>
                        <tr>
                            <td style="font-family: monospace; font-weight: 700; color: #5B21B6; font-size: 14px;">
                                <?= e($pj['kode_penjualan']) ?>
                            </td>
                            <td style="font-size: 13px; color: var(--pos-text-secondary);">
                                <?= date('d/m/Y H:i', strtotime($pj['created_at'])) ?>
                            </td>
                            <td style="font-size: 14px;">
                                <strong><?= e($pj['nama_kasir']) ?></strong>
                            </td>
                            <td style="text-align: center;">
                                <span class="badge-purple" style="font-size: 13px;"><?= (int)$pj['total_item'] ?> item</span>
                                <span style="font-size: 13px; color: var(--pos-text-secondary);">(<?= (int)$pj['total_unit'] ?> unit)</span>
                            </td>
                            <td style="text-align: right; font-weight: 700; color: #047857; font-size: 14px;">
                                Rp <?= number_format($pj['total_harga'], 0, ',', '.') ?>
                            </td>
                            <td style="font-size: 13px; color: var(--pos-text-secondary);">
                                <?= e($pj['keterangan'] ?: '-') ?>
                            </td>
                            <td style="text-align: center;">
                                <div style="display: flex; gap: 6px; justify-content: center;">
                                    <button type="button" class="btn btn-sm btn-secondary" onclick="openDetailModal(<?= (int)$pj['id_penjualan'] ?>)" title="Lihat Rincian Struk">
                                        <?= icon('view', '', 14) ?>
                                    </button>
                                    <a href="penjualan.php?action=print&id=<?= (int)$pj['id_penjualan'] ?>" target="_blank" class="btn btn-sm" title="Cetak Ulang Struk">
                                        <?= icon('printer', '', 14) ?>
                                    </a>
                                    <?php if ($isUserAdmin): ?>
                                        <button type="button" class="btn btn-sm btn-danger" onclick="confirmCancelPenjualan(<?= (int)$pj['id_penjualan'] ?>, <?= htmlspecialchars(json_encode($pj['kode_penjualan']), ENT_QUOTES, 'UTF-8') ?>)" title="Batalkan Transaksi &amp; Kembalikan Stok">
                                            <?= icon('delete', '', 14) ?>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL DETAIL STRUK TRANSAKSI PENJUALAN -->
<div class="modal-overlay modal <?= $detailNota ? 'active' : '' ?>" id="modalDetailPenjualan" role="dialog" aria-modal="true" aria-labelledby="modalDetailTitle">
    <div class="modal-dialog modal-dialog-large modal-content" style="max-width: 680px;">
        <div class="modal-header">
            <h2 class="modal-title" id="modalDetailTitle" style="display: flex; align-items: center; gap: 8px;">
                <?= icon('receipt', '', 18) ?> Rincian Transaksi Kasir
            </h2>
            <button type="button" class="modal-close" onclick="closeModal('modalDetailPenjualan')" aria-label="Tutup">&times;</button>
        </div>

        <div class="modal-body">
            <?php if ($detailNota): ?>
                <div style="background: #F9FAFB; border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 16px; margin-bottom: 16px;">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; font-size: 14px;">
                        <div>
                            <span style="font-size: 13px; color: var(--pos-text-secondary);">Nomor Nota:</span><br>
                            <strong style="font-family: monospace; font-size: 14.5px; color: #5B21B6;"><?= e($detailNota['kode_penjualan']) ?></strong>
                        </div>
                        <div>
                            <span style="font-size: 13px; color: var(--pos-text-secondary);">Tanggal &amp; Waktu:</span><br>
                            <strong><?= date('d M Y, H:i', strtotime($detailNota['created_at'])) ?></strong>
                        </div>
                        <div>
                            <span style="font-size: 13px; color: var(--pos-text-secondary);">Kasir yang Melayani:</span><br>
                            <strong><?= e($detailNota['nama_kasir']) ?></strong>
                        </div>
                        <div>
                            <span style="font-size: 13px; color: var(--pos-text-secondary);">Total Pembayaran:</span><br>
                            <strong style="font-size: 15px; color: #047857;">Rp <?= number_format($detailNota['total_harga'], 0, ',', '.') ?></strong>
                        </div>
                    </div>
                    <?php if (!empty($detailNota['keterangan'])): ?>
                        <div style="margin-top: 10px; padding-top: 10px; border-top: 1px dashed var(--border-color); font-size: 13px; color: var(--pos-text-secondary);">
                            <strong>Info Pembayaran / Catatan:</strong> <?= e($detailNota['keterangan']) ?>
                        </div>
                    <?php endif; ?>
                </div>

                <h3 style="font-size: 14.5px; margin-bottom: 10px; color: var(--pos-text-main);">Daftar Item Belanja:</h3>
                <div class="table-responsive">
                    <table class="data-table" style="font-size: 14px;">
                        <thead>
                            <tr>
                                <th style="width: 35px; font-size: 13px;">#</th>
                                <th style="font-size: 13px;">Produk &amp; Varian</th>
                                <th style="text-align: right; font-size: 13px;">Harga Satuan</th>
                                <th style="text-align: center; font-size: 13px;">Jumlah</th>
                                <th style="text-align: right; font-size: 13px;">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $totalItemCount = 0;
                            foreach ($detailItems as $idx => $it): 
                                $totalItemCount += (int)$it['jumlah'];
                            ?>
                                <tr>
                                    <td><?= $idx + 1 ?></td>
                                    <td>
                                        <strong><?= e($it['nama_barang']) ?></strong>
                                        <div style="font-size: 13px; color: var(--pos-text-secondary);">
                                            Varian: <?= e($it['nama_varian']) ?> | SKU: <?= e($it['kode_varian']) ?>
                                        </div>
                                    </td>
                                    <td style="text-align: right;">
                                        Rp <?= number_format($it['harga_jual_satuan'], 0, ',', '.') ?>
                                    </td>
                                    <td style="text-align: center; font-weight: 700;">
                                        <?= (int)$it['jumlah'] ?> unit
                                    </td>
                                    <td style="text-align: right; font-weight: 700;">
                                        Rp <?= number_format($it['subtotal'], 0, ',', '.') ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th colspan="3" style="text-align: right; font-size: 13px;">TOTAL:</th>
                                <th style="text-align: center; font-size: 13.5px;"><?= $totalItemCount ?> unit</th>
                                <th style="text-align: right; font-size: 14.5px; color: #047857;">
                                    Rp <?= number_format($detailNota['total_harga'], 0, ',', '.') ?>
                                </th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($detailNota): ?>
            <div class="modal-footer" style="justify-content: space-between; flex-wrap: wrap; gap: 10px;">
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <a href="penjualan.php?action=print&id=<?= (int)$detailNota['id_penjualan'] ?>" target="_blank" class="btn">
                        <?= icon('printer', '', 14) ?> Cetak Struk Belanja
                    </a>
                    <?php if ($isUserAdmin): ?>
                        <button type="button" class="btn btn-danger" onclick="closeModal('modalDetailPenjualan'); confirmCancelPenjualan(<?= (int)$detailNota['id_penjualan'] ?>, <?= htmlspecialchars(json_encode($detailNota['kode_penjualan']), ENT_QUOTES, 'UTF-8') ?>)">
                            <?= icon('delete', '', 14) ?> Batalkan Nota
                        </button>
                    <?php endif; ?>
                </div>
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalDetailPenjualan')">Tutup</button>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($isUserAdmin): ?>
<!-- MODAL KONFIRMASI BATALKAN PENJUALAN (KF-14) -->
<div class="modal-overlay modal" id="modalCancelPenjualan" role="dialog" aria-modal="true" aria-labelledby="modalCancelPjTitle">
    <div class="modal-dialog modal-content" style="max-width: 480px;">
        <form action="penjualan.php?action=cancel" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="cancel_penjualan_id" name="id_penjualan" value="">
            <div class="modal-header">
                <h2 class="modal-title" id="modalCancelPjTitle" style="display: flex; align-items: center; gap: 8px;">
                    <?= icon('alert', '', 18) ?> Batalkan Transaksi Penjualan
                </h2>
                <button type="button" class="modal-close" onclick="closeModal('modalCancelPenjualan')" aria-label="Tutup">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14px; margin-bottom: 12px; color: var(--pos-text-main);">
                    Apakah Anda yakin ingin membatalkan transaksi penjualan <strong id="cancel_penjualan_kode" style="font-family: monospace;"></strong>?
                </p>
                <div class="alert alert-warning" style="margin-bottom: 0; font-size: 13.5px;">
                    <?= icon('alert', '', 18) ?>
                    <div>
                        Pembatalan akan menghapus nota penjualan dan otomatis <strong>mengembalikan stok fisik</strong> seluruh barang pada nota ini ke etalase konter.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCancelPenjualan')">Kembali</button>
                <button type="submit" class="btn btn-danger">Ya, Batalkan Transaksi</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
</div>

<!-- =========================================================================
     JAVASCRIPT LOGIC UNTUK POS KASIR
     ========================================================================= -->
<script>
// Data Master Seluruh Varian Produk (dapat disegarkan via AJAX)
let MASTER_VARIANTS = <?= json_encode($listVarian, JSON_UNESCAPED_UNICODE) ?>;

// Ikon SVG Garis Konsisten untuk Metode Pembayaran
const PAYMENT_METHOD_ICONS = {
    'Tunai': <?= json_encode(icon('cash', '', 17)) ?>,
    'QRIS': <?= json_encode(icon('qrcode', '', 17)) ?>,
    'Transfer Bank': <?= json_encode(icon('bank', '', 17)) ?>,
    'Kartu Debit': <?= json_encode(icon('credit-card', '', 17)) ?>
};

// State Keranjang Belanja Kasir
let cartItems = [];
let activeDropdownIndex = -1;
let lastDropdownMatches = [];

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

// Formatter Rupiah JS
function formatRupiah(num) {
    return 'Rp ' + Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

// Inisialisasi Scanner, Autocomplete & Keyboard Shortcuts
document.addEventListener('DOMContentLoaded', function() {
    const scannerInput = document.getElementById('barcodeScannerInput');
    const dropdown = document.getElementById('dropdownResults');

    if (scannerInput && dropdown) {
        scannerInput.addEventListener('input', function() {
            const query = this.value.trim().toLowerCase();
            activeDropdownIndex = -1;

            if (query.length === 0) {
                dropdown.style.display = 'none';
                dropdown.innerHTML = '';
                lastDropdownMatches = [];
                return;
            }

            const matches = MASTER_VARIANTS.filter(v => {
                const sku = (v.kode_varian || '').toLowerCase();
                const name = (v.nama_barang || '').toLowerCase();
                const varName = (v.nama_varian || '').toLowerCase();
                const cat = (v.nama_kategori || '').toLowerCase();
                return sku.includes(query) || name.includes(query) || varName.includes(query) || cat.includes(query);
            }).slice(0, 8);

            lastDropdownMatches = matches;

            if (matches.length === 0) {
                dropdown.innerHTML = '<div style="padding: 14px; text-align: center; color: #524A60; font-size: 13.5px; font-weight: 500;">Barang tidak ditemukan</div>';
                dropdown.style.display = 'block';
                return;
            }

            let html = '';
            matches.forEach((item, idx) => {
                const isOutOfStock = parseInt(item.stok) <= 0;
                const badgeStock = isOutOfStock 
                    ? '<span class="pos-badge-danger">Habis</span>'
                    : `<span class="pos-badge-ok">Stok: ${parseInt(item.stok)}</span>`;

                html += `
                    <div class="pos-dropdown-item ${isOutOfStock ? 'disabled' : ''}" data-index="${idx}" role="option" onclick="selectVariantFromDropdown(${parseInt(item.id_varian)})">
                        <div style="min-width: 0;">
                            <div style="font-weight: 700; font-size: 14px; color: #292333;">${escapeHtml(item.nama_barang)}</div>
                            <div style="font-size: 13px; color: #524A60; margin-top: 2px;">
                                ${escapeHtml(item.nama_varian)} &bull; <span style="font-family: monospace; font-weight: 600; color: #4C1D95;">${escapeHtml(item.kode_varian)}</span>
                            </div>
                        </div>
                        <div style="text-align: right; flex-shrink: 0;">
                            <div style="font-weight: 700; color: #5B21B6; font-size: 14px;">${formatRupiah(item.harga_jual)}</div>
                            <div style="margin-top: 3px;">${badgeStock}</div>
                        </div>
                    </div>
                `;
            });
            dropdown.innerHTML = html;
            dropdown.style.display = 'block';
        });

        // Tangani Arrow Keys, Escape & Tombol Enter (Barcode Scanner / Search)
        scannerInput.addEventListener('keydown', function(e) {
            if (e.key === 'ArrowDown' && lastDropdownMatches.length > 0) {
                e.preventDefault();
                activeDropdownIndex = (activeDropdownIndex + 1) % lastDropdownMatches.length;
                highlightDropdownItem();
                return;
            }
            if (e.key === 'ArrowUp' && lastDropdownMatches.length > 0) {
                e.preventDefault();
                activeDropdownIndex = activeDropdownIndex <= 0 ? lastDropdownMatches.length - 1 : activeDropdownIndex - 1;
                highlightDropdownItem();
                return;
            }
            if (e.key === 'Escape') {
                dropdown.style.display = 'none';
                activeDropdownIndex = -1;
                return;
            }
            if (e.key === 'Enter') {
                e.preventDefault();
                const query = this.value.trim().toLowerCase();
                if (!query) return;

                let chosen = null;
                if (activeDropdownIndex >= 0 && lastDropdownMatches[activeDropdownIndex]) {
                    chosen = lastDropdownMatches[activeDropdownIndex];
                } else {
                    chosen = MASTER_VARIANTS.find(v => (v.kode_varian || '').toLowerCase() === query);
                    if (!chosen) {
                        chosen = lastDropdownMatches.find(v => parseInt(v.stok) > 0) || lastDropdownMatches[0] || MASTER_VARIANTS.find(v => {
                            const sku = (v.kode_varian || '').toLowerCase();
                            const name = (v.nama_barang || '').toLowerCase();
                            return sku.includes(query) || name.includes(query);
                        });
                    }
                }

                if (chosen) {
                    addItemToCart(chosen.id_varian);
                    this.value = '';
                    dropdown.style.display = 'none';
                    lastDropdownMatches = [];
                    activeDropdownIndex = -1;
                } else {
                    alert('Barang dengan kode "' + query + '" tidak ditemukan!');
                }
            }
        });
    }

    // Klik di luar dropdown untuk menutup
    document.addEventListener('click', function(e) {
        if (dropdown && scannerInput && !scannerInput.contains(e.target) && !dropdown.contains(e.target)) {
            dropdown.style.display = 'none';
        }
    });

    // Shortcut Esc untuk menutup modal & F9 hanya berfungsi saat tombol bayar aktif
    window.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            ['modalKatalog', 'modalDetailPenjualan', 'modalCancelPenjualan'].forEach(function(modalId) {
                const modalEl = document.getElementById(modalId);
                if (modalEl && modalEl.classList.contains('active')) {
                    closeModal(modalId);
                }
            });
            return;
        }

        if (e.key === 'F9') {
            e.preventDefault();
            const btnSubmit = document.getElementById('btnSubmitBayar');
            if (btnSubmit && !btnSubmit.disabled) {
                btnSubmit.click();
            }
        }
    });

    // Sinkronkan status awal tombol bayar
    updatePayButtonState();
});

function highlightDropdownItem() {
    const items = document.querySelectorAll('#dropdownResults .pos-dropdown-item');
    items.forEach((el, idx) => {
        if (idx === activeDropdownIndex) {
            el.classList.add('is-highlighted');
            el.scrollIntoView({ block: 'nearest' });
        } else {
            el.classList.remove('is-highlighted');
        }
    });
}

function selectVariantFromDropdown(idVarian) {
    const variant = MASTER_VARIANTS.find(v => parseInt(v.id_varian) === parseInt(idVarian));
    if (variant && parseInt(variant.stok) <= 0) {
        addItemToCart(idVarian);
        return;
    }
    addItemToCart(idVarian);
    const scannerInput = document.getElementById('barcodeScannerInput');
    const dropdown = document.getElementById('dropdownResults');
    if (scannerInput) {
        scannerInput.value = '';
        scannerInput.focus();
    }
    if (dropdown) dropdown.style.display = 'none';
    lastDropdownMatches = [];
    activeDropdownIndex = -1;
}

function addItemToCart(idVarian) {
    const variant = MASTER_VARIANTS.find(v => parseInt(v.id_varian) === parseInt(idVarian));
    if (!variant) return;

    const stokMaks = parseInt(variant.stok);
    if (stokMaks <= 0) {
        alert(`Perhatian: Stok untuk barang '${variant.nama_barang} - ${variant.nama_varian}' sudah HABIS! Tidak dapat ditambahkan ke keranjang.`);
        return;
    }

    const existingIndex = cartItems.findIndex(i => parseInt(i.id_varian) === parseInt(idVarian));
    if (existingIndex > -1) {
        if (cartItems[existingIndex].jumlah + 1 > stokMaks) {
            alert(`Stok tidak mencukupi! Sisa stok fisik '${variant.nama_barang} (${variant.nama_varian})' hanya ${stokMaks} unit.`);
            return;
        }
        cartItems[existingIndex].jumlah += 1;
    } else {
        cartItems.push({
            id_varian: parseInt(variant.id_varian),
            nama_barang: variant.nama_barang,
            nama_varian: variant.nama_varian,
            kode_varian: variant.kode_varian,
            nama_kategori: variant.nama_kategori,
            stok: stokMaks,
            harga_jual: parseFloat(variant.harga_jual),
            jumlah: 1
        });
    }

    renderCart();

    // Jika modal katalog terbuka, perbarui status katalog & beri umpan balik toast tanpa menutup modal
    const modalKatalog = document.getElementById('modalKatalog');
    if (modalKatalog && modalKatalog.classList.contains('active')) {
        const searchVal = document.getElementById('catalogSearchInput')?.value || '';
        filterCatalogModal(searchVal);
        if (typeof window.showSuccessToast === 'function') {
            window.showSuccessToast(`Ditambahkan ke keranjang: ${variant.nama_barang} (${variant.nama_varian})`, 2500);
        }
    }
}

function updateCartQty(index, newQty) {
    if (!cartItems[index]) return;
    newQty = parseInt(newQty);
    if (isNaN(newQty) || newQty <= 0) {
        newQty = 1;
    }

    const stokMaks = cartItems[index].stok;
    if (newQty > stokMaks) {
        alert(`Kuantitas melebihi stok fisik! Sisa stok untuk item ini adalah ${stokMaks} unit.`);
        newQty = stokMaks;
    }

    cartItems[index].jumlah = newQty;
    renderCart();
}

function changeQtyByStep(index, step) {
    if (!cartItems[index]) return;
    const currentQty = cartItems[index].jumlah;
    if (currentQty + step <= 0) {
        removeCartItem(index);
        return;
    }
    updateCartQty(index, currentQty + step);
}

function removeCartItem(index) {
    cartItems.splice(index, 1);
    renderCart();
}

function clearCart() {
    if (cartItems.length > 0 && confirm('Kosongkan semua barang dari keranjang kasir?')) {
        cartItems = [];
        renderCart();
    }
}

function renderCart() {
    const tbody = document.getElementById('cartTableBody');
    const badgeTotal = document.getElementById('badgeTotalItems');
    if (!tbody) return;

    if (cartItems.length === 0) {
        tbody.innerHTML = `
            <tr id="emptyCartRow">
                <td colspan="6" style="text-align: center; padding: 48px 16px; color: #524A60;">
                    <div style="margin-bottom: 10px; color: #6D28D9;"><?= icon('cart', '', 42) ?></div>
                    <div style="font-size: 15px; font-weight: 700; color: #292333;">Keranjang Kasir Masih Kosong</div>
                    <div style="font-size: 13.5px; margin-top: 6px; color: #524A60;">
                        Scan barcode fisik, cari barang di atas, atau buka Katalog Barang untuk memulai transaksi.
                    </div>
                </td>
            </tr>
        `;
        if (badgeTotal) badgeTotal.textContent = '0 Item';
        updateCatalogFooterSummary(0, 0);
        updateTotals(0, 0);
        return;
    }

    let html = '';
    let grandTotal = 0;
    let totalQty = 0;

    cartItems.forEach((item, idx) => {
        const subtotal = item.jumlah * item.harga_jual;
        grandTotal += subtotal;
        totalQty += item.jumlah;

        html += `
            <tr>
                <td style="text-align: center; color: #524A60; font-weight: 600;">${idx + 1}</td>
                <td>
                    <div style="font-weight: 700; font-size: 14px; color: #292333;">${escapeHtml(item.nama_barang)}</div>
                    <div style="font-size: 13px; color: #524A60; margin-top: 3px;">
                        <span>${escapeHtml(item.nama_varian)}</span> &bull; 
                        <span style="font-family: monospace; font-weight: 600; color: #5B21B6;">${escapeHtml(item.kode_varian)}</span>
                    </div>
                    <input type="hidden" name="items[${idx}][id_varian]" value="${item.id_varian}">
                </td>
                <td style="text-align: right; font-weight: 600; font-size: 14px; color: #292333;">
                    ${formatRupiah(item.harga_jual)}
                </td>
                <td style="text-align: center;">
                    <div class="pos-qty-ctrl">
                        <button type="button" class="pos-qty-btn" onclick="changeQtyByStep(${idx}, -1)" aria-label="Kurangi jumlah">&minus;</button>
                        <input 
                            type="number" 
                            name="items[${idx}][jumlah]" 
                            class="pos-qty-input" 
                            value="${item.jumlah}" 
                            min="1" 
                            max="${item.stok}"
                            onchange="updateCartQty(${idx}, this.value)"
                        >
                        <button type="button" class="pos-qty-btn" onclick="changeQtyByStep(${idx}, 1)" aria-label="Tambah jumlah">+</button>
                    </div>
                    <div style="font-size: 13px; color: #524A60; margin-top: 4px;">Maks: ${item.stok} unit</div>
                </td>
                <td style="text-align: right; font-weight: 700; font-size: 14px; color: #5B21B6;">
                    ${formatRupiah(subtotal)}
                </td>
                <td style="text-align: center;">
                    <button type="button" class="btn btn-sm btn-secondary" onclick="removeCartItem(${idx})" title="Hapus dari keranjang" aria-label="Hapus item" style="color: #9B1C1C; font-size: 15px; padding: 5px 10px;">
                        &times;
                    </button>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;
    if (badgeTotal) badgeTotal.textContent = `${cartItems.length} Item`;
    updateCatalogFooterSummary(cartItems.length, totalQty);
    updateTotals(grandTotal, totalQty);
}

function updateCatalogFooterSummary(itemCount, totalQty) {
    const el = document.getElementById('catalogFooterCartSummary');
    if (el) {
        el.textContent = `${itemCount} Item (${totalQty} Unit)`;
    }
}

function updateTotals(grandTotal, totalQty) {
    const displayTotal = document.getElementById('displayGrandTotal');
    const displayQty = document.getElementById('displayTotalQty');
    if (displayTotal) displayTotal.textContent = formatRupiah(grandTotal);
    if (displayQty) displayQty.textContent = `${totalQty} Unit Barang`;

    const methodEl = document.getElementById('metodePembayaran');
    const bayarInput = document.getElementById('nominalBayarInput');
    if (methodEl && methodEl.value !== 'Tunai' && bayarInput) {
        bayarInput.value = grandTotal > 0 ? formatNumberPlain(grandTotal) : '';
    }

    calculateKembalian(grandTotal);
}

function onPaymentMethodChanged() {
    const methodSelect = document.getElementById('metodePembayaran');
    const method = methodSelect ? methodSelect.value : 'Tunai';
    const quickGrid = document.getElementById('quickCashButtons');
    const bayarInput = document.getElementById('nominalBayarInput');
    const iconContainer = document.getElementById('paymentMethodIcon');

    if (iconContainer && PAYMENT_METHOD_ICONS[method]) {
        iconContainer.innerHTML = PAYMENT_METHOD_ICONS[method];
    }

    if (method !== 'Tunai') {
        if (quickGrid) quickGrid.style.display = 'none';
        const total = getCartGrandTotal();
        if (bayarInput) {
            bayarInput.value = total > 0 ? formatNumberPlain(total) : '';
            bayarInput.readOnly = true;
        }
    } else {
        if (quickGrid) quickGrid.style.display = 'grid';
        if (bayarInput) {
            bayarInput.readOnly = false;
        }
    }
    calculateKembalian();
}

function getCartGrandTotal() {
    return cartItems.reduce((acc, it) => acc + (it.jumlah * it.harga_jual), 0);
}

function formatNumberPlain(val) {
    return Math.round(val).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function onNominalBayarInput(input) {
    let val = input.value.replace(/\D/g, '');
    if (val === '') {
        input.value = '';
    } else {
        input.value = parseInt(val, 10).toLocaleString('id-ID');
    }
    calculateKembalian();
}

function calculateKembalian(customTotal) {
    const total = customTotal !== undefined ? customTotal : getCartGrandTotal();
    const bayarInput = document.getElementById('nominalBayarInput');
    const displayKembalian = document.getElementById('displayKembalian');
    const box = document.getElementById('kembalianBox');

    if (!bayarInput || !displayKembalian || !box) return;

    const rawBayar = bayarInput.value.replace(/\D/g, '');
    const bayar = parseFloat(rawBayar) || 0;
    const diff = bayar - total;

    if (bayar === 0 && total === 0) {
        displayKembalian.textContent = 'Rp 0';
        box.className = 'kembalian-box sukses';
    } else if (diff >= 0) {
        displayKembalian.textContent = formatRupiah(diff);
        box.className = 'kembalian-box sukses';
    } else {
        displayKembalian.textContent = 'Kurang ' + formatRupiah(Math.abs(diff));
        box.className = 'kembalian-box kurang';
    }

    updatePayButtonState(total, bayar);
}

function updatePayButtonState(customTotal, customBayar) {
    const btnSubmit = document.getElementById('btnSubmitBayar');
    const hintEl = document.getElementById('payStatusHint');
    if (!btnSubmit) return;

    const method = document.getElementById('metodePembayaran')?.value || 'Tunai';
    const total = customTotal !== undefined ? customTotal : getCartGrandTotal();
    const rawBayar = document.getElementById('nominalBayarInput')?.value.replace(/\D/g, '') || '';
    const bayar = customBayar !== undefined ? customBayar : (parseFloat(rawBayar) || 0);

    let isValid = false;
    let hintText = '';

    if (cartItems.length === 0) {
        isValid = false;
        hintText = 'Tambahkan barang ke keranjang terlebih dahulu';
    } else if (method === 'Tunai' && bayar < total) {
        isValid = false;
        hintText = 'Uang diterima masih kurang ' + formatRupiah(total - bayar);
    } else {
        isValid = true;
        hintText = 'Transaksi siap diproses (Tekan F9)';
    }

    btnSubmit.disabled = !isValid;
    if (hintEl) {
        hintEl.textContent = hintText;
        hintEl.style.color = isValid ? '#065F46' : (cartItems.length > 0 ? '#991B1B' : '#524A60');
    }
}

function setExactCash() {
    const total = getCartGrandTotal();
    const bayarInput = document.getElementById('nominalBayarInput');
    if (bayarInput) {
        bayarInput.value = total > 0 ? formatNumberPlain(total) : '';
        calculateKembalian();
    }
}

function addCash(amount) {
    const bayarInput = document.getElementById('nominalBayarInput');
    if (!bayarInput) return;
    const current = parseFloat(bayarInput.value.replace(/\D/g, '')) || 0;
    bayarInput.value = formatNumberPlain(current + amount);
    calculateKembalian();
}

function clearCash() {
    const bayarInput = document.getElementById('nominalBayarInput');
    if (bayarInput) {
        bayarInput.value = '';
        calculateKembalian();
    }
}

// Refresh stok real-time via AJAX untuk mencegah stok basi saat ada perubahan paralel
function refreshLiveVariants(onUpdated) {
    fetch('penjualan.php?action=variants_json', { credentials: 'same-origin' })
        .then(res => res.ok ? res.json() : null)
        .then(data => {
            if (data && Array.isArray(data.variants)) {
                MASTER_VARIANTS = data.variants;
                // Sinkronkan batas maksimal stok untuk item yang sudah ada di keranjang
                cartItems.forEach(ci => {
                    const latest = MASTER_VARIANTS.find(v => parseInt(v.id_varian) === parseInt(ci.id_varian));
                    if (latest) {
                        ci.stok = parseInt(latest.stok);
                        ci.harga_jual = parseFloat(latest.harga_jual);
                    }
                });
                if (typeof onUpdated === 'function') {
                    onUpdated();
                }
            }
        })
        .catch(() => {
            // Gunakan cache lokal jika offline / error jaringan
        });
}

// Modal Katalog Barang
function openCatalogModal() {
    const searchInput = document.getElementById('catalogSearchInput');
    if (searchInput) searchInput.value = '';
    renderCatalogModal(MASTER_VARIANTS);
    const modal = document.getElementById('modalKatalog');
    if (modal) {
        modal.classList.add('active');
        document.body.style.overflow = 'hidden';
        setTimeout(() => {
            if (searchInput) searchInput.focus();
        }, 50);
    }
    refreshLiveVariants(function() {
        const modalEl = document.getElementById('modalKatalog');
        if (modalEl && modalEl.classList.contains('active')) {
            const currentQuery = document.getElementById('catalogSearchInput')?.value || '';
            filterCatalogModal(currentQuery);
        }
    });
}

function renderCatalogModal(items) {
    const listContainer = document.getElementById('catalogModalList');
    const countInfo = document.getElementById('catalogCountInfo');
    if (!listContainer) return;

    if (countInfo) {
        countInfo.textContent = `${items.length} produk`;
    }

    if (items.length === 0) {
        listContainer.innerHTML = '<div style="text-align: center; padding: 32px 16px; color: #524A60; font-size: 14px;">Tidak ada barang yang cocok dengan pencarian Anda.</div>';
        return;
    }

    let html = '';
    items.forEach(it => {
        const stokAktual = parseInt(it.stok);
        const isOutOfStock = stokAktual <= 0;
        const inCart = cartItems.find(c => parseInt(c.id_varian) === parseInt(it.id_varian));
        const qtyInCart = inCart ? parseInt(inCart.jumlah) : 0;
        const reachedLimit = !isOutOfStock && qtyInCart >= stokAktual;
        const btnDisabled = isOutOfStock || reachedLimit;

        let btnText = '+ Tambah';
        if (isOutOfStock) btnText = 'Habis';
        else if (reachedLimit) btnText = 'Stok Maks';

        html += `
            <div class="catalog-item-card">
                <div style="min-width: 0; flex: 1;">
                    <div style="font-weight: 700; font-size: 14.5px; color: #292333;">${escapeHtml(it.nama_barang)}</div>
                    <div style="font-size: 13px; color: #524A60; margin-top: 4px; display: flex; flex-wrap: wrap; align-items: center; gap: 6px;">
                        <span>Varian: <strong style="color: #292333;">${escapeHtml(it.nama_varian)}</strong></span>
                        <span>&bull;</span>
                        <span class="badge-purple" style="font-size: 13px;">${escapeHtml(it.nama_kategori)}</span>
                        <span>&bull;</span>
                        <span style="font-family: monospace; font-weight: 600; color: #4C1D95;">${escapeHtml(it.kode_varian)}</span>
                    </div>
                    <div style="margin-top: 8px; display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                        ${isOutOfStock 
                            ? '<span class="pos-badge-danger">Stok Habis (0 unit)</span>' 
                            : `<span class="pos-badge-ok">Sisa Stok: ${stokAktual} unit</span>`}
                        ${qtyInCart > 0 
                            ? `<span class="pos-badge-cart">Di keranjang: ${qtyInCart}</span>` 
                            : ''}
                    </div>
                </div>
                <div style="text-align: right; flex-shrink: 0;">
                    <div style="font-weight: 800; color: #5B21B6; font-size: 15px; margin-bottom: 8px;">
                        ${formatRupiah(it.harga_jual)}
                    </div>
                    <button 
                        type="button" 
                        class="btn btn-sm ${btnDisabled ? 'btn-secondary' : ''}" 
                        ${btnDisabled ? 'disabled style="opacity: 0.65; cursor: not-allowed;"' : 'style="font-size: 13.5px; padding: 7px 14px;"'} 
                        onclick="addItemToCart(${parseInt(it.id_varian)});"
                    >
                        ${btnText}
                    </button>
                </div>
            </div>
        `;
    });
    listContainer.innerHTML = html;
}

function filterCatalogModal(query) {
    const q = (query || '').toLowerCase().trim();
    if (!q) {
        renderCatalogModal(MASTER_VARIANTS);
        return;
    }
    const filtered = MASTER_VARIANTS.filter(v => {
        return (v.nama_barang || '').toLowerCase().includes(q) ||
               (v.nama_varian || '').toLowerCase().includes(q) ||
               (v.nama_kategori || '').toLowerCase().includes(q) ||
               (v.kode_varian || '').toLowerCase().includes(q);
    });
    renderCatalogModal(filtered);
}

function openDetailModal(idPenjualan) {
    window.location.href = `penjualan.php?tab=history&view_detail=${idPenjualan}`;
}

function confirmCancelPenjualan(idPenjualan, kode) {
    const idEl = document.getElementById('cancel_penjualan_id');
    const kodeEl = document.getElementById('cancel_penjualan_kode');
    const modalEl = document.getElementById('modalCancelPenjualan');
    if (idEl) idEl.value = idPenjualan;
    if (kodeEl) kodeEl.textContent = kode;
    if (modalEl) {
        modalEl.classList.add('active');
        document.body.style.overflow = 'hidden';
    }
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('active');
    document.body.style.overflow = '';
    if (id === 'modalKatalog') {
        const scannerInput = document.getElementById('barcodeScannerInput');
        if (scannerInput) scannerInput.focus();
    }
    if (id === 'modalDetailPenjualan') {
        window.history.replaceState({}, document.title, 'penjualan.php?tab=history');
    }
}

// Validasi Form Sebelum Kirim
document.getElementById('formKasir')?.addEventListener('submit', function(e) {
    if (cartItems.length === 0) {
        e.preventDefault();
        alert('Keranjang kasir masih kosong! Pilih minimal satu barang sebelum memproses pembayaran.');
        return false;
    }

    const method = document.getElementById('metodePembayaran').value;
    const total = getCartGrandTotal();
    const bayarInput = document.getElementById('nominalBayarInput');
    const bayar = parseFloat((bayarInput?.value || '').replace(/\D/g, '')) || 0;

    if (method === 'Tunai' && bayar < total) {
        e.preventDefault();
        alert(`Uang pembayaran tunai masih kurang!\nTotal Belanja: ${formatRupiah(total)}\nUang Diterima: ${formatRupiah(bayar)}`);
        bayarInput.focus();
        return false;
    }

    return true;
});

window.addEventListener('click', function(e) {
    ['modalKatalog', 'modalDetailPenjualan', 'modalCancelPenjualan'].forEach(function(modalId) {
        const el = document.getElementById(modalId);
        if (el && e.target === el) {
            closeModal(modalId);
        }
    });
});
</script>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
