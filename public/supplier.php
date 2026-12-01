<?php
/**
 * Modul Master Data: Supplier (Pemasok / Toko Grosir)
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Wajib login & peran manajerial (Admin / Pemilik Toko)
requireAuth('login.php');
requireAdmin('penjualan.php');

$pdo = getDbConnection();
$action = $_GET['action'] ?? '';

// =========================================================================
// 1. PROSES FORM (POST: CREATE, UPDATE, DELETE)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validasi Keamanan Token CSRF
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan coba lagi.');
        redirect('supplier.php');
    }

    // A. TAMBAH SUPPLIER BARU
    if ($action === 'create') {
        $namaSupplier = cleanInput($_POST['nama_supplier'] ?? '');
        $namaKontak   = cleanInput($_POST['nama_kontak'] ?? '');
        $noTelepon    = cleanInput($_POST['no_telepon'] ?? '');
        $alamat       = cleanInput($_POST['alamat'] ?? '');

        if ($namaSupplier === '') {
            setFlash('error', 'Nama supplier / toko grosir wajib diisi.');
            redirect('supplier.php');
        }

        if (mb_strlen($namaSupplier) > 150) {
            setFlash('error', 'Nama supplier maksimal 150 karakter.');
            redirect('supplier.php');
        }

        if ($noTelepon !== '' && mb_strlen($noTelepon) > 20) {
            setFlash('error', 'Nomor telepon maksimal 20 digit.');
            redirect('supplier.php');
        }

        // Simpan ke database dengan Prepared Statement
        $stmt = $pdo->prepare("
            INSERT INTO supplier (nama_supplier, nama_kontak, no_telepon, alamat) 
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([
            $namaSupplier,
            $namaKontak !== '' ? $namaKontak : null,
            $noTelepon !== '' ? $noTelepon : null,
            $alamat !== '' ? $alamat : null
        ]);

        setFlash('success', "Supplier '{$namaSupplier}' berhasil ditambahkan.");
        redirect('supplier.php');
    }

    // B. EDIT SUPPLIER
    if ($action === 'update') {
        $idSupplier   = (int) ($_POST['id_supplier'] ?? 0);
        $namaSupplier = cleanInput($_POST['nama_supplier'] ?? '');
        $namaKontak   = cleanInput($_POST['nama_kontak'] ?? '');
        $noTelepon    = cleanInput($_POST['no_telepon'] ?? '');
        $alamat       = cleanInput($_POST['alamat'] ?? '');

        if ($idSupplier <= 0 || $namaSupplier === '') {
            setFlash('error', 'Data supplier tidak valid atau nama supplier kosong.');
            redirect('supplier.php');
        }

        if (mb_strlen($namaSupplier) > 150) {
            setFlash('error', 'Nama supplier maksimal 150 karakter.');
            redirect('supplier.php');
        }

        // Update database
        $stmt = $pdo->prepare("
            UPDATE supplier 
            SET nama_supplier = ?, nama_kontak = ?, no_telepon = ?, alamat = ? 
            WHERE id_supplier = ?
        ");
        $stmt->execute([
            $namaSupplier,
            $namaKontak !== '' ? $namaKontak : null,
            $noTelepon !== '' ? $noTelepon : null,
            $alamat !== '' ? $alamat : null,
            $idSupplier
        ]);

        setFlash('success', "Data supplier '{$namaSupplier}' berhasil diperbarui.");
        redirect('supplier.php');
    }

    // C. HAPUS SUPPLIER
    if ($action === 'delete') {
        $idSupplier = (int) ($_POST['id_supplier'] ?? 0);

        if ($idSupplier <= 0) {
            setFlash('error', 'ID supplier tidak valid.');
            redirect('supplier.php');
        }

        // Ambil data supplier
        $getStmt = $pdo->prepare("SELECT nama_supplier FROM supplier WHERE id_supplier = ?");
        $getStmt->execute([$idSupplier]);
        $supplier = $getStmt->fetch(PDO::FETCH_ASSOC);

        if (!$supplier) {
            setFlash('error', 'Supplier tidak ditemukan.');
            redirect('supplier.php');
        }

        // Proteksi supplier default sistem 'Lainnya'
        if (strcasecmp(trim($supplier['nama_supplier']), 'Lainnya') === 0) {
            setFlash('error', "Supplier default 'Lainnya' tidak boleh dihapus.");
            redirect('supplier.php');
        }

        // Cek integritas referensial (Foreign Key): Apakah supplier digunakan di transaksi pembelian?
        $relStmt = $pdo->prepare("SELECT COUNT(*) FROM pembelian WHERE id_supplier = ?");
        $relStmt->execute([$idSupplier]);
        $jumlahBeli = (int) $relStmt->fetchColumn();

        if ($jumlahBeli > 0) {
            setFlash('error', "Supplier '{$supplier['nama_supplier']}' tidak dapat dihapus karena tercatat pada {$jumlahBeli} riwayat transaksi pembelian.");
            redirect('supplier.php');
        }

        // Eksekusi hapus
        $delStmt = $pdo->prepare("DELETE FROM supplier WHERE id_supplier = ?");
        $delStmt->execute([$idSupplier]);

        setFlash('success', "Supplier '{$supplier['nama_supplier']}' berhasil dihapus.");
        redirect('supplier.php');
    }
}

// =========================================================================
// 2. QUERY DAFTAR SUPPLIER (MENDUKUNG PENCARIAN)
// =========================================================================
$searchQuery = cleanInput($_GET['q'] ?? '');

$sql = "
    SELECT 
        s.id_supplier,
        s.nama_supplier,
        s.nama_kontak,
        s.no_telepon,
        s.alamat,
        s.created_at,
        COUNT(p.id_pembelian) AS total_pembelian
    FROM supplier s
    LEFT JOIN pembelian p ON p.id_supplier = s.id_supplier
";

$params = [];
if ($searchQuery !== '') {
    $sql .= " WHERE s.nama_supplier LIKE ? OR s.nama_kontak LIKE ? OR s.no_telepon LIKE ? OR s.alamat LIKE ? ";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
}

$sql .= " GROUP BY s.id_supplier, s.nama_supplier, s.nama_kontak, s.no_telepon, s.alamat, s.created_at ORDER BY s.id_supplier ASC ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarSupplier = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeMenu = 'supplier';
$pageTitle = 'Master Supplier';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('supplier', '', 20) ?> Master Data Supplier</h1>
            <p>Kelola data toko grosir tempat kulakan stok casing, charger, kabel data, dan handphone.</p>
        </div>
        <button type="button" class="btn" onclick="openCreateModal()">
            <?= icon('plus', '', 14) ?> Tambah Supplier
        </button>
    </div>

    <!-- Filter & Pencarian -->
    <div class="filter-bar">
        <form action="supplier.php" method="GET" class="search-form">
            <input 
                type="text" 
                name="q" 
                class="search-input" 
                placeholder="Cari toko, kontak, atau no telepon..." 
                value="<?= e($searchQuery) ?>"
            >
            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('search', '', 13) ?> Cari</button>
            <?php if ($searchQuery !== ''): ?>
                <a href="supplier.php" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <span style="font-size: 13px; color: var(--text-secondary);">
            Total: <strong><?= count($daftarSupplier) ?></strong> supplier
        </span>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px; text-align: center;">No</th>
                    <th>Nama Supplier / Toko Grosir</th>
                    <th>Kontak PIC</th>
                    <th>No. Telepon / WA</th>
                    <th>Alamat Toko</th>
                    <th style="text-align: center; width: 120px;">Riwayat Beli</th>
                    <th style="text-align: center; width: 150px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarSupplier)): ?>
                    <tr>
                        <td colspan="7">
                            <div class="empty-state">
                                <div class="empty-state-icon"><?= icon('supplier', '', 36) ?></div>
                                <div class="empty-state-title">Tidak Ada Supplier Ditemukan</div>
                                <div class="empty-state-desc">
                                    <?= $searchQuery !== '' ? 'Tidak ada supplier yang cocok dengan kata kunci "' . e($searchQuery) . '".' : 'Belum ada data supplier yang terdaftar.' ?>
                                </div>
                                <button type="button" class="btn btn-sm" onclick="openCreateModal()"><?= icon('plus', '', 13) ?> Tambah Supplier Sekarang</button>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarSupplier as $idx => $row): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong><?= e($row['nama_supplier']) ?></strong>
                                <?php if (strcasecmp(trim($row['nama_supplier']), 'Lainnya') === 0): ?>
                                    <span class="badge-purple" style="font-size: 10.5px; margin-left: 4px;">Sistem Default</span>
                                <?php endif; ?>
                            </td>
                            <td style="color: var(--text-main);">
                                <?= $row['nama_kontak'] ? e($row['nama_kontak']) : '<span style="color:#b3a9c9;">-</span>' ?>
                            </td>
                            <td style="font-family: monospace; font-size: 13px;">
                                <?= $row['no_telepon'] ? e($row['no_telepon']) : '<span style="color:#b3a9c9;">-</span>' ?>
                            </td>
                            <td style="color: var(--text-secondary); font-size: 13px; max-width: 200px;">
                                <?= $row['alamat'] ? e($row['alamat']) : '<span style="color:#b3a9c9;">-</span>' ?>
                            </td>
                            <td style="text-align: center;">
                                <span class="badge-count">
                                    <?= (int) $row['total_pembelian'] ?> nota
                                </span>
                            </td>
                            <td style="text-align: center;">
                                <div class="action-btns" style="justify-content: center;">
                                    <button 
                                        type="button" 
                                        class="btn btn-secondary btn-sm"
                                        onclick="openEditModal(
                                            <?= (int) $row['id_supplier'] ?>, 
                                            '<?= e(addslashes($row['nama_supplier'])) ?>', 
                                            '<?= e(addslashes($row['nama_kontak'] ?? '')) ?>', 
                                            '<?= e(addslashes($row['no_telepon'] ?? '')) ?>', 
                                            '<?= e(addslashes($row['alamat'] ?? '')) ?>'
                                        )"
                                    >
                                        <?= icon('edit', '', 12) ?> Edit
                                    </button>
                                    <button 
                                        type="button" 
                                        class="btn btn-danger btn-sm"
                                        onclick="confirmDelete(
                                            <?= (int) $row['id_supplier'] ?>, 
                                            '<?= e(addslashes($row['nama_supplier'])) ?>', 
                                            <?= (int) $row['total_pembelian'] ?>
                                        )"
                                    >
                                        <?= icon('delete', '', 12) ?> Hapus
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
<!-- MODAL TAMBAH SUPPLIER                                                  -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalCreate">
    <div class="modal-dialog">
        <form action="supplier.php?action=create" method="POST">
            <?= csrfField() ?>
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('plus', '', 15) ?> Tambah Supplier Baru</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalCreate')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="create_nama" class="form-label">Nama Toko Grosir / Supplier <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="create_nama" 
                        name="nama_supplier" 
                        class="form-control" 
                        placeholder="Contoh: Grosir Aksesoris Jaya" 
                        required 
                        maxlength="150"
                    >
                </div>
                <div class="form-group">
                    <label for="create_kontak" class="form-label">Nama Kontak PIC (Opsional)</label>
                    <input 
                        type="text" 
                        id="create_kontak" 
                        name="nama_kontak" 
                        class="form-control" 
                        placeholder="Contoh: Koh Hendra" 
                        maxlength="100"
                    >
                </div>
                <div class="form-group">
                    <label for="create_telepon" class="form-label">Nomor Telepon / WhatsApp (Opsional)</label>
                    <input 
                        type="tel" 
                        id="create_telepon" 
                        name="no_telepon" 
                        class="form-control" 
                        placeholder="Contoh: 081234567890" 
                        maxlength="20"
                    >
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="create_alamat" class="form-label">Alamat / Lokasi Toko (Opsional)</label>
                    <textarea 
                        id="create_alamat" 
                        name="alamat" 
                        class="form-control" 
                        rows="3" 
                        placeholder="Contoh: Pasar Pagi Mangga Dua Lt. 2 Blok B No. 12"
                    ></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCreate')">Batal</button>
                <button type="submit" class="btn">Simpan Supplier</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL EDIT SUPPLIER                                                    -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalEdit">
    <div class="modal-dialog">
        <form action="supplier.php?action=update" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="edit_id" name="id_supplier" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('edit', '', 15) ?> Edit Supplier</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalEdit')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="edit_nama" class="form-label">Nama Toko Grosir / Supplier <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="edit_nama" 
                        name="nama_supplier" 
                        class="form-control" 
                        required 
                        maxlength="150"
                    >
                </div>
                <div class="form-group">
                    <label for="edit_kontak" class="form-label">Nama Kontak PIC (Opsional)</label>
                    <input 
                        type="text" 
                        id="edit_kontak" 
                        name="nama_kontak" 
                        class="form-control" 
                        maxlength="100"
                    >
                </div>
                <div class="form-group">
                    <label for="edit_telepon" class="form-label">Nomor Telepon / WhatsApp (Opsional)</label>
                    <input 
                        type="tel" 
                        id="edit_telepon" 
                        name="no_telepon" 
                        class="form-control" 
                        maxlength="20"
                    >
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="edit_alamat" class="form-label">Alamat / Lokasi Toko (Opsional)</label>
                    <textarea 
                        id="edit_alamat" 
                        name="alamat" 
                        class="form-control" 
                        rows="3"
                    ></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalEdit')">Batal</button>
                <button type="submit" class="btn">Perbarui Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL KONFIRMASI HAPUS                                                 -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalDelete">
    <div class="modal-dialog">
        <form action="supplier.php?action=delete" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="delete_id" name="id_supplier" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('delete', '', 15) ?> Konfirmasi Penghapusan Supplier</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalDelete')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14.5px; margin-bottom: 12px;">
                    Apakah Anda yakin ingin menghapus data supplier <strong id="delete_nama"></strong>?
                </p>
                <div id="delete_warning" style="display: none;" class="alert alert-warning">
                    <?= icon('alert', '', 18) ?>
                    <div id="delete_warning_text"></div>
                </div>
                <p style="font-size: 12.5px; color: var(--text-secondary);">
                    Tindakan ini tidak dapat dibatalkan jika data supplier dihapus.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalDelete')">Batal</button>
                <button type="submit" class="btn btn-danger" id="delete_btn_submit">Hapus Supplier</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('modalCreate').classList.add('active');
    document.getElementById('create_nama').focus();
}

function openEditModal(id, nama, kontak, telepon, alamat) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_nama').value = nama;
    document.getElementById('edit_kontak').value = kontak;
    document.getElementById('edit_telepon').value = telepon;
    document.getElementById('edit_alamat').value = alamat;
    document.getElementById('modalEdit').classList.add('active');
    document.getElementById('edit_nama').focus();
}

function confirmDelete(id, nama, totalPembelian) {
    document.getElementById('delete_id').value = id;
    document.getElementById('delete_nama').textContent = '"' + nama + '"';
    
    const warningBox = document.getElementById('delete_warning');
    const warningText = document.getElementById('delete_warning_text');
    const submitBtn = document.getElementById('delete_btn_submit');

    if (nama.toLowerCase() === 'lainnya') {
        warningText.textContent = "Supplier 'Lainnya' adalah supplier default sistem dan tidak boleh dihapus.";
        warningBox.style.display = 'flex';
        submitBtn.disabled = true;
        submitBtn.style.opacity = '0.5';
        submitBtn.style.cursor = 'not-allowed';
    } else if (totalPembelian > 0) {
        warningText.textContent = 'Supplier ini masih memiliki ' + totalPembelian + ' riwayat transaksi pembelian. Sesuai integritas basis data, penghapusan ditolak.';
        warningBox.style.display = 'flex';
        submitBtn.disabled = true;
        submitBtn.style.opacity = '0.5';
        submitBtn.style.cursor = 'not-allowed';
    } else {
        warningBox.style.display = 'none';
        submitBtn.disabled = false;
        submitBtn.style.opacity = '1';
        submitBtn.style.cursor = 'pointer';
    }

    document.getElementById('modalDelete').classList.add('active');
}

function closeModal(id) {
    document.getElementById(id).classList.remove('active');
}

window.addEventListener('click', function(e) {
    ['modalCreate', 'modalEdit', 'modalDelete'].forEach(function(modalId) {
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
