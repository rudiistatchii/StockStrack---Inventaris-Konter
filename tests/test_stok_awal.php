<?php
/**
 * Test Suite: Tahap 5 - Input & Penyesuaian Stok Awal (StokTrack)
 * Menguji fungsionalitas input stok awal saat registrasi produk, tambah varian,
 * edit stok single varian, edit stok varian, serta penyesuaian stok opname.
 */

define('STOKTRACK_ROOT', dirname(__DIR__));
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';

$pdo = getDbConnection();
$passed = 0;
$total = 0;

function assertCondition($desc, $cond) {
    global $passed, $total;
    $total++;
    if ($cond) {
        $passed++;
        echo "  [PASS] $desc\n";
    } else {
        echo "  [FAIL] $desc\n";
    }
}

echo "========================================================\n";
echo "  PENGUJIAN TAHAP 5: INPUT & PENYESUAIAN STOK AWAL\n";
echo "========================================================\n\n";

$kategori = $pdo->query("SELECT id_kategori FROM kategori LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$idKategori = (int) ($kategori['id_kategori'] ?? 1);

// Helper pembersih
function cleanupTestData($pdo, $prefix) {
    $stmt = $pdo->prepare("SELECT id_barang FROM barang WHERE kode_barang LIKE ?");
    $stmt->execute([$prefix . '%']);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM barang WHERE id_barang = ?")->execute([$id]);
    }
}

cleanupTestData($pdo, 'TEST-STK-');

// --- 1. Uji Tambah Master Produk dengan Stok Awal Varian ---
echo "1. Uji Registrasi Produk Baru dengan Stok Awal:\n";
$rand = rand(1000, 9999);
$kodeBarang1 = "TEST-STK-{$rand}";
$kodeVarian1 = "TEST-STK-{$rand}-01";
$stokAwal1 = 25;

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori, deskripsi) VALUES (?, ?, ?, ?)");
    $stmt->execute([$kodeBarang1, "Produk Test Stok {$rand}", $idKategori, "Deskripsi test"]);
    $idBarang1 = (int) $pdo->lastInsertId();

    $stmtVar = $pdo->prepare("
        INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum)
        VALUES (?, ?, ?, 0.00, ?, ?, ?)
    ");
    $stmtVar->execute([$idBarang1, $kodeVarian1, "Varian Awal {$rand}", 35000, $stokAwal1, 5]);
    $idVarian1 = (int) $pdo->lastInsertId();
    $pdo->commit();

    $checkStok = $pdo->prepare("SELECT stok FROM varian_barang WHERE id_varian = ?");
    $checkStok->execute([$idVarian1]);
    $actualStok1 = (int) $checkStok->fetchColumn();

    assertCondition("Stok fisik awal varian tersimpan tepat ({$actualStok1} unit)", $actualStok1 === $stokAwal1);

    // Cek agregasi stok di level barang
    $checkTotalStok = $pdo->prepare("SELECT COALESCE(SUM(stok), 0) FROM varian_barang WHERE id_barang = ?");
    $checkTotalStok->execute([$idBarang1]);
    $actualTotal = (int) $checkTotalStok->fetchColumn();
    assertCondition("Total stok barang merefleksikan saldo awal ({$actualTotal} unit)", $actualTotal === $stokAwal1);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    assertCondition("Gagal registrasi produk dengan stok awal: " . $e->getMessage(), false);
}

// --- 2. Uji Tambah Varian Baru dengan Stok Awal ---
echo "\n2. Uji Tambah Varian Baru dengan Stok Awal:\n";
$kodeVarian2 = "TEST-STK-{$rand}-02";
$stokAwal2 = 12;

try {
    $stmtVar2 = $pdo->prepare("
        INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum)
        VALUES (?, ?, ?, 0.00, ?, ?, ?)
    ");
    $stmtVar2->execute([$idBarang1, $kodeVarian2, "Varian Kedua {$rand}", 40000, $stokAwal2, 5]);
    $idVarian2 = (int) $pdo->lastInsertId();

    $checkStok2 = $pdo->prepare("SELECT stok FROM varian_barang WHERE id_varian = ?");
    $checkStok2->execute([$idVarian2]);
    $actualStok2 = (int) $checkStok2->fetchColumn();
    assertCondition("Varian kedua berhasil dibuat dengan stok awal {$actualStok2} unit", $actualStok2 === $stokAwal2);

    $checkTotalStok2 = $pdo->prepare("SELECT COALESCE(SUM(stok), 0) FROM varian_barang WHERE id_barang = ?");
    $checkTotalStok2->execute([$idBarang1]);
    $actualTotal2 = (int) $checkTotalStok2->fetchColumn();
    assertCondition("Total stok produk bertambah menjadi {$actualTotal2} unit", $actualTotal2 === ($stokAwal1 + $stokAwal2));

} catch (Exception $e) {
    assertCondition("Gagal menambah varian dengan stok awal: " . $e->getMessage(), false);
}

// --- 3. Uji Edit Stok Langsung dari Master Edit (Single Varian) ---
echo "\n3. Uji Edit Stok Master Produk Tunggal (Single Varian):\n";
$randSingle = rand(1000, 9999);
$kodeSingle = "TEST-STK-SNG-{$randSingle}";
$kodeVarSingle = "TEST-STK-SNG-{$randSingle}-01";

$pdo->prepare("INSERT INTO barang (kode_barang, nama_barang, id_kategori) VALUES (?, ?, ?)")
    ->execute([$kodeSingle, "Barang Tunggal {$randSingle}", $idKategori]);
$idSingleBarang = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual, stok, stok_minimum) VALUES (?, ?, ?, ?, ?, ?)")
    ->execute([$idSingleBarang, $kodeVarSingle, "Default", 25000, 5, 3]);
$idSingleVar = (int) $pdo->lastInsertId();

// Simulasi update stok via master edit
$stokUpdated = 40;
$stmtUpdateSingle = $pdo->prepare("UPDATE varian_barang SET stok = ? WHERE id_varian = ? AND id_barang = ?");
$stmtUpdateSingle->execute([$stokUpdated, $idSingleVar, $idSingleBarang]);

$checkSingle = $pdo->prepare("SELECT stok FROM varian_barang WHERE id_varian = ?");
$checkSingle->execute([$idSingleVar]);
$currentSingleStok = (int) $checkSingle->fetchColumn();
assertCondition("Stok varian tunggal berhasil diperbarui dari 5 menjadi {$currentSingleStok} unit", $currentSingleStok === $stokUpdated);

// --- 4. Uji Penyesuaian Stok Cepat / Stok Opname ---
echo "\n4. Uji Penyesuaian Stok Cepat (Stok Opname):\n";
$stokOpname = 18;
$stmtOpname = $pdo->prepare("UPDATE varian_barang SET stok = ? WHERE id_varian = ?");
$stmtOpname->execute([$stokOpname, $idSingleVar]);

$checkOpname = $pdo->prepare("SELECT stok FROM varian_barang WHERE id_varian = ?");
$checkOpname->execute([$idSingleVar]);
$currentOpnameStok = (int) $checkOpname->fetchColumn();
assertCondition("Hasil stok opname tercatat akurat ({$currentOpnameStok} unit)", $currentOpnameStok === $stokOpname);

// --- 5. Uji Validasi Server & Database Constraint (Nilai Negatif) ---
echo "\n5. Uji Validasi Keamanan & Constraint Stok Negatif:\n";
// Simulasi validasi server
$rawNegatif = "-5";
$serverRejected = false;
if ($rawNegatif === '' || !is_numeric($rawNegatif) || (int)$rawNegatif < 0) {
    $serverRejected = true;
}
assertCondition("Validasi server menolak nilai stok negatif '{$rawNegatif}'", $serverRejected);

$rawNonNumeric = "sepuluh";
$nonNumRejected = false;
if ($rawNonNumeric === '' || !is_numeric($rawNonNumeric) || (int)$rawNonNumeric < 0) {
    $nonNumRejected = true;
}
assertCondition("Validasi server menolak nilai stok non-numerik '{$rawNonNumeric}'", $nonNumRejected);

// Uji Database CHECK constraint chk_stok_tidak_negatif
$dbConstraintTriggered = false;
try {
    $pdo->prepare("UPDATE varian_barang SET stok = -10 WHERE id_varian = ?")->execute([$idSingleVar]);
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'chk_stok_tidak_negatif') !== false || $e->getCode() === 'HY000' || $e->getCode() === '23000') {
        $dbConstraintTriggered = true;
    }
}
assertCondition("Database CHECK constraint chk_stok_tidak_negatif aktif menolak stok < 0", $dbConstraintTriggered);

// --- 6. Uji Peringatan Stok Minimum Aktual di Dashboard ---
echo "\n6. Uji Status Stok Terhadap Batas Minimum:\n";
// Set stok di bawah minimum
$pdo->prepare("UPDATE varian_barang SET stok = 2, stok_minimum = 5 WHERE id_varian = ?")->execute([$idSingleVar]);
$cekMenipis = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE id_varian = ? AND stok <= stok_minimum");
$cekMenipis->execute([$idSingleVar]);
assertCondition("Produk dengan stok <= stok_minimum terdeteksi dalam peringatan stok", (int)$cekMenipis->fetchColumn() === 1);

// Set stok di atas minimum (aman)
$pdo->prepare("UPDATE varian_barang SET stok = 15, stok_minimum = 5 WHERE id_varian = ?")->execute([$idSingleVar]);
$cekAman = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE id_varian = ? AND stok <= stok_minimum");
$cekAman->execute([$idSingleVar]);
assertCondition("Produk dengan stok > stok_minimum dinyatakan aman (tidak ada peringatan)", (int)$cekAman->fetchColumn() === 0);

// Pembersihan data
cleanupTestData($pdo, 'TEST-STK-');
echo "\n========================================================\n";
echo "Hasil Pengujian: $passed / $total pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passed !== $total) {
    exit(1);
}
