<?php
/**
 * Modul Master Data: Data Barang & Relasi Varian
 * StokTrack - Sistem Manajemen Inventaris Konter HP & Aksesoris
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/helpers/stock_log.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

// Wajib login
requireAuth('login.php');

$currentUser = getCurrentUser();
$isUserAdmin = function_exists('isAdmin') && isAdmin();
$callerUserId = (int) ($currentUser['id_pengguna'] ?? 1);
$pdo = getDbConnection();
$action = $_GET['action'] ?? '';

/**
 * Bangkitkan kode barang otomatis berdasarkan prefix kategori (misal: CSG-0001)
 */
function generateKodeBarangAuto(PDO $pdo, int $idKategori): string
{
    $stmtKat = $pdo->prepare("SELECT nama_kategori FROM kategori WHERE id_kategori = ?");
    $stmtKat->execute([$idKategori]);
    $namaKat = strtoupper(trim((string) $stmtKat->fetchColumn()));

    $prefixMap = [
        'CASING'     => 'CSG',
        'CHARGER'    => 'CHR',
        'KABEL DATA' => 'KBL',
        'HANDPHONE'  => 'HP',
        'AKSESORIS'  => 'AKS',
    ];

    if (isset($prefixMap[$namaKat])) {
        $prefix = $prefixMap[$namaKat];
    } else {
        $cleanLetters = preg_replace('/[^A-Z]/', '', $namaKat);
        $prefix = $cleanLetters !== '' ? substr($cleanLetters, 0, 3) : 'BRG';
    }

    $stmtLast = $pdo->prepare("SELECT kode_barang FROM barang WHERE kode_barang LIKE ? ORDER BY id_barang DESC LIMIT 1");
    $stmtLast->execute([$prefix . '-%']);
    $lastCode = $stmtLast->fetchColumn();

    $nextSeq = 1;
    if ($lastCode && preg_match('/-(\d+)$/', (string) $lastCode, $m)) {
        $nextSeq = (int) $m[1] + 1;
    }

    do {
        $candidate = sprintf('%s-%04d', $prefix, $nextSeq);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE kode_barang = ?");
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
        $nextSeq++;
    } while ($nextSeq < 99999);

    return $prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

/**
 * Bangkitkan kode varian otomatis dari kode barang induk (misal: CSG-0001-01)
 */
function generateKodeVarianAuto(PDO $pdo, string $kodeBarang, array $excludeCodes = []): string
{
    $seq = 1;
    while ($seq <= 999) {
        $suffix = sprintf('-%02d', $seq);
        $maxPrefixLen = 30 - strlen($suffix);
        $candidate = mb_substr($kodeBarang, 0, $maxPrefixLen) . $suffix;
        $seq++;

        if (in_array($candidate, $excludeCodes, true)) {
            continue;
        }
        $chk = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE kode_varian = ?");
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }
    return mb_substr($kodeBarang, 0, 22) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

// =========================================================================
// 1. PROSES FORM (POST: CREATE, UPDATE, DELETE BARANG & VARIAN)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Batasi mutasi master data hanya untuk Admin / Pemilik Toko (Kasir read-only)
    if (!$isUserAdmin) {
        setFlash('error', 'Akses ditolak: Role Kasir hanya diperbolehkan melihat data stok dan tidak berhak mengubah master barang atau harga.');
        redirect('barang.php');
    }

    // Validasi Keamanan Token CSRF
    $token = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan coba lagi.');
        redirect('barang.php');
    }

    // Pastikan tabel log mutasi stok siap sebelum mulai transaksi
    ensureStockLogTable($pdo);

    // A. TAMBAH BARANG BARU (DENGAN OPSIONAL VARIAN PERTAMA)
    if ($action === 'create') {
        // --- 1. Ekstraksi & Sanitasi Input ---
        $kodeBarang   = strtoupper(cleanInput($_POST['kode_barang'] ?? ''));
        $namaBarang   = cleanInput($_POST['nama_barang'] ?? '');
        $idKategori   = (int) ($_POST['id_kategori'] ?? 0);
        $deskripsi    = cleanInput($_POST['deskripsi'] ?? '');

        // Input varian opsional
        $namaVarian   = cleanInput($_POST['nama_varian'] ?? '');
        $kodeVarian   = strtoupper(cleanInput($_POST['kode_varian'] ?? ''));
        $rawHargaJual = cleanInput($_POST['harga_jual'] ?? '');
        $rawStokMin   = cleanInput($_POST['stok_minimum'] ?? '5');
        $rawStokAwal  = cleanInput($_POST['stok_awal'] ?? '0');

        // --- 2. Validasi Server-Side: Data Master Barang ---
        if ($namaBarang === '') {
            setFlash('error', 'Nama produk wajib diisi.');
            redirect('barang.php');
        }

        if ($idKategori <= 0) {
            setFlash('error', 'Kategori produk wajib dipilih.');
            redirect('barang.php');
        }

        // Cek validitas kategori di database (Integritas Relasi FK)
        $checkKat = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE id_kategori = ?");
        $checkKat->execute([$idKategori]);
        if ((int) $checkKat->fetchColumn() === 0) {
            setFlash('error', 'Kategori yang dipilih tidak valid atau tidak terdaftar.');
            redirect('barang.php');
        }

        // Auto-generate kode barang jika dikosongkan
        if ($kodeBarang === '') {
            $kodeBarang = generateKodeBarangAuto($pdo, $idKategori);
        } else {
            if (mb_strlen($kodeBarang) > 30) {
                setFlash('error', 'Kode barang maksimal 30 karakter.');
                redirect('barang.php');
            }

            if (!preg_match('/^[A-Z0-9\-_]+$/', $kodeBarang)) {
                setFlash('error', 'Kode barang hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).');
                redirect('barang.php');
            }

            // Cek duplikasi kode_barang (Constraint UNIQUE uq_kode_barang)
            $checkKode = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE kode_barang = ?");
            $checkKode->execute([$kodeBarang]);
            if ((int) $checkKode->fetchColumn() > 0) {
                setFlash('error', "Kode barang '{$kodeBarang}' sudah terdaftar. Gunakan kode barang lain.");
                redirect('barang.php');
            }
        }

        if (mb_strlen($namaBarang) > 150) {
            setFlash('error', 'Nama produk maksimal 150 karakter.');
            redirect('barang.php');
        }

        // --- 3. Ekstraksi & Validasi Varian (Mendukung Single Legacy & Multi-Baris Dinamis) ---
        $variantsInput = [];

        // Jika dikirim via array dinamis 'variants'
        if (isset($_POST['variants']) && is_array($_POST['variants'])) {
            foreach ($_POST['variants'] as $v) {
                $nVar = cleanInput($v['nama_varian'] ?? '');
                $kVar = strtoupper(cleanInput($v['kode_varian'] ?? ''));
                $hVar = cleanInput($v['harga_jual'] ?? '');
                $sAwl = cleanInput($v['stok_awal'] ?? '0');
                $sMin = cleanInput($v['stok_minimum'] ?? '5');

                // Lewati baris yang benar-benar kosong
                if ($nVar === '' && $kVar === '' && $hVar === '') {
                    continue;
                }

                $variantsInput[] = [
                    'nama_varian'   => $nVar,
                    'kode_varian'   => $kVar,
                    'raw_harga'     => $hVar,
                    'raw_stok_awal' => $sAwl,
                    'raw_stok_min'  => $sMin,
                ];
            }
        }

        // Backward compatibility: jika dikirim sebagai single form fields
        if (empty($variantsInput) && ($namaVarian !== '' || $kodeVarian !== '' || $rawHargaJual !== '')) {
            $variantsInput[] = [
                'nama_varian'   => $namaVarian,
                'kode_varian'   => $kodeVarian,
                'raw_harga'     => $rawHargaJual,
                'raw_stok_awal' => $rawStokAwal,
                'raw_stok_min'  => $rawStokMin,
            ];
        }

        $processedVariants = [];
        $usedVariantNames = [];
        $usedVariantCodes = [];
        $autoSeq = 1;

        if (!empty($variantsInput)) {
            foreach ($variantsInput as $idx => $v) {
                $nVar = $v['nama_varian'];
                $kVar = $v['kode_varian'];
                $hVar = $v['raw_harga'];
                $sAwl = $v['raw_stok_awal'];
                $sMin = $v['raw_stok_min'];

                // 1. Validasi Nama Varian
                if ($nVar === '') {
                    setFlash('error', "Nama varian pada baris #" . ($idx + 1) . " wajib diisi.");
                    redirect('barang.php');
                }

                if (mb_strlen($nVar) > 100) {
                    setFlash('error', "Nama varian '{$nVar}' maksimal 100 karakter.");
                    redirect('barang.php');
                }

                $lowerName = mb_strtolower($nVar);
                if (in_array($lowerName, $usedVariantNames, true)) {
                    setFlash('error', "Nama varian '{$nVar}' tidak boleh duplikat pada produk yang sama.");
                    redirect('barang.php');
                }
                $usedVariantNames[] = $lowerName;

                // 2. Validasi Harga Jual
                if ($hVar === '' || !is_numeric($hVar) || (float) $hVar <= 0) {
                    setFlash('error', "Harga jual untuk varian '{$nVar}' wajib berupa angka numerik positif (lebih besar dari 0).");
                    redirect('barang.php');
                }
                $hargaJual = (float) $hVar;

                // 3. Validasi Batas Stok Minimum
                if ($sMin === '' || !is_numeric($sMin) || (int) $sMin < 0) {
                    setFlash('error', "Batas peringatan stok minimum untuk varian '{$nVar}' tidak boleh bernilai negatif.");
                    redirect('barang.php');
                }
                $stokMin = (int) $sMin;

                // 4. Validasi Stok Awal
                if ($sAwl === '' || !is_numeric($sAwl) || (int) $sAwl < 0) {
                    setFlash('error', "Stok fisik awal untuk varian '{$nVar}' tidak boleh bernilai negatif.");
                    redirect('barang.php');
                }
                $stokAwal = (int) $sAwl;

                // 5. Penentuan & Validasi Kode SKU Varian
                if ($kVar === '') {
                    // Auto generate
                    $foundValidCode = false;
                    while (!$foundValidCode && $autoSeq <= 99) {
                        $suffix = sprintf('-%02d', $autoSeq);
                        $maxPrefixLen = 30 - strlen($suffix);
                        $prefix = mb_substr($kodeBarang, 0, $maxPrefixLen);
                        $candidateKode = $prefix . $suffix;
                        $autoSeq++;

                        // Pastikan tidak bentrok dengan batch yang sama
                        if (in_array($candidateKode, $usedVariantCodes, true)) {
                            continue;
                        }

                        // Pastikan tidak bentrok dengan database
                        $chkVar = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE kode_varian = ?");
                        $chkVar->execute([$candidateKode]);
                        if ((int) $chkVar->fetchColumn() === 0) {
                            $kVar = $candidateKode;
                            $foundValidCode = true;
                        }
                    }

                    if (!$foundValidCode) {
                        setFlash('error', "Gagal menghasilkan kode varian otomatis untuk '{$nVar}'. Silakan isi kode SKU secara manual.");
                        redirect('barang.php');
                    }
                } else {
                    if (mb_strlen($kVar) > 30) {
                        setFlash('error', "Kode varian '{$kVar}' maksimal 30 karakter.");
                        redirect('barang.php');
                    }
                    if (!preg_match('/^[A-Z0-9\-_]+$/', $kVar)) {
                        setFlash('error', "Kode varian '{$kVar}' hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).");
                        redirect('barang.php');
                    }

                    // Cek duplikasi di batch yang sama
                    if (in_array($kVar, $usedVariantCodes, true)) {
                        setFlash('error', "Kode varian '{$kVar}' duplikat di dalam daftar yang diinput.");
                        redirect('barang.php');
                    }

                    // Cek duplikasi di seluruh database
                    $checkVarianKode = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE kode_varian = ?");
                    $checkVarianKode->execute([$kVar]);
                    if ((int) $checkVarianKode->fetchColumn() > 0) {
                        setFlash('error', "Kode varian '{$kVar}' sudah terdaftar dalam sistem. Gunakan kode varian lain.");
                        redirect('barang.php');
                    }
                }

                $usedVariantCodes[] = $kVar;

                $processedVariants[] = [
                    'kode_varian'  => $kVar,
                    'nama_varian'  => $nVar,
                    'harga_jual'   => $hargaJual,
                    'stok_awal'    => $stokAwal,
                    'stok_minimum' => $stokMin,
                ];
            }
        }

        // --- 4. Eksekusi Database Transaksional (Atomic Transaction) ---
        try {
            $pdo->beginTransaction();

            // 1. Simpan Master Barang
            $stmt = $pdo->prepare("
                INSERT INTO barang (kode_barang, nama_barang, id_kategori, deskripsi) 
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([
                $kodeBarang,
                $namaBarang,
                $idKategori,
                $deskripsi !== '' ? $deskripsi : null
            ]);
            $idBarang = (int) $pdo->lastInsertId();

            // 2. Simpan Varian-Varian jika ada
            if (!empty($processedVariants)) {
                $stmtVar = $pdo->prepare("
                    INSERT INTO varian_barang (
                        id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum
                    ) VALUES (
                        ?, ?, ?, 0.00, ?, ?, ?
                    )
                ");

                foreach ($processedVariants as $pv) {
                    $stmtVar->execute([
                        $idBarang,
                        $pv['kode_varian'],
                        $pv['nama_varian'],
                        $pv['harga_jual'],
                        $pv['stok_awal'],
                        $pv['stok_minimum']
                    ]);
                    $newVarId = (int) $pdo->lastInsertId();
                    if ($pv['stok_awal'] > 0) {
                        recordStockLog(
                            $pdo,
                            $newVarId,
                            $callerUserId,
                            $pv['kode_varian'],
                            $namaBarang . ' - ' . $pv['nama_varian'],
                            'stok_awal',
                            0,
                            $pv['stok_awal'],
                            $kodeBarang,
                            'Input stok awal saat pembuatan produk'
                        );
                    }
                }
            }

            $pdo->commit();

            $totalVarCount = count($processedVariants);
            if ($totalVarCount === 1) {
                $msgSuccess = "Barang '{$namaBarang}' ({$kodeBarang}) berhasil ditambahkan dengan varian awal '{$processedVariants[0]['nama_varian']}'.";
            } elseif ($totalVarCount > 1) {
                $msgSuccess = "Barang '{$namaBarang}' ({$kodeBarang}) berhasil ditambahkan beserta {$totalVarCount} varian.";
            } else {
                $msgSuccess = "Barang '{$namaBarang}' ({$kodeBarang}) berhasil ditambahkan.";
            }
            setFlash('success', $msgSuccess);
            redirect('barang.php');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("[BARANG_CREATE_ERROR] " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine());

            if ($e instanceof PDOException && $e->getCode() === '23000') {
                if (stripos($e->getMessage(), 'uq_kode_barang') !== false || stripos($e->getMessage(), 'kode_barang') !== false) {
                    setFlash('error', "Kode barang '{$kodeBarang}' sudah terdaftar dalam sistem.");
                } elseif (stripos($e->getMessage(), 'uq_kode_varian') !== false || stripos($e->getMessage(), 'kode_varian') !== false) {
                    setFlash('error', "Kode varian '{$kodeVarian}' sudah terdaftar dalam sistem.");
                } elseif (stripos($e->getMessage(), 'fk_barang_kategori') !== false) {
                    setFlash('error', 'Kategori yang dipilih tidak valid.');
                } else {
                    setFlash('error', 'Gagal menambahkan barang karena konflik data unik.');
                }
            } else {
                setFlash('error', 'Terjadi kesalahan sistem saat menyimpan data barang. Silakan coba beberapa saat lagi.');
            }

            redirect('barang.php');
        }
    }

    // B. EDIT BARANG (INFORMASI UMUM & OPSIONAL HARGA VARIAN TUNGGAL)
    if ($action === 'update') {
        $idBarang       = (int) ($_POST['id_barang'] ?? 0);
        $kodeBarang     = strtoupper(cleanInput($_POST['kode_barang'] ?? ''));
        $namaBarang     = cleanInput($_POST['nama_barang'] ?? '');
        $idKategori     = (int) ($_POST['id_kategori'] ?? 0);
        $deskripsi      = cleanInput($_POST['deskripsi'] ?? '');
        $singleVarianId = (int) ($_POST['single_varian_id'] ?? 0);
        $rawHargaJual   = cleanInput($_POST['harga_jual'] ?? '');

        if ($idBarang <= 0 || $kodeBarang === '' || $namaBarang === '' || $idKategori <= 0) {
            setFlash('error', 'Data barang tidak lengkap atau tidak valid.');
            redirect('barang.php');
        }

        if (mb_strlen($kodeBarang) > 30) {
            setFlash('error', 'Kode barang maksimal 30 karakter.');
            redirect('barang.php');
        }

        if (!preg_match('/^[A-Z0-9\-_]+$/', $kodeBarang)) {
            setFlash('error', 'Kode barang hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).');
            redirect('barang.php');
        }

        if (mb_strlen($namaBarang) > 150) {
            setFlash('error', 'Nama produk maksimal 150 karakter.');
            redirect('barang.php');
        }

        // Cek kategori
        $checkKat = $pdo->prepare("SELECT COUNT(*) FROM kategori WHERE id_kategori = ?");
        $checkKat->execute([$idKategori]);
        if ((int) $checkKat->fetchColumn() === 0) {
            setFlash('error', 'Kategori yang dipilih tidak valid.');
            redirect('barang.php');
        }

        // Cek duplikasi kode_barang pada ID lain
        $checkKode = $pdo->prepare("SELECT COUNT(*) FROM barang WHERE kode_barang = ? AND id_barang != ?");
        $checkKode->execute([$kodeBarang, $idBarang]);
        if ((int) $checkKode->fetchColumn() > 0) {
            setFlash('error', "Kode barang '{$kodeBarang}' sudah digunakan oleh produk lain.");
            redirect('barang.php');
        }

        // Validasi harga & stok varian tunggal jika ada
        $updateSingleVarian = false;
        $hargaJualSingle = 0.0;
        $updateStokSingle = false;
        $stokSingle = 0;

        if ($singleVarianId > 0) {
            if ($rawHargaJual !== '') {
                if (!is_numeric($rawHargaJual) || (float) $rawHargaJual <= 0) {
                    setFlash('error', 'Harga jual harus berupa angka numerik positif (lebih besar dari 0).');
                    redirect('barang.php');
                }
                $hargaJualSingle = (float) $rawHargaJual;
                $updateSingleVarian = true;
            }

            $rawStok = cleanInput($_POST['stok'] ?? '');
            if ($rawStok !== '') {
                if (!is_numeric($rawStok) || (int) $rawStok < 0) {
                    setFlash('error', 'Jumlah stok fisik tidak boleh bernilai negatif.');
                    redirect('barang.php');
                }
                $stokSingle = (int) $rawStok;
                $updateStokSingle = true;
            }
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE barang 
                SET kode_barang = ?, nama_barang = ?, id_kategori = ?, deskripsi = ? 
                WHERE id_barang = ?
            ");
            $stmt->execute([
                $kodeBarang,
                $namaBarang,
                $idKategori,
                $deskripsi !== '' ? $deskripsi : null,
                $idBarang
            ]);

            if ($updateStokSingle) {
                $stmtOldStok = $pdo->prepare("SELECT kode_varian, nama_varian, stok FROM varian_barang WHERE id_varian = ? AND id_barang = ?");
                $stmtOldStok->execute([$singleVarianId, $idBarang]);
                $oldVarRow = $stmtOldStok->fetch(PDO::FETCH_ASSOC);
            }

            if ($updateSingleVarian && $updateStokSingle) {
                $stmtVarSingle = $pdo->prepare("
                    UPDATE varian_barang 
                    SET harga_jual = ?, stok = ? 
                    WHERE id_varian = ? AND id_barang = ?
                ");
                $stmtVarSingle->execute([$hargaJualSingle, $stokSingle, $singleVarianId, $idBarang]);
            } elseif ($updateSingleVarian) {
                $stmtVarPrice = $pdo->prepare("
                    UPDATE varian_barang 
                    SET harga_jual = ? 
                    WHERE id_varian = ? AND id_barang = ?
                ");
                $stmtVarPrice->execute([$hargaJualSingle, $singleVarianId, $idBarang]);
            } elseif ($updateStokSingle) {
                $stmtVarStok = $pdo->prepare("
                    UPDATE varian_barang 
                    SET stok = ? 
                    WHERE id_varian = ? AND id_barang = ?
                ");
                $stmtVarStok->execute([$stokSingle, $singleVarianId, $idBarang]);
            }

            if ($updateStokSingle && !empty($oldVarRow) && (int) $oldVarRow['stok'] !== $stokSingle) {
                recordStockLog(
                    $pdo,
                    $singleVarianId,
                    $callerUserId,
                    $oldVarRow['kode_varian'],
                    $namaBarang . ' - ' . $oldVarRow['nama_varian'],
                    'penyesuaian',
                    (int) $oldVarRow['stok'],
                    $stokSingle,
                    $kodeBarang,
                    'Penyesuaian stok via edit produk'
                );
            }

            $pdo->commit();

            setFlash('success', "Barang '{$namaBarang}' berhasil diperbarui.");
            redirect('barang.php');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[BARANG_UPDATE_ERROR] " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine());
            setFlash('error', 'Terjadi kesalahan sistem saat memperbarui data barang.');
            redirect('barang.php');
        }
    }

    // C. HAPUS BARANG
    if ($action === 'delete') {
        $idBarang = (int) ($_POST['id_barang'] ?? 0);

        if ($idBarang <= 0) {
            setFlash('error', 'ID barang tidak valid.');
            redirect('barang.php');
        }

        $getStmt = $pdo->prepare("SELECT nama_barang FROM barang WHERE id_barang = ?");
        $getStmt->execute([$idBarang]);
        $barang = $getStmt->fetch(PDO::FETCH_ASSOC);

        if (!$barang) {
            setFlash('error', 'Data barang tidak ditemukan.');
            redirect('barang.php');
        }

        // Cek integritas referensial: Apakah varian dari barang ini pernah ada di transaksi beli/jual?
        $cekBeli = $pdo->prepare("
            SELECT COUNT(*) FROM detail_pembelian dp 
            JOIN varian_barang v ON v.id_varian = dp.id_varian 
            WHERE v.id_barang = ?
        ");
        $cekBeli->execute([$idBarang]);
        $riwayatBeli = (int) $cekBeli->fetchColumn();

        $cekJual = $pdo->prepare("
            SELECT COUNT(*) FROM detail_penjualan dj 
            JOIN varian_barang v ON v.id_varian = dj.id_varian 
            WHERE v.id_barang = ?
        ");
        $cekJual->execute([$idBarang]);
        $riwayatJual = (int) $cekJual->fetchColumn();

        if ($riwayatBeli > 0 || $riwayatJual > 0) {
            setFlash('error', "Barang '{$barang['nama_barang']}' tidak dapat dihapus karena sudah memiliki riwayat transaksi inventaris.");
            redirect('barang.php');
        }

        try {
            $pdo->beginTransaction();
            // Hapus varian terlebih dahulu
            $delVar = $pdo->prepare("DELETE FROM varian_barang WHERE id_barang = ?");
            $delVar->execute([$idBarang]);

            // Hapus master barang
            $delBarang = $pdo->prepare("DELETE FROM barang WHERE id_barang = ?");
            $delBarang->execute([$idBarang]);

            $pdo->commit();
            setFlash('success', "Barang '{$barang['nama_barang']}' beserta variannya berhasil dihapus.");
            redirect('barang.php');

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[BARANG_DELETE_ERROR] " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine());
            setFlash('error', 'Gagal menghapus barang karena terjadi kesalahan sistem atau data masih terikat relasi.');
            redirect('barang.php');
        }
    }

    // D. TAMBAH VARIAN BARU UNTUK BARANG TERTENTU
    if ($action === 'create_variant') {
        $idBarang     = (int) ($_POST['id_barang'] ?? 0);
        $kodeVarian   = strtoupper(cleanInput($_POST['kode_varian'] ?? ''));
        $namaVarian   = cleanInput($_POST['nama_varian'] ?? '');
        $rawHargaJual = cleanInput($_POST['harga_jual'] ?? '');
        $rawStokMin   = cleanInput($_POST['stok_minimum'] ?? '5');
        $rawStokAwal  = cleanInput($_POST['stok_awal'] ?? '0');

        if ($idBarang <= 0 || $namaVarian === '') {
            setFlash('error', 'Nama varian wajib diisi.');
            redirect('barang.php?detail_id=' . $idBarang);
        }

        // Ambil info barang induk untuk auto-generate kode & audit log
        $stmtInduk = $pdo->prepare("SELECT kode_barang, nama_barang FROM barang WHERE id_barang = ?");
        $stmtInduk->execute([$idBarang]);
        $indukBarang = $stmtInduk->fetch(PDO::FETCH_ASSOC);

        if (!$indukBarang) {
            setFlash('error', 'Data produk master tidak ditemukan.');
            redirect('barang.php');
        }

        if ($kodeVarian === '') {
            $kodeVarian = generateKodeVarianAuto($pdo, $indukBarang['kode_barang']);
        } else {
            if (mb_strlen($kodeVarian) > 30) {
                setFlash('error', 'Kode varian maksimal 30 karakter.');
                redirect('barang.php?detail_id=' . $idBarang);
            }
            if (!preg_match('/^[A-Z0-9\-_]+$/', $kodeVarian)) {
                setFlash('error', 'Kode varian hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).');
                redirect('barang.php?detail_id=' . $idBarang);
            }
            // Cek duplikasi kode_varian di seluruh sistem
            $checkKode = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE kode_varian = ?");
            $checkKode->execute([$kodeVarian]);
            if ((int) $checkKode->fetchColumn() > 0) {
                setFlash('error', "Kode varian '{$kodeVarian}' sudah digunakan. Gunakan kode lain.");
                redirect('barang.php?detail_id=' . $idBarang);
            }
        }

        if (mb_strlen($namaVarian) > 100) {
            setFlash('error', 'Nama varian maksimal 100 karakter.');
            redirect('barang.php?detail_id=' . $idBarang);
        }

        if ($rawHargaJual === '' || !is_numeric($rawHargaJual) || (float)$rawHargaJual <= 0) {
            setFlash('error', 'Harga jual varian wajib berupa angka numerik positif (lebih besar dari 0).');
            redirect('barang.php?detail_id=' . $idBarang);
        }
        $hargaJual = (float) $rawHargaJual;

        if ($rawStokMin === '' || !is_numeric($rawStokMin) || (int)$rawStokMin < 0) {
            setFlash('error', 'Batas peringatan stok minimum tidak boleh bernilai negatif.');
            redirect('barang.php?detail_id=' . $idBarang);
        }
        $stokMin = (int) $rawStokMin;

        if ($rawStokAwal === '' || !is_numeric($rawStokAwal) || (int)$rawStokAwal < 0) {
            setFlash('error', 'Stok fisik awal tidak boleh bernilai negatif.');
            redirect('barang.php?detail_id=' . $idBarang);
        }
        $stokAwal = (int) $rawStokAwal;

        // Cek duplikasi nama_varian untuk barang yang sama
        $checkNama = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE id_barang = ? AND LOWER(nama_varian) = LOWER(?)");
        $checkNama->execute([$idBarang, $namaVarian]);
        if ((int) $checkNama->fetchColumn() > 0) {
            setFlash('error', "Varian '{$namaVarian}' sudah ada pada produk ini.");
            redirect('barang.php?detail_id=' . $idBarang);
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO varian_barang (id_barang, kode_varian, nama_varian, harga_beli_terakhir, harga_jual, stok, stok_minimum)
                VALUES (?, ?, ?, 0.00, ?, ?, ?)
            ");
            $stmt->execute([
                $idBarang,
                $kodeVarian,
                $namaVarian,
                $hargaJual,
                $stokAwal,
                $stokMin
            ]);
            $newVarId = (int) $pdo->lastInsertId();

            if ($stokAwal > 0) {
                recordStockLog(
                    $pdo,
                    $newVarId,
                    $callerUserId,
                    $kodeVarian,
                    $indukBarang['nama_barang'] . ' - ' . $namaVarian,
                    'stok_awal',
                    0,
                    $stokAwal,
                    $kodeVarian,
                    'Stok awal saat penambahan varian baru'
                );
            }

            $pdo->commit();

            setFlash('success', "Varian '{$namaVarian}' ({$kodeVarian}) berhasil ditambahkan ke produk.");
            redirect('barang.php?detail_id=' . $idBarang);

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[VARIAN_CREATE_ERROR] " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine());
            setFlash('error', 'Terjadi kesalahan sistem saat menambahkan varian barang.');
            redirect('barang.php?detail_id=' . $idBarang);
        }
    }

    // E. EDIT VARIAN (UBAH HARGA, NAMA, STOK, ATAU STOK MINIMUM)
    if ($action === 'update_variant') {
        $idVarian     = (int) ($_POST['id_varian'] ?? 0);
        $idBarang     = (int) ($_POST['id_barang'] ?? 0);
        $kodeVarian   = strtoupper(cleanInput($_POST['kode_varian'] ?? ''));
        $namaVarian   = cleanInput($_POST['nama_varian'] ?? '');
        $rawHargaJual = cleanInput($_POST['harga_jual'] ?? '');
        $rawStokMin   = cleanInput($_POST['stok_minimum'] ?? '5');
        $rawStok      = cleanInput($_POST['stok'] ?? '');

        if ($idVarian <= 0 || $idBarang <= 0 || $kodeVarian === '' || $namaVarian === '') {
            setFlash('error', 'ID varian, kode varian, dan nama varian wajib diisi.');
            redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
        }

        if (mb_strlen($kodeVarian) > 30) {
            setFlash('error', 'Kode varian maksimal 30 karakter.');
            redirect('barang.php?detail_id=' . $idBarang);
        }

        if (!preg_match('/^[A-Z0-9\-_]+$/', $kodeVarian)) {
            setFlash('error', 'Kode varian hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).');
            redirect('barang.php?detail_id=' . $idBarang);
        }

        if (mb_strlen($namaVarian) > 100) {
            setFlash('error', 'Nama varian maksimal 100 karakter.');
            redirect('barang.php?detail_id=' . $idBarang);
        }

        if ($rawHargaJual === '' || !is_numeric($rawHargaJual) || (float)$rawHargaJual <= 0) {
            setFlash('error', 'Harga jual varian wajib berupa angka numerik positif (lebih besar dari 0).');
            redirect('barang.php?detail_id=' . $idBarang);
        }
        $hargaJual = (float) $rawHargaJual;

        if ($rawStokMin === '' || !is_numeric($rawStokMin) || (int)$rawStokMin < 0) {
            setFlash('error', 'Batas peringatan stok minimum tidak boleh bernilai negatif.');
            redirect('barang.php?detail_id=' . $idBarang);
        }
        $stokMin = (int) $rawStokMin;

        $updateStok = false;
        $stokBaru = 0;
        if ($rawStok !== '') {
            if (!is_numeric($rawStok) || (int)$rawStok < 0) {
                setFlash('error', 'Jumlah stok fisik tidak boleh bernilai negatif.');
                redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
            }
            $stokBaru = (int) $rawStok;
            $updateStok = true;
        }

        // Cek duplikasi kode_varian pada ID varian lain
        $checkKode = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE kode_varian = ? AND id_varian != ?");
        $checkKode->execute([$kodeVarian, $idVarian]);
        if ((int) $checkKode->fetchColumn() > 0) {
            setFlash('error', "Kode varian '{$kodeVarian}' sudah digunakan oleh produk lain.");
            redirect('barang.php?detail_id=' . $idBarang);
        }

        // Cek duplikasi nama_varian untuk barang yang sama pada ID varian lain
        $checkNama = $pdo->prepare("SELECT COUNT(*) FROM varian_barang WHERE id_barang = ? AND LOWER(nama_varian) = LOWER(?) AND id_varian != ?");
        $checkNama->execute([$idBarang, $namaVarian, $idVarian]);
        if ((int) $checkNama->fetchColumn() > 0) {
            setFlash('error', "Varian '{$namaVarian}' sudah ada pada produk ini.");
            redirect('barang.php?detail_id=' . $idBarang);
        }

        try {
            $pdo->beginTransaction();

            $stmtOld = $pdo->prepare("
                SELECT v.stok, v.kode_varian, v.nama_varian, b.nama_barang
                FROM varian_barang v
                JOIN barang b ON b.id_barang = v.id_barang
                WHERE v.id_varian = ? AND v.id_barang = ?
                FOR UPDATE
            ");
            $stmtOld->execute([$idVarian, $idBarang]);
            $oldVarData = $stmtOld->fetch(PDO::FETCH_ASSOC);

            if ($updateStok) {
                $stmt = $pdo->prepare("
                    UPDATE varian_barang 
                    SET kode_varian = ?, nama_varian = ?, harga_jual = ?, stok = ?, stok_minimum = ? 
                    WHERE id_varian = ? AND id_barang = ?
                ");
                $stmt->execute([
                    $kodeVarian,
                    $namaVarian,
                    $hargaJual,
                    $stokBaru,
                    $stokMin,
                    $idVarian,
                    $idBarang
                ]);

                if ($oldVarData && (int) $oldVarData['stok'] !== $stokBaru) {
                    recordStockLog(
                        $pdo,
                        $idVarian,
                        $callerUserId,
                        $kodeVarian,
                        $oldVarData['nama_barang'] . ' - ' . $namaVarian,
                        'penyesuaian',
                        (int) $oldVarData['stok'],
                        $stokBaru,
                        $kodeVarian,
                        'Penyesuaian stok via edit varian'
                    );
                }
            } else {
                $stmt = $pdo->prepare("
                    UPDATE varian_barang 
                    SET kode_varian = ?, nama_varian = ?, harga_jual = ?, stok_minimum = ? 
                    WHERE id_varian = ? AND id_barang = ?
                ");
                $stmt->execute([
                    $kodeVarian,
                    $namaVarian,
                    $hargaJual,
                    $stokMin,
                    $idVarian,
                    $idBarang
                ]);
            }

            $pdo->commit();

            setFlash('success', "Harga dan data varian '{$namaVarian}' berhasil diperbarui.");
            redirect('barang.php?detail_id=' . $idBarang);

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[VARIAN_UPDATE_ERROR] " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine());
            setFlash('error', 'Terjadi kesalahan sistem saat memperbarui varian.');
            redirect('barang.php?detail_id=' . $idBarang);
        }
    }

    // F. PENYESUAIAN STOK / STOK AWAL (STOK OPNAME CEPAT)
    if ($action === 'adjust_stok') {
        $idVarian = (int) ($_POST['id_varian'] ?? 0);
        $idBarang = (int) ($_POST['id_barang'] ?? 0);
        $rawStok  = cleanInput($_POST['stok'] ?? '');

        if ($idVarian <= 0) {
            setFlash('error', 'Varian barang tidak valid.');
            redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
        }

        if ($rawStok === '' || !is_numeric($rawStok) || (int)$rawStok < 0) {
            setFlash('error', 'Jumlah stok fisik harus berupa angka bulat dan tidak boleh bernilai negatif.');
            redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
        }
        $stokBaru = (int) $rawStok;

        try {
            $pdo->beginTransaction();

            $stmtOld = $pdo->prepare("
                SELECT v.stok, v.kode_varian, v.nama_varian, b.nama_barang
                FROM varian_barang v
                JOIN barang b ON b.id_barang = v.id_barang
                WHERE v.id_varian = ?
                FOR UPDATE
            ");
            $stmtOld->execute([$idVarian]);
            $oldVar = $stmtOld->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("UPDATE varian_barang SET stok = ? WHERE id_varian = ?");
            $stmt->execute([$stokBaru, $idVarian]);

            if ($oldVar && (int) $oldVar['stok'] !== $stokBaru) {
                recordStockLog(
                    $pdo,
                    $idVarian,
                    $callerUserId,
                    $oldVar['kode_varian'],
                    $oldVar['nama_barang'] . ' - ' . $oldVar['nama_varian'],
                    'penyesuaian',
                    (int) $oldVar['stok'],
                    $stokBaru,
                    $oldVar['kode_varian'],
                    'Stok opname cepat'
                );
            }

            $pdo->commit();

            setFlash('success', "Stok fisik varian berhasil diperbarui menjadi {$stokBaru} unit.");
            redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[STOK_ADJUST_ERROR] " . $e->getMessage() . " | " . $e->getFile() . ":" . $e->getLine());
            setFlash('error', 'Terjadi kesalahan sistem saat memperbarui stok varian.');
            redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
        }
    }

    // G. HAPUS VARIAN TUNGGAL (JIKA BELUM PERNAH DIPAKAI DI TRANSAKSI)
    if ($action === 'delete_variant') {
        $idVarian = (int) ($_POST['id_varian'] ?? 0);
        $idBarang = (int) ($_POST['id_barang'] ?? 0);

        if ($idVarian <= 0 || $idBarang <= 0) {
            setFlash('error', 'ID varian atau ID produk tidak valid.');
            redirect('barang.php' . ($idBarang > 0 ? '?detail_id=' . $idBarang : ''));
        }

        $stmtVar = $pdo->prepare("SELECT kode_varian, nama_varian FROM varian_barang WHERE id_varian = ? AND id_barang = ?");
        $stmtVar->execute([$idVarian, $idBarang]);
        $targetVar = $stmtVar->fetch(PDO::FETCH_ASSOC);

        if (!$targetVar) {
            setFlash('error', 'Data varian tidak ditemukan.');
            redirect('barang.php?detail_id=' . $idBarang);
        }

        $cekBeli = $pdo->prepare("SELECT COUNT(*) FROM detail_pembelian WHERE id_varian = ?");
        $cekBeli->execute([$idVarian]);
        $cekJual = $pdo->prepare("SELECT COUNT(*) FROM detail_penjualan WHERE id_varian = ?");
        $cekJual->execute([$idVarian]);

        if ((int) $cekBeli->fetchColumn() > 0 || (int) $cekJual->fetchColumn() > 0) {
            setFlash('error', "Varian '{$targetVar['nama_varian']}' ({$targetVar['kode_varian']}) tidak dapat dihapus karena sudah memiliki riwayat transaksi pembelian/penjualan.");
            redirect('barang.php?detail_id=' . $idBarang);
        }

        $delStmt = $pdo->prepare("DELETE FROM varian_barang WHERE id_varian = ? AND id_barang = ?");
        $delStmt->execute([$idVarian, $idBarang]);

        setFlash('success', "Varian '{$targetVar['nama_varian']}' ({$targetVar['kode_varian']}) berhasil dihapus.");
        redirect('barang.php?detail_id=' . $idBarang);
    }
}

// =========================================================================
// 2. QUERY DAFTAR KATEGORI (UNTUK DROPDOWN & FILTER)
// =========================================================================
$listKategori = $pdo->query("SELECT id_kategori, nama_kategori FROM kategori ORDER BY nama_kategori ASC")->fetchAll(PDO::FETCH_ASSOC);

// =========================================================================
// 3. QUERY DAFTAR BARANG (DENGAN PENCARIAN & FILTER KATEGORI)
// =========================================================================
$searchQuery    = cleanInput($_GET['q'] ?? '');
$filterKategori = (int) ($_GET['kategori_id'] ?? 0);

$sql = "
    SELECT 
        b.id_barang,
        b.kode_barang,
        b.nama_barang,
        b.id_kategori,
        b.deskripsi,
        b.created_at,
        k.nama_kategori,
        COUNT(v.id_varian) AS total_varian,
        COALESCE(SUM(v.stok), 0) AS total_stok,
        MIN(v.harga_jual) AS min_harga,
        MAX(v.harga_jual) AS max_harga,
        MIN(v.id_varian) AS single_varian_id
    FROM barang b
    JOIN kategori k ON k.id_kategori = b.id_kategori
    LEFT JOIN varian_barang v ON v.id_barang = b.id_barang
    WHERE 1=1
";

$params = [];

if ($searchQuery !== '') {
    $sql .= " AND (b.kode_barang LIKE ? OR b.nama_barang LIKE ? OR b.deskripsi LIKE ?) ";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
    $params[] = "%{$searchQuery}%";
}

if ($filterKategori > 0) {
    $sql .= " AND b.id_kategori = ? ";
    $params[] = $filterKategori;
}

$sql .= "
    GROUP BY b.id_barang, b.kode_barang, b.nama_barang, b.id_kategori, b.deskripsi, b.created_at, k.nama_kategori
    ORDER BY b.id_barang DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$daftarBarang = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Jika ada permintaan melihat modal detail langsung dari query string
$detailId = (int) ($_GET['detail_id'] ?? 0);
$detailBarang = null;
$detailVarian = [];

if ($detailId > 0) {
    $dtStmt = $pdo->prepare("
        SELECT b.*, k.nama_kategori 
        FROM barang b 
        JOIN kategori k ON k.id_kategori = b.id_kategori 
        WHERE b.id_barang = ?
    ");
    $dtStmt->execute([$detailId]);
    $detailBarang = $dtStmt->fetch(PDO::FETCH_ASSOC);

    if ($detailBarang) {
        $varStmt = $pdo->prepare("SELECT * FROM varian_barang WHERE id_barang = ? ORDER BY id_varian ASC");
        $varStmt->execute([$detailId]);
        $detailVarian = $varStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$activeMenu = 'barang';
$pageTitle = $isUserAdmin ? 'Master Data Barang' : 'Cek Stok Barang';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<div class="card">
    <div class="card-header-flex">
        <div class="page-title-group">
            <h1><?= icon('barang', '', 20) ?> <?= $isUserAdmin ? 'Master Data Produk &amp; Aksesoris' : 'Daftar Produk &amp; Ketersediaan Stok' ?></h1>
            <p>
                <?= $isUserAdmin
                    ? 'Kelola produk master handphone, casing, charger, dan kabel data beserta variasi spesifikasinya.'
                    : 'Pantau daftar produk, varian warna/model, harga jual terbaru, dan sisa stok fisik di toko.' ?>
            </p>
        </div>
        <?php if ($isUserAdmin): ?>
            <button type="button" class="btn" onclick="openCreateModal()">
                <?= icon('plus', '', 14) ?> Tambah Barang Baru
            </button>
        <?php endif; ?>
    </div>

    <!-- Filter & Pencarian -->
    <div class="filter-bar">
        <form action="barang.php" method="GET" class="search-form">
            <input 
                type="text" 
                name="q" 
                class="search-input" 
                placeholder="Cari kode atau nama barang..." 
                value="<?= e($searchQuery) ?>"
            >
            <select name="kategori_id" class="search-input" style="width: 170px;" onchange="this.form.submit()">
                <option value="">Semua Kategori</option>
                <?php foreach ($listKategori as $kat): ?>
                    <option value="<?= $kat['id_kategori'] ?>" <?= $filterKategori === (int)$kat['id_kategori'] ? 'selected' : '' ?>>
                        <?= e($kat['nama_kategori']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-secondary btn-sm"><?= icon('search', '', 13) ?> Filter</button>
            <?php if ($searchQuery !== '' || $filterKategori > 0): ?>
                <a href="barang.php" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>

        <span style="font-size: 13px; color: var(--text-secondary);">
            Total: <strong><?= count($daftarBarang) ?></strong> produk
        </span>
    </div>

    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 45px; text-align: center;">No</th>
                    <th>Kode Barang</th>
                    <th>Nama Produk</th>
                    <th>Kategori</th>
                    <th style="text-align: center; width: 100px;">Varian</th>
                    <th style="text-align: center; width: 100px;">Total Stok</th>
                    <th>Harga Jual</th>
                    <th style="text-align: center; width: 180px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarBarang)): ?>
                    <tr>
                        <td colspan="8">
                            <div class="empty-state">
                                <div class="empty-state-icon"><?= icon('barang', '', 36) ?></div>
                                <div class="empty-state-title">Tidak Ada Produk Ditemukan</div>
                                <div class="empty-state-desc">
                                    <?= ($searchQuery !== '' || $filterKategori > 0) ? 'Tidak ada produk yang cocok dengan kriteria pencarian.' : 'Belum ada produk yang didaftarkan ke inventaris.' ?>
                                </div>
                                <?php if ($isUserAdmin): ?>
                                    <button type="button" class="btn btn-sm" onclick="openCreateModal()"><?= icon('plus', '', 13) ?> Tambah Produk Pertama</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarBarang as $idx => $row): ?>
                        <tr>
                            <td style="text-align: center; color: var(--text-secondary);"><?= $idx + 1 ?></td>
                            <td>
                                <strong style="font-family: monospace; font-size: 13px; color: var(--primary-hover);">
                                    <?= e($row['kode_barang']) ?>
                                </strong>
                            </td>
                            <td>
                                <div style="font-weight: 600; color: var(--text-main);"><?= e($row['nama_barang']) ?></div>
                                <?php if ($row['deskripsi']): ?>
                                    <div style="font-size: 12px; color: var(--text-secondary);"><?= e($row['deskripsi']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge-purple"><?= e($row['nama_kategori']) ?></span>
                            </td>
                            <td style="text-align: center;">
                                <span class="badge-count">
                                    <?= (int) $row['total_varian'] ?> varian
                                </span>
                            </td>
                            <td style="text-align: center;">
                                <?php if ((int) $row['total_stok'] <= 0): ?>
                                    <span class="badge-danger">0 unit</span>
                                <?php else: ?>
                                    <span class="badge-ok"><?= (int) $row['total_stok'] ?> unit</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size: 13px; font-weight: 600; color: var(--text-main);">
                                <?php 
                                    if ((int) $row['total_varian'] === 0) {
                                        echo '<span style="color: #b3a9c9; font-weight: normal; font-style: italic;">(Belum ada varian)</span>';
                                    } elseif ($row['min_harga'] == $row['max_harga']) {
                                        echo formatRupiah($row['min_harga']);
                                    } else {
                                        echo formatRupiah($row['min_harga']) . ' - ' . formatRupiah($row['max_harga']);
                                    }
                                ?>
                            </td>
                            <td style="text-align: center;">
                                <div class="action-btns" style="justify-content: center;">
                                    <a 
                                        href="barang.php?detail_id=<?= (int)$row['id_barang'] ?>" 
                                        class="btn btn-secondary btn-sm"
                                        title="Lihat Detail & Varian"
                                    >
                                        <?= icon('view', '', 12) ?> Varian
                                    </a>
                                    <?php if ($isUserAdmin): ?>
                                        <button 
                                            type="button" 
                                            class="btn btn-secondary btn-sm"
                                            onclick="openEditModal(
                                                <?= (int) $row['id_barang'] ?>,
                                                <?= htmlspecialchars(json_encode($row['kode_barang']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= htmlspecialchars(json_encode($row['nama_barang']), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= (int) $row['id_kategori'] ?>,
                                                <?= htmlspecialchars(json_encode($row['deskripsi'] ?? ''), ENT_QUOTES, 'UTF-8') ?>,
                                                <?= (int) $row['total_varian'] ?>,
                                                <?= (int) ($row['single_varian_id'] ?? 0) ?>,
                                                <?= (float) ($row['min_harga'] ?? 0) ?>,
                                                <?= (int) ($row['total_stok'] ?? 0) ?>
                                            )"
                                            title="Edit Data Produk"
                                        >
                                            <?= icon('edit', '', 12) ?> Edit
                                        </button>
                                        <button 
                                            type="button" 
                                            class="btn btn-danger btn-sm"
                                            onclick="confirmDelete(
                                                <?= (int) $row['id_barang'] ?>,
                                                <?= htmlspecialchars(json_encode($row['nama_barang'] . ' (' . $row['kode_barang'] . ')'), ENT_QUOTES, 'UTF-8') ?>
                                            )"
                                            title="Hapus Produk"
                                        >
                                            <?= icon('delete', '', 12) ?>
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

<!-- ======================================================================= -->
<!-- MODAL TAMBAH BARANG                                                    -->
<!-- ======================================================================= -->
<?php if ($isUserAdmin): ?>
<div class="modal-overlay" id="modalCreate">
    <div class="modal-dialog modal-dialog-large">
        <form action="barang.php?action=create" method="POST">
            <?= csrfField() ?>
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('plus', '', 15) ?> Tambah Master Produk Baru</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalCreate')">&times;</button>
            </div>
            <div class="modal-body">
                <h4 style="font-size: 13px; font-weight: 700; color: var(--primary-hover); margin-bottom: 12px; text-transform: uppercase;">
                    1. Informasi Umum Produk (Tabel <code>barang</code>)
                </h4>
                <div class="form-row">
                    <div class="form-group">
                        <label for="create_kode" class="form-label">Kode Barang</label>
                        <input 
                            type="text" 
                            id="create_kode" 
                            name="kode_barang" 
                            class="form-control" 
                            placeholder="Otomatis bila kosong (misal: CSG-0001)" 
                            maxlength="30"
                        >
                        <small style="font-size: 11.5px; color: var(--text-secondary);">Kosongkan agar sistem membangkitkan kode barang otomatis.</small>
                    </div>
                    <div class="form-group">
                        <label for="create_kategori" class="form-label">Kategori <span style="color:var(--danger)">*</span></label>
                        <select id="create_kategori" name="id_kategori" class="form-control" required>
                            <option value="">-- Pilih Kategori --</option>
                            <?php foreach ($listKategori as $kat): ?>
                                <option value="<?= $kat['id_kategori'] ?>"><?= e($kat['nama_kategori']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label for="create_nama" class="form-label">Nama Produk <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="create_nama" 
                        name="nama_barang" 
                        class="form-control" 
                        placeholder="Contoh: Casing Softcase Wave iPhone 13" 
                        required 
                        maxlength="150"
                    >
                </div>

                <div class="form-group">
                    <label for="create_deskripsi" class="form-label">Deskripsi Produk (Opsional)</label>
                    <textarea 
                        id="create_deskripsi" 
                        name="deskripsi" 
                        class="form-control" 
                        rows="2" 
                        placeholder="Keterangan bahan, fitur, atau model handphone..."
                    ></textarea>
                </div>

                <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px dashed var(--border-color); padding-top: 16px; margin: 20px 0 10px;">
                    <div>
                        <h4 style="font-size: 13px; font-weight: 700; color: var(--primary-hover); margin: 0; text-transform: uppercase;">
                            2. Varian Produk (Tabel <code>varian_barang</code> — Opsional)
                        </h4>
                        <p style="font-size: 12px; color: var(--text-secondary); margin: 3px 0 0;">
                            Anda dapat menambahkan satu atau banyak varian sekaligus (warna, tipe, ukuran).
                        </p>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="addCreateVariantRow()" style="font-size: 12px; padding: 5px 12px; white-space: nowrap;">
                        <?= icon('plus', '', 12) ?> Tambah Varian
                    </button>
                </div>

                <div id="noVariantNotice" style="display: none; text-align: center; padding: 14px; border: 1px dashed var(--border-color); border-radius: 6px; color: var(--text-muted); font-size: 12px; margin-bottom: 12px;">
                    Tidak ada varian awal. Klik tombol <strong>+ Tambah Varian</strong> di atas jika ingin menambahkan varian sekarang.
                </div>

                <div id="createVariantRowsContainer" style="display: flex; flex-direction: column; gap: 12px; margin-bottom: 12px;">
                    <!-- Baris varian dinamis dimuat via JavaScript -->
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalCreate')">Batal</button>
                <button type="submit" class="btn">Simpan Produk</button>
            </div>
        </form>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL EDIT BARANG                                                      -->
<!-- ======================================================================= -->
<div class="modal-overlay" id="modalEdit">
    <div class="modal-dialog">
        <form action="barang.php?action=update" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="edit_id" name="id_barang" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('edit', '', 15) ?> Edit Informasi Produk</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalEdit')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="edit_kode" class="form-label">Kode Barang <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="edit_kode" 
                        name="kode_barang" 
                        class="form-control" 
                        required 
                        maxlength="30"
                    >
                </div>
                <div class="form-group">
                    <label for="edit_kategori" class="form-label">Kategori <span style="color:var(--danger)">*</span></label>
                    <select id="edit_kategori" name="id_kategori" class="form-control" required>
                        <?php foreach ($listKategori as $kat): ?>
                            <option value="<?= $kat['id_kategori'] ?>"><?= e($kat['nama_kategori']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="edit_nama" class="form-label">Nama Produk <span style="color:var(--danger)">*</span></label>
                    <input 
                        type="text" 
                        id="edit_nama" 
                        name="nama_barang" 
                        class="form-control" 
                        required 
                        maxlength="150"
                    >
                </div>
                <div class="form-group" style="margin-bottom: 16px;">
                    <label for="edit_deskripsi" class="form-label">Deskripsi</label>
                    <textarea 
                        id="edit_deskripsi" 
                        name="deskripsi" 
                        class="form-control" 
                        rows="3"
                    ></textarea>
                </div>

                <!-- Input Harga Jual & Stok khusus jika produk hanya memiliki 1 varian -->
                <div id="edit_harga_group" style="display: none; margin-bottom: 0;">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="edit_harga_jual" class="form-label">Harga Jual (Rp) <span style="color:var(--danger)">*</span></label>
                            <input 
                                type="number" 
                                id="edit_harga_jual" 
                                name="harga_jual" 
                                class="form-control" 
                                min="1" 
                                step="1"
                                placeholder="Contoh: 25000"
                            >
                        </div>
                        <div class="form-group">
                            <label for="edit_stok" class="form-label">Stok Fisik Saat Ini (Unit) <span style="color:var(--danger)">*</span></label>
                            <input 
                                type="number" 
                                id="edit_stok" 
                                name="stok" 
                                class="form-control" 
                                min="0" 
                                step="1"
                                placeholder="0"
                            >
                        </div>
                    </div>
                    <input type="hidden" id="edit_single_varian_id" name="single_varian_id" value="0">
                    <small style="color: var(--text-secondary); font-size: 11.5px; display: block; margin-top: 2px;">
                        Harga jual dan saldo stok varian produk ini dapat langsung disesuaikan di sini.
                    </small>
                </div>

                <div id="edit_multi_varian_notice" class="alert alert-info" style="display: none; font-size: 12.5px; margin-bottom: 0;">
                    <?= icon('info', '', 16) ?>
                    <div>Produk ini memiliki beberapa varian. Gunakan tombol <strong>Varian</strong> pada tabel untuk mengubah harga masing-masing varian.</div>
                </div>

                <div id="edit_zero_varian_notice" class="alert alert-warning" style="display: none; font-size: 12.5px; margin-bottom: 0;">
                    <?= icon('alert', '', 16) ?>
                    <div>Produk ini belum memiliki varian. Tambahkan varian melalui menu <strong>Varian</strong> untuk menentukan harga jualnya.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalEdit')">Batal</button>
                <button type="submit" class="btn">Perbarui Perubahan</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- MODAL DETAIL BARANG & MANAJEMEN VARIAN                                 -->
<!-- ======================================================================= -->
<?php if ($detailBarang): ?>
<div class="modal-overlay active" id="modalDetail">
    <div class="modal-dialog modal-dialog-large">
        <div class="modal-header">
            <h3 class="modal-title">
                <?= icon('view', '', 16) ?> Detail Produk: <?= e($detailBarang['nama_barang']) ?> (<?= e($detailBarang['kode_barang']) ?>)
            </h3>
            <a href="barang.php" class="modal-close" style="text-decoration:none;">&times;</a>
        </div>
        <div class="modal-body">
            <!-- Informasi Master -->
            <div style="background: #F8F5FD; border-radius: var(--radius-sm); padding: 12px 16px; margin-bottom: 18px; font-size: 13px;">
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 8px;">
                    <div>Kategori: <strong><?= e($detailBarang['nama_kategori']) ?></strong></div>
                    <div>Kode Master: <strong style="font-family: monospace;"><?= e($detailBarang['kode_barang']) ?></strong></div>
                    <div>Dibuat: <strong><?= formatTanggal($detailBarang['created_at'], true) ?></strong></div>
                </div>
                <?php if ($detailBarang['deskripsi']): ?>
                    <div style="margin-top: 6px; color: var(--text-secondary);">
                        Deskripsi: <?= e($detailBarang['deskripsi']) ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Tabel Daftar Varian -->
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                <h4 style="font-size: 14px; font-weight: 700; color: var(--text-main);">
                    Daftar Varian &amp; Status Stok
                </h4>
                <?php if ($isUserAdmin): ?>
                    <button type="button" class="btn btn-sm" onclick="toggleAddVariantForm()">
                        <?= icon('plus', '', 13) ?> Tambah Varian Baru
                    </button>
                <?php endif; ?>
            </div>

            <!-- Form Tambah Varian Tersembunyi -->
            <?php if ($isUserAdmin): ?>
            <div id="addVariantForm" style="display: none; background: #FAF8FE; border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 16px; margin-bottom: 16px;">
                <form action="barang.php?action=create_variant" method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="id_barang" value="<?= (int) $detailBarang['id_barang'] ?>">
                    <h5 style="font-size: 13px; font-weight: 700; margin-bottom: 10px; color: var(--primary-hover);">
                        Form Input Varian Baru
                    </h5>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Kode Varian (SKU)</label>
                            <input 
                                type="text" 
                                name="kode_varian" 
                                class="form-control" 
                                placeholder="Otomatis bila kosong (misal: <?= e($detailBarang['kode_barang']) ?>-01)" 
                                maxlength="30"
                            >
                        </div>
                        <div class="form-group">
                            <label class="form-label">Nama Varian <span style="color:var(--danger)">*</span></label>
                            <input 
                                type="text" 
                                name="nama_varian" 
                                class="form-control" 
                                placeholder="Contoh: iPhone 13 Pro / Putih" 
                                required 
                                maxlength="100"
                            >
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label">Harga Jual (Rp) <span style="color:var(--danger)">*</span></label>
                            <input 
                                type="number" 
                                name="harga_jual" 
                                class="form-control" 
                                placeholder="35000" 
                                required 
                                min="1" 
                                step="1"
                            >
                        </div>
                        <div class="form-group">
                            <label class="form-label">Stok Fisik Awal (Unit)</label>
                            <input 
                                type="number" 
                                name="stok_awal" 
                                class="form-control" 
                                value="0" 
                                min="0" 
                                step="1"
                            >
                        </div>
                        <div class="form-group">
                            <label class="form-label">Batas Stok Minimum</label>
                            <input 
                                type="number" 
                                name="stok_minimum" 
                                class="form-control" 
                                value="5" 
                                min="0" 
                                step="1"
                            >
                        </div>
                    </div>
                    <div style="display: flex; gap: 8px; justify-content: flex-end;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleAddVariantForm()">Batal</button>
                        <button type="submit" class="btn btn-sm">Simpan Varian</button>
                    </div>
                </form>
            </div>
            <?php endif; ?>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width: 40px; text-align: center;">No</th>
                            <th>Kode Varian</th>
                            <th>Nama Varian</th>
                            <th>Harga Jual</th>
                            <?php if ($isUserAdmin): ?>
                                <th>Harga Beli Terakhir</th>
                            <?php endif; ?>
                            <th style="text-align: center;">Stok</th>
                            <th style="text-align: center;">Min. Stok</th>
                            <th style="text-align: center;">Status</th>
                            <?php if ($isUserAdmin): ?>
                                <th style="text-align: center; width: 130px;">Aksi</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($detailVarian)): ?>
                            <tr>
                                <td colspan="<?= $isUserAdmin ? 9 : 7 ?>" style="text-align: center; color: var(--text-secondary); padding: 25px;">
                                    Belum ada varian untuk produk ini.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($detailVarian as $vIdx => $var): ?>
                                <tr>
                                    <td style="text-align: center; color: var(--text-secondary);"><?= $vIdx + 1 ?></td>
                                    <td style="font-family: monospace; font-weight: 600; color: var(--primary-hover);">
                                        <?= e($var['kode_varian']) ?>
                                    </td>
                                    <td><strong><?= e($var['nama_varian']) ?></strong></td>
                                    <td style="font-weight: 600;"><?= formatRupiah($var['harga_jual']) ?></td>
                                    <?php if ($isUserAdmin): ?>
                                        <td style="color: var(--text-secondary); font-size: 12.5px;">
                                            <?= (float)$var['harga_beli_terakhir'] > 0 ? formatRupiah($var['harga_beli_terakhir']) : '<span style="color:#b3a9c9;">-</span>' ?>
                                        </td>
                                    <?php endif; ?>
                                    <td style="text-align: center; font-weight: 700;">
                                        <?= (int) $var['stok'] ?>
                                    </td>
                                    <td style="text-align: center; color: var(--text-secondary);">
                                        <?= (int) $var['stok_minimum'] ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <?php if ((int) $var['stok'] <= 0): ?>
                                            <span class="badge-danger">Habis</span>
                                        <?php elseif ((int) $var['stok'] <= (int) $var['stok_minimum']): ?>
                                            <span class="badge-warning">Menipis</span>
                                        <?php else: ?>
                                            <span class="badge-ok">Aman</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($isUserAdmin): ?>
                                        <td style="text-align: center;">
                                            <div class="action-btns" style="justify-content: center;">
                                                <button 
                                                    type="button" 
                                                    class="btn btn-secondary btn-sm"
                                                    onclick="openEditVariantModal(
                                                        <?= (int)$var['id_varian'] ?>,
                                                        <?= htmlspecialchars(json_encode($var['kode_varian']), ENT_QUOTES, 'UTF-8') ?>,
                                                        <?= htmlspecialchars(json_encode($var['nama_varian']), ENT_QUOTES, 'UTF-8') ?>,
                                                        <?= (float)$var['harga_jual'] ?>,
                                                        <?= (int)$var['stok_minimum'] ?>,
                                                        <?= (int)$var['stok'] ?>
                                                    )"
                                                    title="Ubah Harga, Nama & Stok Varian"
                                                >
                                                    <?= icon('edit', '', 12) ?> Edit
                                                </button>
                                                <button 
                                                    type="button" 
                                                    class="btn btn-danger btn-sm"
                                                    onclick="confirmDeleteVariant(
                                                        <?= (int)$var['id_varian'] ?>,
                                                        <?= htmlspecialchars(json_encode($var['nama_varian'] . ' (' . $var['kode_varian'] . ')'), ENT_QUOTES, 'UTF-8') ?>
                                                    )"
                                                    title="Hapus Varian Ini"
                                                >
                                                    <?= icon('delete', '', 12) ?>
                                                </button>
                                            </div>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="modal-footer">
            <a href="barang.php" class="btn btn-secondary">Tutup</a>
        </div>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODAL EDIT & HAPUS VARIAN                                              -->
<!-- ======================================================================= -->
<?php if ($isUserAdmin): ?>
<div class="modal-overlay" id="modalEditVariant">
    <div class="modal-dialog">
        <form action="barang.php?action=update_variant" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="id_barang" value="<?= (int) $detailBarang['id_barang'] ?>">
            <input type="hidden" id="edit_var_id" name="id_varian" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('edit', '', 15) ?> Edit Varian, Harga &amp; Stok Fisik</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalEditVariant')">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Kode Varian (SKU) <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="edit_var_kode" name="kode_varian" class="form-control" required maxlength="30">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nama Varian <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="edit_var_nama" name="nama_varian" class="form-control" required maxlength="100">
                    </div>
                </div>
                <div class="form-row" style="margin-bottom: 0;">
                    <div class="form-group">
                        <label class="form-label">Harga Jual (Rp) <span style="color:var(--danger)">*</span></label>
                        <input type="number" id="edit_var_harga" name="harga_jual" class="form-control" required min="1" step="1">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Stok Fisik Saat Ini (Unit) <span style="color:var(--danger)">*</span></label>
                        <input type="number" id="edit_var_stok" name="stok" class="form-control" required min="0" step="1">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Batas Stok Minimum</label>
                        <input type="number" id="edit_var_stok_min" name="stok_minimum" class="form-control" required min="0" step="1">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditVariant')">Batal</button>
                <button type="submit" class="btn">Simpan Perubahan Varian</button>
            </div>
        </form>
    </div>
</div>

<div class="modal-overlay" id="modalDeleteVariant">
    <div class="modal-dialog">
        <form action="barang.php?action=delete_variant" method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="id_barang" value="<?= (int) $detailBarang['id_barang'] ?>">
            <input type="hidden" id="delete_var_id" name="id_varian" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('delete', '', 15) ?> Hapus Varian Barang</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalDeleteVariant')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14.5px; margin-bottom: 12px;">
                    Apakah Anda yakin ingin menghapus varian <strong id="delete_var_nama"></strong>?
                </p>
                <div class="alert alert-warning" style="margin-bottom: 0;">
                    <?= icon('alert', '', 18) ?>
                    <div>
                        Varian hanya dapat dihapus jika belum pernah tercatat dalam transaksi pembelian atau penjualan.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalDeleteVariant')">Batal</button>
                <button type="submit" class="btn btn-danger">Hapus Varian</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- MODAL KONFIRMASI HAPUS BARANG                                          -->
<!-- ======================================================================= -->
<?php if ($isUserAdmin): ?>
<div class="modal-overlay" id="modalDelete">
    <div class="modal-dialog">
        <form action="barang.php?action=delete" method="POST">
            <?= csrfField() ?>
            <input type="hidden" id="delete_id" name="id_barang" value="">
            <div class="modal-header">
                <h3 class="modal-title"><?= icon('delete', '', 15) ?> Konfirmasi Penghapusan Barang</h3>
                <button type="button" class="modal-close" onclick="closeModal('modalDelete')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 14.5px; margin-bottom: 12px;">
                    Apakah Anda yakin ingin menghapus produk <strong id="delete_nama"></strong> beserta seluruh variannya?
                </p>
                <div class="alert alert-warning" style="margin-bottom: 0;">
                    <?= icon('alert', '', 18) ?>
                    <div>
                        Produk hanya dapat dihapus jika belum pernah dicatat dalam transaksi pembelian atau penjualan.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeModal('modalDelete')">Batal</button>
                <button type="submit" class="btn btn-danger">Hapus Produk</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
let createVariantIndexCounter = 0;

function renderCreateVariantRowHTML(index, isFirst) {
    return `
    <div class="variant-item-card" id="create_var_row_${index}" style="background: var(--surface-subtle); border: 1px solid var(--border-color); border-radius: 8px; padding: 12px 14px; position: relative;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; border-bottom: 1px dashed rgba(139, 107, 193, 0.2); padding-bottom: 6px;">
            <span class="variant-row-title" style="font-size: 12px; font-weight: 700; color: var(--primary-hover); text-transform: uppercase; letter-spacing: 0.5px;">
                Varian #${index + 1}
            </span>
            <button type="button" class="btn btn-danger btn-sm" onclick="removeCreateVariantRow(${index})" style="padding: 2px 8px; font-size: 11px; line-height: 1.3;" title="Hapus baris varian ini">
                Hapus
            </button>
        </div>
        <div class="form-row" style="margin-bottom: 8px;">
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" style="font-size: 12px;">Nama Varian (Model/Tipe/Warna) <span style="color:var(--danger)">*</span></label>
                <input 
                    type="text" 
                    name="variants[${index}][nama_varian]" 
                    class="form-control form-control-sm variant-nama-input" 
                    placeholder="Contoh: Hitam / Navy / XL" 
                    maxlength="100"
                >
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" style="font-size: 12px;">Kode Varian (SKU)</label>
                <input 
                    type="text" 
                    name="variants[${index}][kode_varian]" 
                    class="form-control form-control-sm" 
                    placeholder="Otomatis bila kosong (kode-01, dst)" 
                    maxlength="30"
                >
            </div>
        </div>
        <div class="form-row" style="margin-bottom: 0;">
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" style="font-size: 12px;">Harga Jual (Rp) <span style="color:var(--danger)">*</span></label>
                <input 
                    type="number" 
                    name="variants[${index}][harga_jual]" 
                    class="form-control form-control-sm" 
                    placeholder="Contoh: 35000" 
                    min="1" 
                    step="1"
                >
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" style="font-size: 12px;">Stok Fisik Awal (Unit)</label>
                <input 
                    type="number" 
                    name="variants[${index}][stok_awal]" 
                    class="form-control form-control-sm" 
                    placeholder="0" 
                    value="0" 
                    min="0" 
                    step="1"
                >
            </div>
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" style="font-size: 12px;">Batas Peringatan Stok Min.</label>
                <input 
                    type="number" 
                    name="variants[${index}][stok_minimum]" 
                    class="form-control form-control-sm" 
                    value="5" 
                    min="0" 
                    step="1"
                >
            </div>
        </div>
    </div>
    `;
}

function updateVariantRowNumbers() {
    const container = document.getElementById('createVariantRowsContainer');
    const notice = document.getElementById('noVariantNotice');
    if (!container) return;
    
    const rows = container.querySelectorAll('.variant-item-card');
    if (rows.length === 0) {
        if (notice) notice.style.display = 'block';
    } else {
        if (notice) notice.style.display = 'none';
        rows.forEach((row, idx) => {
            const titleEl = row.querySelector('.variant-row-title');
            if (titleEl) {
                titleEl.textContent = `Varian #${idx + 1}`;
            }
        });
    }
}

function addCreateVariantRow() {
    const container = document.getElementById('createVariantRowsContainer');
    if (!container) return;
    
    const newIdx = createVariantIndexCounter++;
    const isFirst = container.querySelectorAll('.variant-item-card').length === 0;
    container.insertAdjacentHTML('beforeend', renderCreateVariantRowHTML(newIdx, isFirst));
    updateVariantRowNumbers();
    
    const newRow = document.getElementById(`create_var_row_${newIdx}`);
    if (newRow) {
        const input = newRow.querySelector('.variant-nama-input');
        if (input) input.focus();
    }
}

function removeCreateVariantRow(index) {
    const row = document.getElementById(`create_var_row_${index}`);
    if (row) {
        row.remove();
        updateVariantRowNumbers();
    }
}

function resetCreateVariantRows() {
    const container = document.getElementById('createVariantRowsContainer');
    if (!container) return;
    container.innerHTML = '';
    createVariantIndexCounter = 0;
    addCreateVariantRow();
}

document.addEventListener('DOMContentLoaded', function() {
    resetCreateVariantRows();
});

function openCreateModal() {
    const container = document.getElementById('createVariantRowsContainer');
    if (container && container.querySelectorAll('.variant-item-card').length === 0) {
        resetCreateVariantRows();
    }
    document.getElementById('modalCreate').classList.add('active');
    document.getElementById('create_kode').focus();
}

function openEditModal(id, kode, nama, kategoriId, deskripsi, totalVarian, singleVarianId, hargaJual, stok) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_kode').value = kode;
    document.getElementById('edit_nama').value = nama;
    document.getElementById('edit_kategori').value = kategoriId;
    document.getElementById('edit_deskripsi').value = deskripsi;

    const hargaGroup = document.getElementById('edit_harga_group');
    const multiNotice = document.getElementById('edit_multi_varian_notice');
    const zeroNotice = document.getElementById('edit_zero_varian_notice');
    const inputHarga = document.getElementById('edit_harga_jual');
    const inputStok = document.getElementById('edit_stok');
    const inputSingleVarian = document.getElementById('edit_single_varian_id');

    if (totalVarian === 1 && singleVarianId > 0) {
        hargaGroup.style.display = 'block';
        multiNotice.style.display = 'none';
        zeroNotice.style.display = 'none';
        inputHarga.value = Math.round(hargaJual);
        inputHarga.required = true;
        if (inputStok) {
            inputStok.value = Math.round(stok || 0);
            inputStok.required = true;
        }
        inputSingleVarian.value = singleVarianId;
    } else if (totalVarian > 1) {
        hargaGroup.style.display = 'none';
        multiNotice.style.display = 'flex';
        zeroNotice.style.display = 'none';
        inputHarga.required = false;
        if (inputStok) inputStok.required = false;
        inputSingleVarian.value = 0;
    } else {
        hargaGroup.style.display = 'none';
        multiNotice.style.display = 'none';
        zeroNotice.style.display = 'flex';
        inputHarga.required = false;
        if (inputStok) inputStok.required = false;
        inputSingleVarian.value = 0;
    }

    document.getElementById('modalEdit').classList.add('active');
    document.getElementById('edit_nama').focus();
}

function openEditVariantModal(idVarian, kode, nama, harga, stokMin, stok) {
    document.getElementById('edit_var_id').value = idVarian;
    document.getElementById('edit_var_kode').value = kode;
    document.getElementById('edit_var_nama').value = nama;
    document.getElementById('edit_var_harga').value = Math.round(harga);
    document.getElementById('edit_var_stok_min').value = stokMin;
    const inputStok = document.getElementById('edit_var_stok');
    if (inputStok) {
        inputStok.value = Math.round(stok || 0);
    }
    document.getElementById('modalEditVariant').classList.add('active');
    document.getElementById('edit_var_harga').focus();
}

function confirmDelete(id, nama) {
    document.getElementById('delete_id').value = id;
    document.getElementById('delete_nama').textContent = nama;
    document.getElementById('modalDelete').classList.add('active');
}

function confirmDeleteVariant(idVarian, nama) {
    document.getElementById('delete_var_id').value = idVarian;
    document.getElementById('delete_var_nama').textContent = nama;
    document.getElementById('modalDeleteVariant').classList.add('active');
}

function toggleAddVariantForm() {
    const f = document.getElementById('addVariantForm');
    if (f.style.display === 'none' || f.style.display === '') {
        f.style.display = 'block';
    } else {
        f.style.display = 'none';
    }
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('active');
}

window.addEventListener('click', function(e) {
    ['modalCreate', 'modalEdit', 'modalDelete', 'modalEditVariant', 'modalDeleteVariant'].forEach(function(modalId) {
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
