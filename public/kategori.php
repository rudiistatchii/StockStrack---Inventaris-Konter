<?php
/**
 * Modul Master Data: Kategori Barang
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
        redirect('kategori.php');
    }

    // A. TAMBAH KATEGORI BARU
    if ($action === 'create') {
        $namaKategori = cleanInput($_POST['nama_kategori'] ?? '');
        $deskripsi    = cleanInput($_POST['deskripsi'] ?? '');

        if ($namaKategori === '') {
            setFlash('error', 'Nama kategori wajib diisi.');
            redirect('kategori.php');
        }

        if (mb_strlen($namaKategori) > 100) {
            setFlash('error', 'Nama kategori maksimal 100 karakter.');
            redirect('kategori.php');
        }

        // Cek duplikasi nama kategori (case-insensitive)
        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE LOWER(nama_kategori) = LOWER(?)");
        $checkStmt->execute([$namaKategori]);
        if ((int) $checkStmt->fetchColumn() > 0) {
            setFlash('error', "Kategori '{$namaKategori}' sudah terdaftar. Gunakan nama lain.");
            redirect('kategori.php');
        }

        // Simpan ke database dengan Prepared Statement
        $stmt = $pdo->prepare("INSERT INTO kategori (nama_kategori, deskripsi) VALUES (?, ?)");
        $stmt->execute([$namaKategori, $deskripsi !== '' ? $deskripsi : null]);

        setFlash('success', "Kategori '{$namaKategori}' berhasil ditambahkan.");
        redirect('kategori.php');
    }

    // B. EDIT KATEGORI
    if ($action === 'update') {
        $idKategori   = (int) ($_POST['id_kategori'] ?? 0);
        $namaKategori = cleanInput($_POST['nama_kategori'] ?? '');
        $deskripsi    = cleanInput($_POST['deskripsi'] ?? '');

        if ($idKategori <= 0 || $namaKategori === '') {
            setFlash('error', 'Data kategori tidak valid atau nama kosong.');
            redirect('kategori.php');
        }

        if (mb_strlen($namaKategori) > 100) {
            setFlash('error', 'Nama kategori maksimal 100 karakter.');
            redirect('kategori.php');
        }

        // Cek duplikasi dengan ID lain
        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE LOWER(nama_kategori) = LOWER(?) AND id_kategori != ?");
        $checkStmt->execute([$namaKategori, $idKategori]);
        if ((int) $checkStmt->fetchColumn() > 0) {
            setFlash('error', "Nama kategori '{$namaKategori}' sudah digunakan oleh kategori lain.");
            redirect('kategori.php');
        }

        // Update database
        $stmt = $pdo->prepare("UPDATE kategori SET nama_kategori = ?, deskripsi = ? WHERE id_kategori = ?");
        $stmt->execute([$namaKategori, $deskripsi !== '' ? $deskripsi : null, $idKategori]);

        setFlash('success', "Kategori '{$namaKategori}' berhasil diperbarui.");
        redirect('kategori.php');
    }

    // C. HAPUS KATEGORI
    if ($action === 'delete') {
        $idKategori = (int) ($_POST['id_kategori'] ?? 0);

        if ($idKategori <= 0) {
            setFlash('error', 'ID kategori tidak valid.');
            redirect('kategori.php');
        }

        // Ambil data kategori
        $getStmt = $pdo->prepare("SELECT nama_kategori FROM kategori WHERE id_kategori = ?");
        $getStmt->execute([$idKategori]);
        $kategori = $getStmt->fetch(PDO::FETCH_ASSOC);

        if (!$kategori) {
            setFlash('error', 'Kategori tidak ditemukan.');
            redirect('kategori.php');
        }

        // Cek integritas referensial (Foreign Key): Apakah kategori memiliki barang terkait?
        $relStmt = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE id_kategori = ?");
        $relStmt->execute([$idKategori]);
        $jumlahBarang = (int) $relStmt->fetchColumn();

        if ($jumlahBarang > 0) {
            setFlash('error', "Kategori '{$kategori['nama_kategori']}' tidak dapat dihapus karena masih digunakan oleh {$jumlahBarang} data barang.");
            redirect('kategori.php');
        }

        // Eksekusi penghapusan
        $delStmt = $pdo->prepare("DELETE FROM kategori WHERE id_kategori = ?");
        $delStmt->execute([$idKategori]);

        setFlash('success', "Kategori '{$kategori['nama_kategori']}' berhasil dihapus.");
        redirect('kategori.php');
    }
}

// =========================================================================
// 2. QUERY DAFTAR KATEGORI (MENDUKUNG PENCARIAN)
// =========================================================================
$searchQuery = cleanInput($_GET['q'] ?? '');

$sql = "
    SELECT 
        k.id_kategori,
        k.nama_kategori,
        k.deskripsi,
        k.created_at,
        COUNT(b.id_barang) AS total_barang
    FROM kategori k
    LEFT JOIN barang b ON b.id_kategori = k.id_kategori
";

$params = [];
if ($searchQuery !== '') {
    $sql .= " WHERE k.nama_kategori LIKE ? OR k.deskripsi LIKE ? ";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
}

$sql .= " GROUP BY k.id_kategori, k.nama_kategori, k.deskripsi, k.created_at ORDER BY k.id_kategori ASC ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarKategori = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeMenu = 'kategori';
$pageTitle = 'Master Kategori';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('kategori', '', 20) ?> Master Data Kategori</h1>
            <p>Kelola kelompok barang seperti Casing, Charger, Kabel Data, dan Handphone.</p>
        </div>
        <button type="button" class="btn" onclick="openCreateModal()">
            <?= icon('plus', '', 14) ?> Tambah Kategori
        </button>
    </div>

    <!-- Filter & Pencarian -->
    <div class="filter-bar">
        <form action="kategori.php" method="GET" class="search-form">
            <input 
                type="text" 
                name="q" 
                class="search-input" 
                placeholder="Cari nama kategori / deskripsi..." 
                value="<?= e($searchQuery) ?>"
            >
            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('search', '', 13) ?> Cari</button>
            <?php if ($searchQuery !== ''): ?>
                <a href="kategori.php" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <span style="font-size: 13px; color: var(--text-secondary);">
            Total: <strong><?= count($daftarKategori) ?></strong> kategori
        </span>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 50px; text-align: center;">No</th>
                    <th>Nama Kategori</th>
                    <th>Deskripsi</th>
                    <th style="text-align: center; width: 140px;">Jumlah Produk</th>
                    <th style="width: 150px;">Tanggal Dibuat</th>
                    <th style="text-align: center; width: 150px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarKategori)): ?>
                    <tr>
                        <td colspan="6">
                            <div class="empty-state">
                                <div class="empty-state-icon"><?= icon('kategori', '', 36) ?></div>
                                <div class="empty-state-title">Tidak Ada Kategori Ditemukan</div>
                                <div class="empty-state-desc">
                                    <?= $searchQuery !== '' ? 'Tidak ada kategori yang cocok dengan kata kunci "' . e($searchQuery) . '".' : 'Belum ada data kategori yang terdaftar.' ?>
                                </div>
                                <button type="button" class="btn btn-sm" onclick="openCreateModal()"><?= icon('plus', '', 13) ?> Tambah Kategori Sekarang</button>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarKategori as $idx => $row): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong><?= e($row['nama_kategori']) ?></strong>
                            </td>
                            <td style="color: var(--text-secondary); font-size: 13px;">
                                <?= $row['deskripsi'] ? e($row['deskripsi']) : '<span style="color:#b3a9c9; font-style:italic;">(Tidak ada deskripsi)</span>' ?>
                            </td>
                            <td style="text-align: center;">
                                <span class="badge-count">
                                    <?= (int) $row['total_barang'] ?> produk
                                </span>
                            </td>
                            <td style="color: var(--text-secondary); font-size: 12.5px;">
                                <?= formatTanggal($row['created_at']) ?>
                            </td>
                            <td style="text-align: center;">
                                <div class="action-btns" style="justify-content: center;">
                                    <button 
                                        type="button" 
                                        class="btn btn-secondary btn-sm"
                                        onclick="openEditModal(<?= (int) $row['id_kategori'] ?>, '<?= e(addslashes($row['nama_kategori'])) ?>', '<?= e(addslashes($row['deskripsi'] ?? '')) ?>')"
                                    >
                                        <?= icon('edit', '', 12) ?> Edit
                                    </button>
                                    <button 
                                        type="button" 
                                        class="btn btn-danger btn-sm"
                                        onclick="confirmDelete(<?= (int) $row['id_kategori'] ?>, '<?= e(addslashes($row['nama_kategori'])) ?>', <?= (int) $row['total_barang'] ?>)"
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
<!-- MODAL TAMBAH KATEGORI                                                  -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalCreate">
    <div class="modal-dialog">
        <form action="kategori.php?action=create" method="POST">
            <?= csrfField() ?>
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('plus', '', 15) ?> Tambah Kategori Baru</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalCreate')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="create_nama" class="form-label">Nama Kategori <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="create_nama" 
                        name="nama_kategori" 
                        class="form-control" 
                        placeholder="Contoh: Tempered Glass" 
                        required 
                        maxlength="100"
                    >
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="create_deskripsi" class="form-label">Deskripsi (Opsional)</label>
                    <textarea 
                        id="create_deskripsi" 
                        name="deskripsi" 
                        class="form-control" 
                        rows="3" 
                        placeholder="Penjelasan singkat kelompok barang..."
                    ></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCreate')">Batal</button>
                <button type="submit" class="btn">Simpan Kategori</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL EDIT KATEGORI                                                    -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalEdit">
    <div class="modal-dialog">
        <form action="kategori.php?action=update" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="edit_id" name="id_kategori" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('edit', '', 15) ?> Edit Kategori</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalEdit')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="edit_nama" class="form-label">Nama Kategori <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="edit_nama" 
                        name="nama_kategori" 
                        class="form-control" 
                        required 
                        maxlength="100"
                    >
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="edit_deskripsi" class="form-label">Deskripsi (Opsional)</label>
                    <textarea 
                        id="edit_deskripsi" 
                        name="deskripsi" 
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
        <form action="kategori.php?action=delete" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="delete_id" name="id_kategori" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('delete', '', 15) ?> Konfirmasi Penghapusan Kategori</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalDelete')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14.5px; margin-bottom: 12px;">
                    Apakah Anda yakin ingin menghapus kategori <strong id="delete_nama"></strong>?
                </p>
                <div id="delete_warning" style="display: none;" class="alert alert-warning">
                    <?= icon('alert', '', 18) ?>
                    <div id="delete_warning_text"></div>
                </div>
                <p style="font-size: 12.5px; color: var(--text-secondary);">
                    Tindakan ini tidak dapat dibatalkan jika kategori dihapus dari basis data.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalDelete')">Batal</button>
                <button type="submit" class="btn btn-danger" id="delete_btn_submit">Hapus Kategori</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('modalCreate').classList.add('active');
    document.getElementById('create_nama').focus();
}

function openEditModal(id, nama, deskripsi) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_nama').value = nama;
    document.getElementById('edit_deskripsi').value = deskripsi;
    document.getElementById('modalEdit').classList.add('active');
    document.getElementById('edit_nama').focus();
}

function confirmDelete(id, nama, totalBarang) {
    document.getElementById('delete_id').value = id;
    document.getElementById('delete_nama').textContent = '"' + nama + '"';
    
    const warningBox = document.getElementById('delete_warning');
    const warningText = document.getElementById('delete_warning_text');
    const submitBtn = document.getElementById('delete_btn_submit');

    if (totalBarang > 0) {
        warningText.textContent = 'Kategori ini masih memiliki ' + totalBarang + ' data barang terkait. Penghapusan ditolak demi integritas data relasi.';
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
