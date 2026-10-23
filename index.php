<?php
/**
 * Pengalihan Otomatis ke Folder Publik
 * 
 * Memudahkan akses melalui browser di lingkungan Laragon/XAMPP
 * sehingga pengguna cukup membuka alamat proyek tanpa harus mengetik /public/.
 */

header("Location: public/index.php");
exit;
