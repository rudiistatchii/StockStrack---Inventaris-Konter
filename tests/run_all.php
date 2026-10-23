<?php
$files = glob(__DIR__ . '/test_*.php');
$php = 'C:\\laragon\\bin\\php\\php-8.3.33-Win32-vs16-x64\\php.exe';

echo "Menjalankan seluruh rangkaian tes otomatis...\n\n";
$allPass = true;

foreach ($files as $f) {
    $base = basename($f);
    $output = [];
    $returnCode = 0;
    exec("\"$php\" \"$f\"", $output, $returnCode);
    
    $summary = 'Done';
    foreach (array_reverse($output) as $line) {
        if (str_contains($line, 'Hasil Pengujian') || str_contains($line, 'Semua pengujian') || str_contains($line, 'BERHASIL')) {
            $summary = trim($line);
            break;
        }
    }
    
    $status = ($returnCode === 0) ? '[OK]' : '[ERR]';
    if ($returnCode !== 0) $allPass = false;
    printf("%-5s %-32s -> %s\n", $status, $base, $summary);
}

echo "\n" . ($allPass ? ">>> SEMUA TEST SUITE 100% SUKSES! <<<" : "ADA TEST YANG GAGAL") . "\n";
