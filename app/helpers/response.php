<?php
/**
 * Helper Respons dan Navigasi Tampilan
 */

defined('STOKTRACK_ROOT') || define('STOKTRACK_ROOT', dirname(dirname(__DIR__)));

/**
 * Pengalihan halaman (Redirect HTTP)
 *
 * @param string $url Alamat tujuan
 */
function redirect(string $url): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    header("Location: " . $url);
    exit;
}

/**
 * Mengembalikan respons berformat JSON
 *
 * @param mixed $data
 * @param int $statusCode
 */
function jsonResponse($data, int $statusCode = 200): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * Render template tampilan (view) dengan data
 *
 * @param string $viewFile Path relatif dari folder views/ (contoh: 'errors/403.php')
 * @param array $data Variabel yang akan diekstrak ke dalam view
 */
function renderView(string $viewFile, array $data = []): void
{
    $fullPath = STOKTRACK_ROOT . '/views/' . ltrim($viewFile, '/');

    if (!file_exists($fullPath)) {
        throw new RuntimeException("File tampilan tidak ditemukan: {$viewFile}");
    }

    extract($data, EXTR_SKIP);
    require $fullPath;
}
