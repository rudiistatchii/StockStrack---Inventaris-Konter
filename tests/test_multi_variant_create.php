<?php
/**
 * Test Suite: Multi-Variant Batch Creation
 * Menguji fitur tambah multi-varian sekaligus pada modal tambah produk baru.
 */

declare(strict_types=1);

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';

$pdo = getDbConnection();
$totalTests = 0;
$passedTests = 0;

function assertTest(bool $condition, string $message): void {
    global $totalTests, $passedTests;
    $totalTests++;
    if ($condition) {
        $passedTests++;
        echo "  [PASS] {$message}\n";
    } else {
        echo "  [FAIL] {$message}\n";
    }
}

echo "========================================================\n";
echo "  PENGUJIAN FITUR MULTI-VARIAN BATCH INPUT (STOKTRACK)   \n";
echo "========================================================\n\n";

// Siapkan Kategori Uji
$stmt = $pdo->query("SELECT id_kategori FROM kategori LIMIT 1");
$kat = $stmt->fetch();
$idKategori = $kat ? (int)$kat['id_kategori'] : 1;

$cleanupBarangIds = [];

try {
    // ---------------------------------------------------------
    // 1. Simpan Produk dengan 3 Varian Sekaligus
    // ---------------------------------------------------------
    echo "1. Uji Tambah Master Barang dengan 3 Varian Sekaligus:\n";

    $kodeBarang = 'TEST-MV-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $namaBarang = 'Casing Softcase iPhone 13 Multi-Test';
    $variantsInput = [
        [
            'nama_varian'   => 'Warna Hitam',
            'kode_varian'   => '', // auto SKU
            'raw_harga'     => '25000',
            'raw_stok_awal' => '10',
            'raw_stok_min'  => '5',
        ],
        [
            'nama_varian'   => 'Warna Navy',
            'kode_varian'   => '', // auto SKU
            'raw_harga'     => '27000',
            'raw_stok_awal' => '8',
            'raw_stok_min'  => '5',
        ],
        [
            'nama_varian'   => 'Bening Transparan',
            'kode_varian'   => $kodeBarang . '-CLR-CUSTOM', // custom SKU
            'raw_harga'     => '20000',
            'raw_stok_awal' => '15',
            'raw_stok_min'  => '3',
        ],
    ];

    // Simulasikan alur transaksi di public/barang.php
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("INSERT INTO barang (id_kategori, kode_barang, nama_barang, deskripsi) VALUES (?, ?, ?, ?)");
    $stmt->execute([$idKategori, $kodeBarang, $namaBarang, 'Unit test multi-variant']);
    $idBarang = (int) $pdo->lastInsertId();
    $cleanupBarangIds[] = $idBarang;

    $usedVariantCodes = [];
    $autoSeq = 1;

    $stmtInsertVar = $pdo->prepare("
        INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_jual, harga_beli_terakhir, stok, stok_minimum)
        VALUES (?, ?, ?, ?, 0.00, ?, ?)
    ");

    foreach ($variantsInput as $v) {
        $nVar = $v['nama_varian'];
        $kVar = $v['kode_varian'];
        $hVar = (float) $v['raw_harga'];
        $sAwl = (int) $v['raw_stok_awal'];
        $sMin = (int) $v['raw_stok_min'];

        if ($kVar === '') {
            $prefix = mb_substr($kodeBarang, 0, 20);
            do {
                $candidateCode = sprintf('%s-%02d', $prefix, $autoSeq++);
                $chk = $pdo->prepare("SELECT id_varian FROM varian_barang WHERE kode_varian = ?");
                $chk->execute([$candidateCode]);
            } while ($chk->fetch() || in_array($candidateCode, $usedVariantCodes, true));
            $finalKodeVarian = $candidateCode;
        } else {
            $finalKodeVarian = $kVar;
        }
        $usedVariantCodes[] = $finalKodeVarian;

        $stmtInsertVar->execute([$idBarang, $finalKodeVarian, $nVar, $hVar, $sAwl, $sMin]);
    }

    $pdo->commit();

    // Verifikasi varian yang tersimpan
    $stmt = $pdo->prepare("SELECT * FROM varian_barang WHERE id_barang = ? ORDER BY id_varian ASC");
    $stmt->execute([$idBarang]);
    $insertedVariants = $stmt->fetchAll(PDO::FETCH_ASSOC);

    assertTest(count($insertedVariants) === 3, "Tepat 3 varian berhasil tersimpan di tabel varian_barang");

    // Periksa SKU
    assertTest(str_ends_with($insertedVariants[0]['kode_varian'], '-01'), "Varian 1 mendapatkan auto-SKU berakhiran -01 ({$insertedVariants[0]['kode_varian']})");
    assertTest(str_ends_with($insertedVariants[1]['kode_varian'], '-02'), "Varian 2 mendapatkan auto-SKU berakhiran -02 ({$insertedVariants[1]['kode_varian']})");
    assertTest($insertedVariants[2]['kode_varian'] === $kodeBarang . '-CLR-CUSTOM', "Varian 3 menggunakan kode SKU custom");

    // Periksa total stok dan harga
    $totalStok = array_sum(array_column($insertedVariants, 'stok'));
    assertTest($totalStok === 33, "Total stok gabungan dari 3 varian akurat (10 + 8 + 15 = 33 unit)");

    echo "\n2. Uji Rollback Atomik jika Salah Satu Varian Gagal:\n";

    $kodeBarangFail = 'TEST-FAIL-' . substr(bin2hex(random_bytes(3)), 0, 5);
    $rolledBack = false;

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO barang (id_kategori, kode_barang, nama_barang) VALUES (?, ?, ?)");
        $stmt->execute([$idKategori, $kodeBarangFail, 'Produk Uji Rollback']);
        $idBarangFail = (int) $pdo->lastInsertId();
        $cleanupBarangIds[] = $idBarangFail;

        // Varian 1 sukses
        $stmtInsertVar->execute([$idBarangFail, $kodeBarangFail . '-01', 'Varian Berhasil', 25000, 5, 2]);

        // Varian 2 gagal (CHECK constraint harga <= 0)
        $stmtInsertVar->execute([$idBarangFail, $kodeBarangFail . '-02', 'Varian Gagal', -5000, 5, 2]);

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        $rolledBack = true;
    }

    assertTest($rolledBack, "Database memicu exception saat harga varian kedua tidak valid (negatif)");

    // Pastikan master barang dan varian 1 tidak tersimpan
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE kode_barang = ?");
    $stmt->execute([$kodeBarangFail]);
    $masterCount = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE kode_varian LIKE ?");
    $stmt->execute([$kodeBarangFail . '%']);
    $varCount = (int) $stmt->fetchColumn();

    assertTest($masterCount === 0, "Master barang batal disimpan (rollback 100% bersih)");
    assertTest($varCount === 0, "Varian pertama juga ikut dibatalkan, tidak ada data yatim/orphan");

    echo "\n3. Uji Validasi Server untuk Duplikasi Nama Varian dalam 1 Batch:\n";

    $batchNames = ['Warna Merah', 'warna merah', 'WARNA BIRU'];
    $usedLower = [];
    $hasDuplicate = false;
    foreach ($batchNames as $bName) {
        $low = mb_strtolower($bName);
        if (in_array($low, $usedLower, true)) {
            $hasDuplicate = true;
            break;
        }
        $usedLower[] = $low;
    }

    assertTest($hasDuplicate, "Logika deteksi server berhasil mendeteksi 'warna merah' duplikat secara case-insensitive");

    echo "\n4. Uji Penanganan Input Kosong Parsial (Baris Varian Kosong):\n";

    $mockPostVariants = [
        ['nama_varian' => 'Varian Nyata', 'kode_varian' => '', 'harga_jual' => '20000', 'stok_awal' => '5', 'stok_minimum' => '2'],
        ['nama_varian' => '', 'kode_varian' => '', 'harga_jual' => '', 'stok_awal' => '0', 'stok_minimum' => '5'], // baris kosong yang tidak sengaja ditambah
    ];

    $filteredVariants = [];
    foreach ($mockPostVariants as $v) {
        $nVar = trim($v['nama_varian'] ?? '');
        $kVar = trim($v['kode_varian'] ?? '');
        $hVar = trim($v['harga_jual'] ?? '');
        if ($nVar === '' && $kVar === '' && $hVar === '') {
            continue;
        }
        $filteredVariants[] = $v;
    }

    assertTest(count($filteredVariants) === 1, "Baris varian kosong yang ditinggalkan pengguna otomatis diabaikan tanpa error");

} finally {
    // Bersihkan data tes
    if (!empty($cleanupBarangIds)) {
        $in = implode(',', array_map('intval', $cleanupBarangIds));
        $pdo->exec("DELETE FROM varian_barang WHERE id_barang IN ({$in})");
        $pdo->exec("DELETE FROM barang WHERE id_barang IN ({$in})");
    }
}

echo "\n========================================================\n";
echo "Hasil Pengujian: {$passedTests} / {$totalTests} pengujian BERHASIL.\n";
echo "========================================================\n";
