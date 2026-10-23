<?php
/**
 * Halaman Login Autentikasi Pengguna (Admin)
 * StokTrack - Sistem Manajemen Inventaris
 * Layout Modern Split Card dengan Tema Ungu Muda & Lavender
 */

define('STOKTRACK_ROOT', dirname(__DIR__));

require_once STOKTRACK_ROOT . '/config/app.php';
require_once STOKTRACK_ROOT . '/config/database.php';
require_once STOKTRACK_ROOT . '/app/helpers/sanitize.php';
require_once STOKTRACK_ROOT . '/app/helpers/session.php';
require_once STOKTRACK_ROOT . '/app/helpers/response.php';
require_once STOKTRACK_ROOT . '/app/middleware/auth.php';

initSession();

// Jika pengguna sudah login, alihkan langsung ke halaman utama
requireGuest('index.php');

$error = null;

// Proses pengiriman form login
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Validasi CSRF Token
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!verifyCsrfToken($csrfToken)) {
        setFlash('error', 'Sesi formulir tidak valid atau telah kedaluwarsa. Silakan muat ulang halaman.');
        redirect('login.php');
    }

    // 2. Sanitasi dan penangkapan input
    $username = cleanInput($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // 3. Validasi kelengkapan form
    if ($username === '' || $password === '') {
        setFlash('error', 'Username dan password wajib diisi.');
        redirect('login.php');
    }

    try {
        $pdo = getDbConnection();

        // 4. Ambil data pengguna dengan PDO Prepared Statement
        $stmt = $pdo->prepare("SELECT id_pengguna, username, nama_lengkap, role, password_hash FROM pengguna WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // 5. Verifikasi kecocokan password menggunakan password_verify()
        if (!$user || !password_verify($password, $user['password_hash'])) {
            setFlash('error', 'Username atau password salah.');
            redirect('login.php');
        }

        // Catat waktu login terakhir (terakhir_login)
        $updLoginStmt = $pdo->prepare("UPDATE pengguna SET terakhir_login = NOW() WHERE id_pengguna = ?");
        $updLoginStmt->execute([$user['id_pengguna']]);

        // 6. Login berhasil: regenerasi session ID dan simpan data user
        setAuthUser($user);
        regenerateCsrfToken(); // Regenerasi CSRF token setelah login

        setFlash('success', 'Selamat datang kembali, ' . $user['nama_lengkap'] . '!');
        redirect('index.php');

    } catch (Throwable $e) {
        error_log("[LOGIN_ERROR] " . $e->getMessage());
        setFlash('error', 'Terjadi gangguan sistem saat proses autentikasi. Silakan coba beberapa saat lagi.');
        redirect('login.php');
    }
}

$pageTitle = 'Login Pengguna';
require STOKTRACK_ROOT . '/views/layouts/header.php';
?>

<!-- BOKEH AMBIENT BACKGROUND (LINGKARAN CAHAYA HALUS) -->
<div class="login-bokeh login-bokeh-1"></div>
<div class="login-bokeh login-bokeh-2"></div>
<div class="login-bokeh login-bokeh-3"></div>
<div class="login-bokeh login-bokeh-4"></div>

<!-- CONTAINER UTAMA LOGIN SPLIT DUA SISI -->
<div class="login-card-container">

    <!-- SISI KIRI: PANEL PUTIH ELEGAN DENGAN ILUSTRASI & LOGO BRAND -->
    <div class="login-left-panel">
        <!-- SVG WAVE PEMISAH ORGANIK (MELENGKUNG KE KANAN PERSIS SEPERTI GAMBAR) -->
        <div class="login-wave-divider">
            <svg viewBox="0 0 100 600" preserveAspectRatio="none">
                <path d="M 0,0 L 25,0 C 50,140 96,240 86,340 C 76,440 28,520 38,600 L 0,600 Z" fill="#FFFFFF"></path>
            </svg>
        </div>

        <!-- HEADER BRAND SISI KIRI -->
        <div class="login-brand-header">
            <div class="login-brand-badge">
                <?= function_exists('icon') ? icon('box', '', 22) : '' ?>
            </div>
            <div class="login-brand-meta">
                <div class="login-brand-name">STOKTRACK</div>
                <div class="login-brand-tagline">SISTEM INVENTARIS KONTER HP</div>
            </div>
        </div>

        <!-- ILUSTRASI VEKTOR TOKO HP & INVENTARIS BARANG -->
        <div class="login-illustration-area">
            <svg viewBox="0 0 420 340" fill="none" xmlns="http://www.w3.org/2000/svg" class="login-illustration-svg">
                <!-- Soft Decorative Blob Background -->
                <path d="M 60,160 C 50,70 140,30 230,45 C 320,60 380,110 370,200 C 360,290 280,320 180,315 C 80,310 70,250 60,160 Z" fill="#F0E9FC" />
                <path d="M 100,180 C 95,110 160,75 240,90 C 320,105 350,150 340,220 C 330,290 270,305 190,300 C 110,295 105,250 100,180 Z" fill="#FAF8FF" />

                <!-- Ambient Circles & Stars -->
                <circle cx="90" cy="80" r="14" fill="#D8C8F2" opacity="0.6" />
                <circle cx="340" cy="70" r="10" fill="#B9A0E8" opacity="0.5" />
                <circle cx="350" cy="270" r="16" fill="#D8C8F2" opacity="0.4" />
                <circle cx="70" cy="260" r="8" fill="#B9A0E8" opacity="0.4" />

                <!-- Sparkle Stars -->
                <path d="M 310,95 L 313,103 L 321,106 L 313,109 L 310,117 L 307,109 L 299,106 L 307,103 Z" fill="#8B6BC1" />
                <path d="M 115,65 L 117,71 L 123,73 L 117,75 L 115,81 L 113,75 L 107,73 L 113,71 Z" fill="#8B6BC1" />

                <!-- Shadow under phone -->
                <ellipse cx="205" cy="305" rx="100" ry="12" fill="#E2D8F2" />

                <!-- Phone Casing -->
                <rect x="135" y="55" width="140" height="236" rx="22" fill="#292536" />
                <rect x="137" y="57" width="136" height="232" rx="20" fill="#3D374D" />
                <rect x="140" y="60" width="130" height="226" rx="18" fill="#FFFFFF" />

                <!-- Speaker Notch -->
                <rect x="185" y="66" width="40" height="5" rx="2.5" fill="#292536" />
                <circle cx="178" cy="68.5" r="2.5" fill="#292536" />

                <!-- Screen UI Content -->
                <rect x="148" y="78" width="114" height="26" rx="6" fill="#F0E9FC" />
                <circle cx="160" cy="91" r="5" fill="#8B6BC1" />
                <rect x="171" y="87" width="45" height="4" rx="2" fill="#292536" />
                <rect x="171" y="93" width="28" height="3" rx="1.5" fill="#746D80" />
                <circle cx="250" cy="91" r="4" fill="#2E7D32" />

                <!-- Inventory Stat Card inside phone -->
                <rect x="148" y="110" width="114" height="48" rx="8" fill="#FAF8FF" stroke="#E9E2F3" stroke-width="1" />
                <rect x="156" y="118" width="40" height="4" rx="2" fill="#746D80" />
                <rect x="156" y="126" width="30" height="8" rx="2" fill="#8B6BC1" />
                <!-- Mini Bar Chart -->
                <rect x="220" y="132" width="6" height="18" rx="2" fill="#D8C8F2" />
                <rect x="230" y="124" width="6" height="26" rx="2" fill="#B9A0E8" />
                <rect x="240" y="116" width="6" height="34" rx="2" fill="#8B6BC1" />

                <!-- Product Item 1 inside phone -->
                <rect x="148" y="164" width="114" height="28" rx="6" fill="#FFFFFF" stroke="#F0E9FC" stroke-width="1" />
                <rect x="154" y="170" width="16" height="16" rx="4" fill="#F0E9FC" />
                <path d="M 158,175 L 166,175 M 158,178 L 164,178 M 158,181 L 162,181" stroke="#8B6BC1" stroke-width="1.2" stroke-linecap="round" />
                <rect x="176" y="171" width="42" height="4" rx="2" fill="#292536" />
                <rect x="176" y="178" width="26" height="3" rx="1.5" fill="#746D80" />
                <rect x="234" y="172" width="22" height="12" rx="4" fill="#E8F5E9" />
                <text x="245" y="181" font-size="7" font-weight="700" fill="#2E7D32" text-anchor="middle">STOK</text>

                <!-- Product Item 2 inside phone -->
                <rect x="148" y="196" width="114" height="28" rx="6" fill="#FFFFFF" stroke="#F0E9FC" stroke-width="1" />
                <rect x="154" y="202" width="16" height="16" rx="4" fill="#F0E9FC" />
                <rect x="176" y="203" width="38" height="4" rx="2" fill="#292536" />
                <rect x="176" y="210" width="22" height="3" rx="1.5" fill="#746D80" />
                <rect x="234" y="204" width="22" height="12" rx="4" fill="#EDE7F6" />
                <text x="245" y="213" font-size="7" font-weight="700" fill="#5E35B1" text-anchor="middle">HP</text>

                <!-- Phone Home Bar -->
                <rect x="180" y="276" width="50" height="4" rx="2" fill="#D8C8F2" />

                <!-- Cardboard Box (Left foreground) -->
                <g transform="translate(62, 195)">
                    <polygon points="40,15 80,0 80,45 40,60" fill="#D2BCA0" />
                    <polygon points="0,0 40,15 40,60 0,45" fill="#E5D3BD" />
                    <polygon points="0,0 40,15 80,0 40,-15" fill="#F1E3D1" />
                    <!-- Purple Seal Tape -->
                    <polygon points="32,-12 48,-6 48,57 32,51" fill="#8B6BC1" opacity="0.9" />
                    <!-- Label sticker -->
                    <polygon points="8,15 26,22 26,38 8,31" fill="#FFFFFF" />
                    <line x1="12" y1="20" x2="22" y2="24" stroke="#746D80" stroke-width="1.2" />
                    <line x1="12" y1="25" x2="20" y2="28" stroke="#746D80" stroke-width="1.2" />
                </g>

                <!-- Small Accessory Box (Right foreground) -->
                <g transform="translate(262, 210)">
                    <rect x="0" y="8" width="54" height="46" rx="8" fill="#F0E9FC" stroke="#D8C8F2" stroke-width="1.5" />
                    <path d="M 17,32 A 10,10 0 0 1 37,32 V 38 A 3,3 0 0 1 34,41 H 33 A 2,2 0 0 1 31,39 V 33 A 2,2 0 0 1 33,31 M 17,32 V 38 A 3,3 0 0 0 20,41 H 21 A 2,2 0 0 0 23,39 V 33 A 2,2 0 0 0 21,31" fill="none" stroke="#8B6BC1" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                    <rect x="16" y="16" width="22" height="4" rx="2" fill="#B9A0E8" />
                </g>

                <!-- Floating Badge: Status Verifikasi -->
                <g transform="translate(255, 125)">
                    <rect x="0" y="0" width="90" height="30" rx="15" fill="#FFFFFF" filter="drop-shadow(0 4px 10px rgba(41,37,54,0.08))" />
                    <circle cx="15" cy="15" r="9" fill="#E8F5E9" />
                    <polyline points="11,15 14,18 19,12" fill="none" stroke="#2E7D32" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                    <text x="30" y="14" font-size="8" font-weight="700" fill="#292536">Stok Aman</text>
                    <text x="30" y="23" font-size="7" fill="#746D80">Terverifikasi</text>
                </g>
            </svg>
        </div>

        <!-- FOOTER SISI KIRI -->
        <div class="login-left-footer">
            <p>&copy; <?= date('Y') ?> StokTrack &bull; Sistem Inventaris Konter HP</p>
        </div>
    </div>

    <!-- SISI KANAN: PANEL UNGU GELAP ELEGAN BERIKSI FORM LOGIN -->
    <div class="login-right-panel">
        <div class="login-form-inner">
            <h1 class="login-heading">Login</h1>
            <p class="login-subheading">Silakan masuk ke akun Anda</p>

            <!-- FLASH ALERTS TERTATA RAPI DI DALAM KARTU LOGIN -->
            <?php if (function_exists('hasFlash')): ?>
                <?php if (hasFlash('error')): ?>
                    <div class="login-alert login-alert-error">
                        <span class="login-alert-icon"><?= function_exists('icon') ? icon('alert', '', 18) : '⚠️' ?></span>
                        <div class="login-alert-text"><?= e(getFlash('error')) ?></div>
                    </div>
                <?php endif; ?>

                <?php if (hasFlash('success')): ?>
                    <div class="login-alert login-alert-success">
                        <span class="login-alert-icon"><?= function_exists('icon') ? icon('check', '', 18) : '✓' ?></span>
                        <div class="login-alert-text"><?= e(getFlash('success')) ?></div>
                    </div>
                <?php endif; ?>

                <?php if (hasFlash('info')): ?>
                    <div class="login-alert login-alert-info">
                        <span class="login-alert-icon"><?= function_exists('icon') ? icon('info', '', 18) : 'ℹ' ?></span>
                        <div class="login-alert-text"><?= e(getFlash('info')) ?></div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <!-- FORMULIR LOGIN PIL-SHAPED -->
            <form action="login.php" method="POST" autocomplete="off" class="login-form">
                <?= csrfField() ?>

                <div class="login-form-group">
                    <label for="username" class="login-label">Username</label>
                    <input 
                        type="text" 
                        id="username" 
                        name="username" 
                        class="login-input-pill" 
                        placeholder="Enter your username" 
                        required 
                        autofocus
                    >
                </div>

                <div class="login-form-group">
                    <label for="password" class="login-label">Password</label>
                    <input 
                        type="password" 
                        id="password" 
                        name="password" 
                        class="login-input-pill" 
                        placeholder="Enter your password" 
                        required
                    >
                </div>

                <div class="login-action-group">
                    <button type="submit" class="login-btn-pill">
                        Masuk ke Sistem &rarr;
                    </button>
                </div>
            </form>

            <!-- PETUNJUK AKUN DEMO & KEAMANAN -->
            <div class="login-hint-badge">
                <span class="login-hint-icon"><?= function_exists('icon') ? icon('user', '', 14) : '' ?></span>
                <span>Akun Default: <strong>admin</strong> / <strong>admin123</strong></span>
            </div>

            <div class="login-security-notice">
                <span>Dilindungi Session Security &amp; Token CSRF</span>
            </div>
        </div>
    </div>

</div>

<?php
require STOKTRACK_ROOT . '/views/layouts/footer.php';
?>
