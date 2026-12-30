<?php

use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;

/*
 * The banner of the signed-in pages (student area, ambassador area, hub, settings): a menu with the same links in the
 * same order everywhere, the current page highlighted. One colour per area: blue for the student's pages,
 * green for the ambassador area, dark for an administrator.
 *
 * Expects $headerPage ('student', 'ambassador', 'hub' or 'settings') and, on a promotion's pages,
 * $headerPromotion (its row) and $headerRole (the user's role in it).
 */
$headerPromotion ??= null;
$headerRole ??= null;
$headerUserId = (string) $_SESSION['user_id'];
$headerIsAdmin = ($_SESSION['role'] ?? '') === 'admin';
$headerEscape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$headerPlain = static fn(mixed $value): string => html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
$headerItem = static fn(string $page): string => $page === $headerPage ? 'class="dropdown-item active" aria-current="page"' : 'class="dropdown-item"';

$headerColour = match (true) {
    $headerPage === 'ambassador' => 'bg-success',
    $headerIsAdmin && $headerPromotion === null => 'bg-dark',
    default => 'bg-primary',
};
$headerTitle = match ($headerPage) {
    'student' => t('student_area'),
    'ambassador' => t('ambassador_area'),
    'hub' => t('hub'),
    default => t('settings'),
};
$headerQuery = '';
$headerOthers = [];
$headerWaiting = 0;
if ($headerPromotion !== null) {
    $headerQuery = '?promotion=' . urlencode((string) $headerPromotion['id']);
    $headerOthers = array_values(array_filter(
        (new MembershipRepository())->listForUser($headerUserId),
        static fn(array $p): bool => $p['status'] === 'active' && (string) $p['id'] !== (string) $headerPromotion['id']
    ));
    if ($headerRole === MembershipRepository::ROLE_AMBASSADOR) {
        $headerWaiting = (new JoinRequestRepository())->countPendingForAmbassador($headerUserId)[(string) $headerPromotion['id']] ?? 0;
    }
}
?>
<nav class="navbar navbar-dark <?= $headerColour ?> mb-4 shadow" id="app-header">
    <div class="container">
        <span class="navbar-brand mb-0 h1 text-wrap"><?= $headerEscape($headerTitle) ?><?php if ($headerPromotion !== null): ?> · <?= $headerEscape($headerPlain($headerPromotion['name'])) ?><?php endif; ?></span>
        <img src="assets/img/campusdrivewhite.webp" alt="Logo" class="img-fluid" style="max-height: 50px;">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <?php if ($headerOthers): ?>
                <div class="dropdown" id="promotion-switcher">
                    <button class="btn btn-outline-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= t('switch_promotion') ?></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <?php foreach ($headerOthers as $other): ?>
                            <li><a class="dropdown-item" href="student.php?promotion=<?= $headerEscape(urlencode((string) $other['id'])) ?>"><?= $headerEscape($headerPlain($other['name'])) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <div class="dropdown" id="header-menu">
                <button class="btn btn-outline-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><?= t('menu') ?><?php if ($headerWaiting > 0): ?> <span class="badge bg-danger" title="<?= $headerEscape(t('join_requests')) ?>"><?= $headerWaiting ?></span><?php endif; ?></button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <?php if ($headerPromotion !== null): ?>
                        <li><a href="student.php<?= $headerEscape($headerQuery) ?>" <?= $headerItem('student') ?>><?= t('student_area') ?></a></li>
                        <?php if ($headerRole === MembershipRepository::ROLE_AMBASSADOR): ?>
                            <li><a href="ambassador.php<?= $headerEscape($headerQuery) ?>" <?= $headerItem('ambassador') ?>><?= t('ambassador_area') ?><?php if ($headerWaiting > 0): ?> <span class="badge bg-danger" title="<?= $headerEscape(t('join_requests')) ?>" data-waiting-requests><?= $headerWaiting ?></span><?php endif; ?></a></li>
                        <?php endif; ?>
                    <?php endif; ?>
                    <li><a href="discover.php" <?= $headerItem('hub') ?>><?= t('hub') ?></a></li>
                    <?php if ($headerIsAdmin): ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><a href="admin.php" class="dropdown-item"><?= t('administration') ?></a></li>
                    <?php endif; ?>
                    <li><a href="settings.php" <?= $headerItem('settings') ?>><?= t('settings') ?></a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="POST" action="logout.php">
                            <input type="hidden" name="csrf_token" value="<?= $headerEscape((string) $_SESSION['csrf_token']) ?>">
                            <button type="submit" class="dropdown-item text-danger"><?= t('logout') ?></button>
                        </form>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</nav>
