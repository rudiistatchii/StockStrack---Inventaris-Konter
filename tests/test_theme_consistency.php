<?php
/**
 * Test Verifikasi Konsistensi Tema Visual StokTrack
 * Memastikan skema warna dark purple, sidebar, header, dan content body putih sesuai instruksi.
 */

$cssPath = __DIR__ . '/../public/assets/css/style.css';
$css = file_get_contents($cssPath);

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
echo "  VERIFIKASI TEMA VISUAL DARK PURPLE & WHITE CONTENT\n";
echo "========================================================\n\n";

echo "1. Pemeriksaan Palet Warna & Design Tokens CSS:\n";
assertCondition("Deep purple utama #2B1748 terdefinisi", strpos($css, '#2B1748') !== false);
assertCondition("Deep purple sekunder #351D56 terdefinisi", strpos($css, '#351D56') !== false);
assertCondition("Warna hover menu #432967 terdefinisi", strpos($css, '#432967') !== false);
assertCondition("Warna menu aktif #4A2B70 terdefinisi", strpos($css, '#4A2B70') !== false);
assertCondition("Aksen ungu #9873D0 terdefinisi", strpos($css, '#9873D0') !== false);
assertCondition("Background konten putih #FFFFFF terdefinisi", strpos($css, '#FFFFFF') !== false);
assertCondition("Background sekunder #FAF9FC terdefinisi", strpos($css, '#FAF9FC') !== false);
assertCondition("Border halus #E8E2F0 terdefinisi", strpos($css, '#E8E2F0') !== false);
assertCondition("Teks utama #292333 terdefinisi", strpos($css, '#292333') !== false);
assertCondition("Teks sekunder #746D80 terdefinisi", strpos($css, '#746D80') !== false);
assertCondition("Teks sidebar #F7F3FF terdefinisi", strpos($css, '#F7F3FF') !== false);

echo "\n2. Pemeriksaan Komponen Navigasi & Sidebar:\n";
assertCondition(".app-sidebar menggunakan background ungu tua", preg_match('/\.app-sidebar\s*\{[^}]*background-color:\s*var\(--sidebar-bg\)/', $css));
assertCondition(".sidebar-brand menggunakan kontras gelap", preg_match('/\.sidebar-brand\s*\{[^}]*background-color:\s*#24133D/', $css));
assertCondition(".nav-item:hover menggunakan hover ungu tua", preg_match('/\.nav-item:hover[^}]*background-color:\s*var\(--sidebar-hover\)/', $css));
assertCondition(".nav-item.active menggunakan highlight ungu aktif", preg_match('/\.nav-item\.active\s*\{[^}]*background-color:\s*var\(--sidebar-active\)/', $css));
assertCondition(".nav-item.active memiliki border indikator aksen ungu", preg_match('/\.nav-item\.active\s*\{[^}]*border-left-color:\s*var\(--accent-purple\)/', $css));

echo "\n3. Pemeriksaan Topbar / Header:\n";
assertCondition(".app-topbar menggunakan background ungu tua kontras", preg_match('/\.app-topbar\s*\{[^}]*background-color:\s*var\(--topbar-bg\)/', $css));
assertCondition(".breadcrumb-active menggunakan teks putih terang", preg_match('/\.breadcrumb-active\s*\{[^}]*color:\s*#FFFFFF/', $css));
assertCondition(".user-profile-pill kontras dengan topbar", preg_match('/\.user-profile-pill\s*\{[^}]*background:\s*rgba\(255,\s*255,\s*255,\s*0\.08\)/', $css));
assertCondition(".btn-topbar-logout memiliki hover kontras", preg_match('/\.btn-topbar-logout:hover\s*\{[^}]*background:\s*#C62828/', $css));

echo "\n4. Pemeriksaan Area Konten Utama Putih:\n";
assertCondition(".app-main-wrapper menggunakan background halus #FAF9FC", preg_match('/\.app-main-wrapper\s*\{[^}]*background-color:\s*var\(--bg-page\)/', $css));
assertCondition(".card menggunakan background putih murni #FFFFFF", preg_match('/\.card\s*\{[^}]*background:\s*var\(--surface\)/', $css));
assertCondition(".data-table th menggunakan header yang rapi dan tegas", preg_match('/\.data-table th\s*\{[^}]*background-color:\s*#F8F5FD/', $css));
assertCondition(".form-control fokus memiliki focus ring ungu lembut", preg_match('/\.form-control:focus\s*\{[^}]*box-shadow:[^}]*rgba\(152,\s*115,\s*208/', $css));

echo "\n5. Pemeriksaan Konsistensi Halaman Login (Tidak Boleh Berubah):\n";
assertCondition("Bagian CSS Login tetap utuh", strpos($css, '/* HALAMAN LOGIN MODERN SPLIT CARD DENGAN WAVE & BOKEH ACCENT') !== false);
assertCondition(".login-page-body tetap menggunakan radial gradient ungu tua", strpos($css, 'radial-gradient(circle at 20% 20%, #3d236b 0%, #241344 55%, #180b2c 100%)') !== false);
assertCondition(".login-card-container tetap utuh dengan border radius 28px", strpos($css, 'border-radius: 28px') !== false);
assertCondition(".login-bokeh bubbles ambient light tetap utuh", strpos($css, '.login-bokeh-1') !== false && strpos($css, '.login-bokeh-2') !== false);

echo "\n6. Pemeriksaan Fitur Tutup / Toggle Sidebar:\n";
assertCondition("Tombol toggle sidebar (.btn-sidebar-toggle) terdefinisi", strpos($css, '.btn-sidebar-toggle') !== false);
assertCondition("Tombol close sidebar (.btn-sidebar-close) terdefinisi", strpos($css, '.btn-sidebar-close') !== false);
assertCondition("State collapsed desktop (.app-layout.sidebar-collapsed) terdefinisi", strpos($css, '.app-layout.sidebar-collapsed') !== false);
assertCondition("Backdrop mobile (.sidebar-backdrop) terdefinisi", strpos($css, '.sidebar-backdrop') !== false);
assertCondition("Skrip app.js termuat di views/layouts/footer.php", strpos(file_get_contents(__DIR__ . '/../views/layouts/footer.php'), 'app.js') !== false);
assertCondition("Tombol toggle ada di views/layouts/header.php", strpos(file_get_contents(__DIR__ . '/../views/layouts/header.php'), 'sidebarToggle') !== false);

echo "\n7. Pemeriksaan Responsivitas Mobile:\n";
assertCondition("Media query mobile (< 991px) tersedia untuk aplikasi utama", strpos($css, '@media (max-width: 991px)') !== false);
assertCondition("Media query mobile (< 860px) login card tetap ada", strpos($css, '@media (max-width: 860px)') !== false);

echo "\n========================================================\n";
echo "Hasil Pengujian: $passed / $total pengujian BERHASIL.\n";
echo "========================================================\n";

if ($passed !== $total) {
    exit(1);
}
