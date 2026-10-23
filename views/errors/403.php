<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>403 - Akses Ditolak | StokTrack</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        body { background-color: #f4f6f9; color: #333; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; }
        .card { background: #fff; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); max-width: 480px; width: 100%; padding: 40px; text-align: center; }
        .badge { display: inline-block; background-color: #fee2e2; color: #dc2626; font-weight: 700; font-size: 14px; padding: 6px 14px; border-radius: 50px; margin-bottom: 20px; }
        h1 { font-size: 24px; color: #1e293b; margin-bottom: 12px; }
        p { color: #64748b; font-size: 15px; line-height: 1.6; margin-bottom: 28px; }
        .btn { display: inline-block; background-color: #8B6BC1; color: #fff; text-decoration: none; font-weight: 600; padding: 12px 24px; border-radius: 8px; transition: background-color 0.2s; }
        .btn:hover { background-color: #7251A8; }
    </style>
</head>
<body>
    <div class="card">
        <span class="badge">HTTP 403 FORBIDDEN</span>
        <h1>Akses Tidak Diizinkan</h1>
        <p><?= isset($pesan) ? htmlspecialchars($pesan, ENT_QUOTES, 'UTF-8') : 'Halaman atau fitur ini tidak dapat diakses atau telah dinonaktifkan di lingkungan sistem ini.' ?></p>
        <a href="index.php" class="btn">Kembali ke Beranda</a>
    </div>
</body>
</html>
