<?php
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';
require_once 'utils/session.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';

$userRepository = new UserRepository();
$promotionRepository = new PromotionRepository();
$fileRepository = new FileRepository();
require_once 'utils/mail.php';
require_once 'utils/emails.php';

// Check permissions: only admin can access this page
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// approve promotion request
if (isset($_POST['approve_promo_id'])) {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }
    $promo_id = inputString($_POST, 'approve_promo_id');
    $promo_to_activate = $promotionRepository->getPromotionDetails($promo_id);

    try {
        $promotionRepository->approvePromotion($promo_id);
        (new LogRepository())->logChange(LogRepository::ACTION_PROMOTION_APPROVED, (string) $_SESSION['user_id'],
            ['promotion' => ($promo_to_activate['name'] ?? '') . ' (' . $promo_id . ')']);
        if ($promo_to_activate && !empty($promo_to_activate['created_by'])) {
            sendUserEmail($userRepository->getUserDetails((string) $promo_to_activate['created_by']), 'promotion_activated',
                ['promotion' => html_entity_decode((string) $promo_to_activate['name'], ENT_QUOTES, 'UTF-8')]);
        }
        $success = t('promotion_activated');
    } catch (InvalidArgumentException $e) {
        $error = t($e->getMessage() === 'admin_promotion_without_ambassador' ? 'admin_promotion_without_ambassador' : 'admin_record_missing');
    }
}

// reject promotion request
if (isset($_POST['reject_promo_id'])) {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }
    $promo_id = inputString($_POST, 'reject_promo_id');
    $reason = mb_substr(trim(inputString($_POST, 'reject_message')), 0, 1000);
    $promo_to_reject = $promotionRepository->getPromotionDetails($promo_id);

    if ($promo_to_reject && $promo_to_reject['status'] === 'pending'
        && $promotionRepository->deletePendingPromotion($promo_id)) {
        (new LogRepository())->logChange(LogRepository::ACTION_PROMOTION_REJECTED, (string) $_SESSION['user_id'],
            ['promotion' => $promo_to_reject['name'] . ' (' . $promo_id . ')']);
        if (!empty($promo_to_reject['created_by'])) {
            sendUserEmail($userRepository->getUserDetails((string) $promo_to_reject['created_by']), 'promotion_rejected',
                ['promotion' => html_entity_decode((string) $promo_to_reject['name'], ENT_QUOTES, 'UTF-8'), 'message' => $reason]);
        }
        $success = t('promotion_rejected');
    }
}

$promotions = $promotionRepository->getPendingPromotions();
$counts = $promotionRepository->getDashboardCounts();
$emptyPromotions = $promotionRepository->listEmptyPromotions();
$plain = static fn(?string $value): string => htmlspecialchars(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= t('administration') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php require 'utils/admin_header.php'; ?>

<div class="container">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3><?= t('pending_promotions') ?></h3>
        <div>
            <a href="admin_users.php" class="btn btn-secondary"><?= t('manage_users') ?></a>
            <a href="admin_promotions.php" class="btn btn-secondary"><?= t('manage_promotions') ?></a>
            <a href="admin_universities.php" class="btn btn-secondary"><?= t('manage_universities') ?></a>
            <a href="admin_logs.php" class="btn btn-secondary" data-bs-toggle="modal" data-bs-target="#logsConfirmModal"><?= t('admin_logs') ?></a>
            <a href="admin_settings.php" class="btn btn-secondary"><?= t('global_settings') ?></a>
        </div>
    </div>

    <?php if (isset($success)): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if (isset($error)): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($emptyPromotions): ?>
        <div class="alert alert-warning" id="empty-promotions">
            <h5 class="alert-heading"><?= t('admin_empty_promotions') ?></h5>
            <p><?= t('admin_empty_promotions_help') ?></p>
            <ul class="mb-0">
                <?php foreach ($emptyPromotions as $promo): ?>
                    <li>
                        <a class="alert-link" href="admin_promotion.php?id=<?= urlencode((string) $promo['id']) ?>"><?= $plain($promo['name']) ?></a>
                        (<?= htmlspecialchars((string) $promo['university_name'], ENT_QUOTES, 'UTF-8') ?>) :
                        <?= t('admin_empty_promotion_deletion', ['date' => displayDate((string) $promo['deletion_date'], 'd/m/Y'), 'files' => (int) $promo['file_count']]) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="row">
<!--        statistics cards-->
        <?php foreach ($counts as $key => $count): ?>
            <div class="col-md-4 col-lg-2 mb-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <h5 class="card-title fs-6"><?= t('admin_count_' . $key) ?></h5>
                        <p class="card-text fs-4" data-count="<?= $key ?>"><?= $count ?></p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <hr>
    <div class="row">
        <div class="card shadow-sm">
            <div class="card-body p-0">
                <?php if (empty($promotions)): ?>
                    <div class="p-4 text-center text-muted"><?= t('no_pending_promotions') ?></div>
                <?php else: ?>
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                        <tr>
                            <th><?= t('promotion_name') ?></th>
                            <th><?= t('university') ?></th>
                            <th><?= t('admin_requester') ?></th>
                            <th><?= t('promotion_request_date') ?></th>
                            <th class="text-end"><?= t('action') ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($promotions as $promo): ?>
                            <tr>
                                <td class="align-middle fw-bold"><?= $plain($promo['name']) ?></td>
                                <td class="align-middle"><?= $plain($promo['university_name']) ?></td>
                                <td class="align-middle"><?= $promo['requester_email'] !== null ? $plain($promo['requester_email']) : '—' ?></td>
                                <td class="align-middle"><?= displayDate($promo['created_at']) ?></td>
                                <td class="text-end">
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                        <input type="hidden" name="approve_promo_id" value="<?= $promo['id'] ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm"><?= t('approve') ?></button>
                                    </form>
                                    <button type="button" class="btn btn-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#rejectModal<?= htmlspecialchars($promo['id']) ?>"><?= t('reject') ?></button>
                                    <div class="modal fade text-start" id="rejectModal<?= htmlspecialchars($promo['id']) ?>" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog">
                                            <form method="POST" class="modal-content">
                                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                <input type="hidden" name="reject_promo_id" value="<?= htmlspecialchars($promo['id']) ?>">
                                                <div class="modal-header">
                                                    <h5 class="modal-title"><?= t('reject_promotion') ?> : <?= $plain($promo['name']) ?></h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body">
                                                    <label class="form-label" for="reject_message<?= htmlspecialchars($promo['id']) ?>"><?= t('rejection_message') ?></label>
                                                    <textarea class="form-control" id="reject_message<?= htmlspecialchars($promo['id']) ?>" name="reject_message" rows="3" maxlength="1000"></textarea>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                                                    <button type="submit" class="btn btn-secondary"><?= t('reject') ?></button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="logsConfirmModal" tabindex="-1" aria-labelledby="logsConfirmModalTitle" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="logsConfirmModalTitle"><?= t('admin_logs_confirm_title') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('cancel') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning mb-0" role="alert"><?= t('admin_logs_confirm_body') ?></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                <a href="admin_logs.php" class="btn btn-warning"><?= t('admin_logs_confirm_open') ?></a>
            </div>
        </div>
    </div>
</div>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>
