<?php
/**
 * Layout Footer Bersama StokTrack
 */
defined('STOKTRACK_ROOT') || exit;

$isAuth = function_exists('isLoggedIn') && isLoggedIn();
?>
<?php if ($isAuth): ?>
            </main>
            <footer class="app-inner-footer">
                <p>&copy; <?= date('Y') ?> <strong><?= APP_NAME ?></strong> — Sistem Manajemen Inventaris Konter HP</p>
            </footer>
        </div> <!-- end .app-main-wrapper -->
    </div> <!-- end .app-layout -->
    <script src="assets/js/app.js?v=<?= time() ?>"></script>
<?php else: ?>
    <!-- guest footer -->
<?php endif; ?>
</body>
</html>
