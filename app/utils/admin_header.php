<?php
/*
 * The banner of the administration pages: same layout and menu as the other signed-in pages
 * (utils/app_header.php), in the administration's dark colour.
 */
$adminHeaderEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$adminHeaderCurrent = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
?>
<nav class="navbar navbar-dark bg-dark mb-4 shadow" id="app-header">
    <div class="container">
        <span class="navbar-brand mb-0 h1"><?= t('administration') ?></span>
        <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 50px;">
        <div class="dropdown" id="header-menu">
            <button class="btn btn-outline-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= t('menu') ?></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><a href="discover.php" class="dropdown-item"><?= t('hub') ?></a></li>
                <li><hr class="dropdown-divider"></li>
                <li><a href="admin.php" <?= $adminHeaderCurrent === 'admin.php' ? 'class="dropdown-item active" aria-current="page"' : 'class="dropdown-item"' ?>><?= t('administration') ?></a></li>
                <li><a href="settings.php" class="dropdown-item"><?= t('settings') ?></a></li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form method="POST" action="logout.php">
                        <input type="hidden" name="csrf_token" value="<?= $adminHeaderEscape((string) $_SESSION['csrf_token']) ?>">
                        <button type="submit" class="dropdown-item text-danger"><?= t('logout') ?></button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</nav>
