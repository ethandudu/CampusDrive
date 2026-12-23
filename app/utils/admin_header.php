<?php
/*
 * The banner of the administration pages: same layout and buttons as the other signed-in pages
 * (utils/app_header.php), in the administration's dark colour.
 */
$adminHeaderEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$adminHeaderCurrent = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
?>
<nav class="navbar navbar-dark bg-dark mb-4 shadow" id="app-header">
    <div class="container">
        <span class="navbar-brand mb-0 h1"><?= t('administration') ?></span>
        <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 50px;">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <a href="discover.php" class="btn btn-outline-light btn-sm"><?= t('hub') ?></a>
            <a href="admin.php" class="btn <?= $adminHeaderCurrent === 'admin.php' ? 'btn-light' : 'btn-outline-light' ?> btn-sm"><?= t('administration') ?></a>
            <a href="settings.php" class="btn btn-outline-light btn-sm"><?= t('settings') ?></a>
            <form method="POST" action="logout.php" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= $adminHeaderEscape((string) $_SESSION['csrf_token']) ?>">
                <button type="submit" class="btn btn-outline-danger btn-sm"><?= t('logout') ?></button>
            </form>
        </div>
    </div>
</nav>
