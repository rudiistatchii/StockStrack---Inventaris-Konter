<?php
/**
 * Helper Sanitasi dan Pemformatan Data
 * 
 * Melindungi dari celah keamanan Cross-Site Scripting (XSS)
 * serta menyediakan standarisasi format nilai mata uang dan tanggal.
 */

defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(dirname(__DIR__)));

/**
 * Escaping string untuk output HTML (Proteksi XSS)
 *
 * @param mixed $value
 * @return string
 */
function e($value): string
{
    if ($value === null) {
        return '';
    }
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Format angka ke format mata uang Rupiah
 * Contoh: 25000 -> "Rp 25.000"
 *
 * @param float|int|string $nominal
 * @return string
 */
function formatRupiah($nominal): string
{
    $nilai = is_numeric($nominal) ? (float) $nominal : 0.0;
    return 'Rp ' . number_format($nilai, 0, ',', '.');
}

/**
 * Format tanggal standar Indonesia
 * Contoh: "2026-10-21" -> "21 Oktober 2026"
 *
 * @param string $tanggal Format YYYY-MM-DD
 * @param bool $withTime
 * @return string
 */
function formatTanggal(string $tanggal, bool $withTime = false): string
{
    if (empty($tanggal) || $tanggal === '0000-00-00') {
        return '-';
    }

    $timestamp = strtotime($tanggal);
    if ($timestamp === false) {
        return $tanggal;
    }

    $bulanIndonesia = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];

    $hari  = date('d', $timestamp);
    $bulan = (int) date('m', $timestamp);
    $tahun = date('Y', $timestamp);

    $formatted = sprintf('%s %s %s', $hari, $bulanIndonesia[$bulan] ?? date('F', $timestamp), $tahun);

    if ($withTime) {
        $formatted .= ' ' . date('H:i', $timestamp) . ' WIB';
    }

    return $formatted;
}

/**
 * Membersihkan input teks dari whitespace berlebih
 *
 * @param mixed $data
 * @return string
 */
function cleanInput($data): string
{
    if (is_array($data)) {
        return '';
    }
    return trim((string) $data);
}
