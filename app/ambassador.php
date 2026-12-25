<?php
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\InvitationRepository;
use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once 'utils/db.php';

$userRepository = new UserRepository();
$promotionRepository = new PromotionRepository();
$fileRepository = new FileRepository();
$invitationRepository = new InvitationRepository();
require_once 'utils/session.php';
require_once 'utils/access.php';
require_once 'utils/i18n.php';
require_once 'utils/input.php';
require_once 'utils/storage.php';
require_once 'utils/mail.php';
require_once 'utils/emails.php';
require_once 'utils/ambassador_notifications.php';
require_once 'utils/join_request_notifications.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// The promotion comes from the request, never from the session: ?promotion= for the page and its JSON
// requests, the hidden promotion_id field of every form. The user must be one of its ambassadors.
$requestedPromotion = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? ($_POST['promotion_id'] ?? null) : ($_GET['promotion'] ?? null);
if ($requestedPromotion === null) {
    header('Location: ' . userHomePage((string) $_SESSION['user_id'], (string) $_SESSION['role']));
    exit;
}
$promotionId = (string) requirePromotionAmbassador($requestedPromotion)['promotion']['id'];
$promotionQuery = '?promotion=' . urlencode($promotionId);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$success = '';
$error = '';

// Only known message keys are translated: the translations may contain trusted HTML,
// so arbitrary user input must never reach t().
$allowedErrorKeys = ['invalid_email_domain', 'invite_other_university', 'invite_already_member', 'email_already_invited', 'file_access_denied', 'folder_creation_failed'];
$allowedErrorKeys[] = 'member_action_denied';
$allowedErrorKeys[] = 'invalid_privacy_settings';
$allowedErrorKeys[] = 'join_request_missing';
$allowedErrorKeys[] = 'join_request_other_university';
$allowedErrorKeys[] = 'promotion_description_too_long';
$allowedSuccessKeys = ['invitation_deleted', 'file_renamed', 'invitation_sent', 'member_removed', 'ambassador_appointed', 'privacy_updated', 'join_request_accepted', 'join_request_declined'];

if (isset($_GET['error']) && is_string($_GET['error']) && in_array($_GET['error'], $allowedErrorKeys, true)) {
    $error = t($_GET['error']);
}
if (isset($_GET['success']) && is_string($_GET['success']) && in_array($_GET['success'], $allowedSuccessKeys, true)) {
    $success = t($_GET['success']);
}

if (isset($_GET['folderId'])) {
    $folderId = !in_array(inputString($_GET, 'folderId'), ['', '0', 'null'], true)
        ? $_GET['folderId']
        : null;
    $folderDetails = $fileRepository->getPromotionFolderFiles($folderId, $promotionId);

    header('Content-Type: application/json');
    echo json_encode($folderDetails);
    exit;
}

// Every state-changing request must carry a valid CSRF token.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        die(t('security_error'));
    }
}

// Handle announcement update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['announcement_text'])) {
    $announcement_text = trim(inputString($_POST, 'announcement_text'));
    $announcement_enabled = isset($_POST['announcement_enabled']) && $_POST['announcement_enabled'] === '1';
    $stmt = $promotionRepository->updateAnnouncement($promotionId, $announcement_text, $announcement_enabled);
}

// Handle invitation deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete' && isset($_POST['invitation_id'])) {
    $invitation_id = htmlspecialchars(inputString($_POST, 'invitation_id'));
    $invitationRepository->deleteInvitation($invitation_id, $promotionId);
    header('Location: ambassador.php' . $promotionQuery . '&success=invitation_deleted');
    exit;
}

// Handle invitation generation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['invite_email'])) {
    $_POST['invite_email'] = strtolower(trim(inputString($_POST, 'invite_email')));
    // Only the students of the promotion's university can be invited.
    $inviteeRefusal = $invitationRepository->inviteeRefusal($_POST['invite_email'], $promotionId);
    if ($inviteeRefusal !== null) {
        header('Location: ambassador.php' . $promotionQuery . '&error=' . $inviteeRefusal);
        exit;
    }

    if ($invitationRepository->checkIfEmailIsAlreadyInvited($_POST['invite_email'], $promotionId)) {
        header('Location: ambassador.php' . $promotionQuery . '&error=email_already_invited');
        exit;
    }
    $token = bin2hex(random_bytes(32));

    $invitationRepository->createInvitation($_POST['invite_email'], $promotionId, $token);
    $promotionForInvite = $promotionRepository->getPromotionDetails($promotionId);
    $invitationLink = rtrim(APP_BASE_URL, '/') . '/invitation.php?token=' . urlencode($token);
    // Without an account yet, the language of the ambassador who invites.
    $inviteeId = $userRepository->findIdByEmail($_POST['invite_email']);
    $inviteeLanguage = $inviteeId === null ? null : $userRepository->getUserDetails($inviteeId)['language'] ?? null;
    $sent = sendEmail($_POST['invite_email'], $inviteeLanguage ?? locale(), 'invitation', [
        'promotion' => html_entity_decode((string) ($promotionForInvite['name'] ?? ''), ENT_QUOTES, 'UTF-8'),
        'link' => $invitationLink,
        'days' => InvitationRepository::LIFETIME_DAYS,
    ]);
    (new LogRepository())->logChange(LogRepository::ACTION_INVITATION_SENT, (string) $_SESSION['user_id'],
        ['promotion' => ($promotionForInvite['name'] ?? '') . ' (' . $promotionId . ')', 'email' => $_POST['invite_email']], $sent);
    header('Location: ambassador.php' . $promotionQuery . '&success=invitation_sent');
    exit;
}

// Create new folder
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_folder') {
    $folder_name = trim(inputString($_POST, 'folder_name'));
    $parent_id = !in_array(inputString($_POST, 'parent_id'), ['', 'null'], true)
        ? $_POST['parent_id']
        : null;
    if (!empty($folder_name)) {
        try {
            $fileRepository->createFolder($promotionId, $parent_id, $folder_name);
        } catch (RuntimeException) {
            // Unknown parent folder, or one belonging to another promotion.
            header('Location: ambassador.php' . $promotionQuery . '&error=folder_creation_failed');
            exit;
        }
    }
    header('Location: ambassador.php' . $promotionQuery . '&success=folder_created');
    exit;
}

// Delete folder
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_folder') {
    $folder_id = inputString($_POST, 'element_id');
    $fileRepository->deletePromotionFolder($promotionId, $folder_id);
}

// Delete file
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_file') {
    $file_id = inputString($_POST, 'element_id');
    $fileRepository->rejectPromotionFile($promotionId, $file_id);
}

// Rename an approved file in this ambassador's promotion.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rename_file') {
    $file_id = isset($_POST['element_id']) && is_string($_POST['element_id']) ? $_POST['element_id'] : '';
    $original_name = isset($_POST['original_name']) && is_string($_POST['original_name']) ? $_POST['original_name'] : '';
    if ($file_id !== '' && $promotionRepository->renamePromotionFile($file_id, $promotionId, $original_name)) {
        header('Location: ambassador.php' . $promotionQuery . '&success=file_renamed');
        exit;
    }
    $error = t('generic_error');
}

// Members: remove a member, or appoint one ambassador. Ambassadors are left alone (only the person
// concerned or an administrator can take the role away), and so is the ambassador's own membership.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? null, ['remove_member', 'appoint_ambassador'], true)) {
    $memberId = is_string($_POST['member_id'] ?? null) ? $_POST['member_id'] : '';
    $memberships = new MembershipRepository();
    $member = $memberId === '' || $memberId === (string) $_SESSION['user_id'] ? null : $userRepository->getUserDetails($memberId);
    try {
        if ($member === null || $memberships->getRole($promotionId, $memberId) !== MembershipRepository::ROLE_MEMBER) {
            throw new InvalidArgumentException('member_action_denied');
        }
        if ($_POST['action'] === 'remove_member') {
            $memberships->removeMember($promotionId, $memberId, onlyMembers: true);
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_REMOVED, (string) $_SESSION['user_id'], $promotionId, $memberId);
            $promotionName = html_entity_decode((string) ($promotionRepository->getPromotionDetails($promotionId)['name'] ?? ''), ENT_QUOTES, 'UTF-8');
            sendUserEmail($member, 'membership_removed', ['promotion' => $promotionName, 'byAdministrator' => false]);
            $result = 'member_removed';
        } else {
            // An account that never activated its address cannot lead a promotion.
            if ($member['activation_token'] !== null) {
                throw new InvalidArgumentException('member_action_denied');
            }
            $memberships->setRole($promotionId, $memberId, MembershipRepository::ROLE_AMBASSADOR);
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ROLE_CHANGED, (string) $_SESSION['user_id'], $promotionId, $memberId, MembershipRepository::ROLE_AMBASSADOR);
            notifyAmbassadorAppointment($promotionId, $memberId, (string) $_SESSION['user_id']);
            $result = 'ambassador_appointed';
        }
        header('Location: ambassador.php' . $promotionQuery . '&success=' . $result);
        exit;
    } catch (InvalidArgumentException) {
        header('Location: ambassador.php' . $promotionQuery . '&error=member_action_denied');
        exit;
    }
}

// Requests to join: accept (the account becomes a member) or decline.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? null, ['accept_request', 'decline_request'], true)) {
    $requesterId = is_string($_POST['requester_id'] ?? null) ? $_POST['requester_id'] : '';
    $joinRequests = new JoinRequestRepository();
    try {
        if ($_POST['action'] === 'accept_request') {
            $joinRequests->accept($promotionId, $requesterId, (string) $_SESSION['user_id']);
            (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ADDED, (string) $_SESSION['user_id'], $promotionId, $requesterId, MembershipRepository::ROLE_MEMBER);
            notifyJoinRequestAccepted($promotionId, $requesterId);
            $result = 'join_request_accepted';
        } else {
            $joinRequests->reject($promotionId, $requesterId, (string) $_SESSION['user_id']);
            (new LogRepository())->logMembership(LogRepository::ACTION_JOIN_REQUEST_DECLINED, (string) $_SESSION['user_id'], $promotionId, $requesterId);
            $message = is_string($_POST['decline_message'] ?? null) ? mb_substr(trim($_POST['decline_message']), 0, 1000) : '';
            notifyJoinRequestDeclined($promotionId, $requesterId, $message);
            $result = 'join_request_declined';
        }
        header('Location: ambassador.php' . $promotionQuery . '&success=' . $result);
    } catch (InvalidArgumentException $e) {
        $key = $e->getMessage() === 'join_request_other_university' ? 'join_request_other_university' : 'join_request_missing';
        header('Location: ambassador.php' . $promotionQuery . '&error=' . $key);
    }
    exit;
}

// What the hub shows of the promotion and how one joins it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? null) === 'update_privacy') {
    $visibility = is_string($_POST['visibility'] ?? null) ? $_POST['visibility'] : '';
    $joinPolicy = is_string($_POST['join_policy'] ?? null) ? $_POST['join_policy'] : '';
    try {
        $promotionRepository->updatePrivacy($promotionId, is_string($_POST['description'] ?? null) ? $_POST['description'] : '', $visibility, $joinPolicy);
        $saved = $promotionRepository->getPromotionDetails($promotionId);
        (new LogRepository())->logPromotionPrivacy((string) $_SESSION['user_id'], $promotionId, (string) $saved['visibility'], (string) $saved['join_policy']);
        header('Location: ambassador.php' . $promotionQuery . '&success=privacy_updated');
    } catch (InvalidArgumentException $e) {
        $key = $e->getMessage() === 'promotion_description_too_long' ? 'promotion_description_too_long' : 'invalid_privacy_settings';
        header('Location: ambassador.php' . $promotionQuery . '&error=' . $key);
    }
    exit;
}

// Validation or rejection of files
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['file_action'])) {
    $file_id = inputString($_POST, 'file_id');
    $file = $fileRepository->getFile($promotionId, $file_id);
    if ($file && $file['promotion_id'] == $promotionId) {
        $uploader = $file ? $userRepository->getUserDetails((string) $file['user_id']) : null;

        if ($_POST['file_action'] === 'approve') {
            $fileRepository->approvePromotionFile($promotionId, $file_id);
            sendUserEmail($uploader, 'file_approved', ['fileName' => (string) $file['original_name']]);
        } elseif ($_POST['file_action'] === 'reject') {
            $fileRepository->rejectPromotionFile($promotionId, $file_id);
            sendUserEmail($uploader, 'file_rejected', ['fileName' => (string) $file['original_name']]);
        }
    } else {
        $error = t('file_access_denied');
    }
}

$pending_files = $fileRepository->getPromotionPendingFiles($promotionId);
$promo = $promotionRepository->getPromotionDetails($promotionId);
$storageLimit = promotionStorageLimit();
$invitations = $invitationRepository->getPromotionInvitations($promotionId);
$members = (new MembershipRepository())->listMembers($promotionId);
$pendingRequests = (new JoinRequestRepository())->listPending($promotionId);

?>
<!DOCTYPE html>
<html lang="<?= locale() ?>">
<head>
    <meta charset="UTF-8">
    <title><?= t('ambassador_area') ?> - CampusDrive</title>
    <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.ico">
    <?= displayStylesheet() ?>
</head>
<body class="bg-light">
<?php $headerPage = 'ambassador'; $headerPromotion = $promo; $headerRole = MembershipRepository::ROLE_AMBASSADOR; require 'utils/app_header.php'; ?>

<div class="container">
    <div class="row">
        <div class="col-md-4">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold"><?= t('invite_student') ?></div>
                <div class="card-body">
                    <?php if ($success): ?>
                        <div class="alert alert-info py-2"><?= $success ?></div>
                    <?php endif; ?>
                    <?php if ($error): ?>
                        <div class="alert alert-danger py-2"><?= $error ?></div>
                    <?php endif; ?>
                    <form method="POST">
                        <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="mb-3">
                            <label class="form-label"><?= t('student_email') ?></label>
                            <input type="email" class="form-control" name="invite_email" required>
                        </div>
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <button type="submit" class="btn btn-success w-100"><?= t('generate_invitation') ?></button>
                    </form>
                </div>
            </div>
            <?php if ($storageLimit !== null): ?>
                <?php $storageUsed = $fileRepository->getPromotionStorageUsed($promotionId); $storagePercent = min(100, (int) floor($storageUsed * 100 / $storageLimit)); ?>
                <div class="card shadow-sm mb-4" id="promotion-storage">
                    <div class="card-header bg-white fw-bold"><?= t('storage_used') ?></div>
                    <div class="card-body">
                        <div class="progress mb-2" role="progressbar" aria-label="<?= t('storage_used') ?>" aria-valuenow="<?= $storagePercent ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar <?= $storagePercent >= 90 ? 'bg-danger' : 'bg-success' ?>" style="width: <?= $storagePercent ?>%"></div>
                        </div>
                        <?= storageUsage($storageUsed, $storageLimit) ?>
                        <div class="form-text"><?= t('storage_used_help') ?></div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <div class="col-md-8">
            <div class="accordion mb-4" id="invitationsAccordion">
                <div class="accordion-item">
                    <h2 class="accordion-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseInvitations" aria-expanded="false" aria-controls="collapseInvitations">
                            <?= t('sent_invitations') ?> (<?= count($invitations) ?>)
                        </button>
                    </h2>
                    <div id="collapseInvitations" class="accordion-collapse collapse">
                        <div class="accordion-body p-0">
                            <table class="table table-hover mb-0 sortable">
                                <thead class="table-light">
                                <tr>
                                    <th data-sort="text">Email</th>
                                    <th data-sort="text"><?= t('status') ?></th>
                                    <th data-sort="date"><?= t('date') ?></th>
                                    <th><?= t('action') ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($invitations as $inv): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($inv['email']) ?></td>
                                        <td>
                                            <?php if ($inv['state'] === 'used'): ?>
                                                <span class="badge bg-secondary"><?= t('invitation_state_used') ?></span>
                                            <?php elseif ($inv['state'] === 'expired'): ?>
                                                <span class="badge bg-danger"><?= t('invitation_state_expired') ?></span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark"><?= t('pending') ?></span>
                                                <?php if ($inv['expires_at'] !== null): ?>
                                                    <small class="text-muted d-block"><?= t('invitation_expires_on', ['date' => date('d/m/Y H:i', strtotime($inv['expires_at']))]) ?></small>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td data-sort-value="<?= strtotime($inv['created_at']) ?>"><?= date('d/m/Y H:i', strtotime($inv['created_at'])) ?></td>
                                        <td>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="invitation_id" value="<?= $inv['id'] ?>">
                                                <?php if ($inv['state'] === 'expired'): ?>
                                                    <button type="submit" name="invite_email" value="<?= htmlspecialchars($inv['email'], ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-success"><?= t('invitation_resend') ?></button>
                                                <?php endif; ?>
                                                <?php if ($inv['state'] !== 'used'): ?>
                                                    <button type="submit" name="action" value="delete" class="btn btn-sm btn-danger" onclick="return confirm('<?= t('delete_confirmation') ?>');"><?= t('delete') ?></button>
                                                <?php endif; ?>
                                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (empty($invitations)): ?>
                                    <tr><td colspan="4" class="text-center text-muted"><?= t('no_invitations') ?></td></tr>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="accordion mb-4" id="requestsAccordion">
                <div class="accordion-item">
                    <h2 class="accordion-header">
                        <button class="accordion-button<?= $pendingRequests ? '' : ' collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapseRequests" aria-expanded="<?= $pendingRequests ? 'true' : 'false' ?>" aria-controls="collapseRequests">
                            <?= t('join_requests') ?> (<?= count($pendingRequests) ?>)
                        </button>
                    </h2>
                    <div id="collapseRequests" class="accordion-collapse collapse<?= $pendingRequests ? ' show' : '' ?>">
                        <div class="accordion-body p-0">
                            <?php if (!$pendingRequests): ?>
                                <p class="text-muted p-3 mb-0"><?= t('no_join_requests') ?></p>
                            <?php else: ?>
                                <table class="table table-hover mb-0" id="join-requests">
                                    <thead class="table-light"><tr>
                                        <th><?= t('email') ?></th>
                                        <th><?= t('date') ?></th>
                                        <th><?= t('action') ?></th>
                                    </tr></thead>
                                    <tbody>
                                    <?php foreach ($pendingRequests as $joinRequest): ?>
                                        <tr>
                                            <td><?= htmlspecialchars(html_entity_decode((string) $joinRequest['email'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><?= date('d/m/Y H:i', strtotime((string) $joinRequest['created_at'])) ?></td>
                                            <td>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                    <input type="hidden" name="requester_id" value="<?= htmlspecialchars((string) $joinRequest['user_id'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <button type="submit" name="action" value="accept_request" class="btn btn-sm btn-success"><?= t('join_request_accept') ?></button>
                                                </form>
                                                <?php $requestModal = 'decline-modal-' . htmlspecialchars((string) $joinRequest['user_id'], ENT_QUOTES, 'UTF-8'); ?>
                                                <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#<?= $requestModal ?>"><?= t('join_request_decline') ?></button>
                                                <div class="modal fade text-start" id="<?= $requestModal ?>" tabindex="-1" aria-hidden="true">
                                                    <div class="modal-dialog">
                                                        <form method="POST" class="modal-content">
                                                            <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                            <input type="hidden" name="requester_id" value="<?= htmlspecialchars((string) $joinRequest['user_id'], ENT_QUOTES, 'UTF-8') ?>">
                                                            <input type="hidden" name="action" value="decline_request">
                                                            <div class="modal-header">
                                                                <h5 class="modal-title"><?= t('join_request_decline') ?> : <?= htmlspecialchars(html_entity_decode((string) $joinRequest['email'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></h5>
                                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('close') ?>"></button>
                                                            </div>
                                                            <div class="modal-body">
                                                                <p class="small"><?= t('join_request_decline_confirmation') ?></p>
                                                                <label class="form-label" for="<?= $requestModal ?>-message"><?= t('join_request_decline_message') ?></label>
                                                                <textarea class="form-control" id="<?= $requestModal ?>-message" name="decline_message" rows="3" maxlength="1000"></textarea>
                                                            </div>
                                                            <div class="modal-footer">
                                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                                                                <button type="submit" class="btn btn-danger"><?= t('join_request_decline') ?></button>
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
            <div class="accordion mb-4" id="membersAccordion">
                <div class="accordion-item">
                    <h2 class="accordion-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseMembers" aria-expanded="false" aria-controls="collapseMembers">
                            <?= t('members') ?> (<?= count($members) ?>)
                        </button>
                    </h2>
                    <div id="collapseMembers" class="accordion-collapse collapse">
                        <div class="accordion-body p-0">
                            <table class="table table-hover mb-0 sortable" id="members">
                                <thead class="table-light">
                                <tr>
                                    <th data-sort="text"><?= t('email') ?></th>
                                    <th data-sort="text"><?= t('promotion_role') ?></th>
                                    <th data-sort="date"><?= t('joined_on') ?></th>
                                    <th><?= t('action') ?></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($members as $memberRow): ?>
                                    <?php $memberRowId = htmlspecialchars((string) $memberRow['id'], ENT_QUOTES, 'UTF-8'); ?>
                                    <tr>
                                        <td><?= htmlspecialchars(html_entity_decode((string) $memberRow['email'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><span class="badge <?= $memberRow['role'] === MembershipRepository::ROLE_AMBASSADOR ? 'bg-success' : 'bg-secondary' ?>"><?= t('role_' . $memberRow['role']) ?></span></td>
                                        <td data-sort-value="<?= strtotime($memberRow['joined_at']) ?>"><?= date('d/m/Y', strtotime($memberRow['joined_at'])) ?></td>
                                        <td>
                                            <?php if ($memberRow['role'] === MembershipRepository::ROLE_MEMBER && (string) $memberRow['id'] !== (string) $_SESSION['user_id']): ?>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                    <input type="hidden" name="member_id" value="<?= $memberRowId ?>">
                                                    <?php if ($memberRow['activation_token'] === null): ?>
                                                        <button type="submit" name="action" value="appoint_ambassador" class="btn btn-sm btn-outline-success" onclick="return confirm(<?= htmlspecialchars(json_encode(t('appoint_ambassador_confirmation')), ENT_QUOTES, 'UTF-8') ?>);"><?= t('appoint_ambassador') ?></button>
                                                    <?php endif; ?>
                                                    <button type="submit" name="action" value="remove_member" class="btn btn-sm btn-outline-danger" onclick="return confirm(<?= htmlspecialchars(json_encode(t('remove_member_confirmation')), ENT_QUOTES, 'UTF-8') ?>);"><?= t('remove_member') ?></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <small class="text-muted d-block p-2"><?= t('members_help') ?></small>
                        </div>
                    </div>
                </div>
            </div>
            <div class="accordion mb-4" id="privacyAccordion">
                <div class="accordion-item">
                    <h2 class="accordion-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapsePrivacy" aria-expanded="false" aria-controls="collapsePrivacy">
                            <?= t('promotion_privacy') ?>
                        </button>
                    </h2>
                    <div id="collapsePrivacy" class="accordion-collapse collapse">
                        <div class="accordion-body">
                            <form method="POST" id="privacy">
                                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <input type="hidden" name="action" value="update_privacy">
                                <?php $privacyPromotion = $promo; require 'utils/promotion_privacy_fields.php'; ?>
                                <button type="submit" class="btn btn-success"><?= t('save') ?></button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div class="accordion mt-4" id="pendingFilesAccordion">
                <div class="accordion-item">
                    <h2 class="accordion-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapsePendingFiles" aria-expanded="false" aria-controls="collapsePendingFiles">
                            <?= t('files_pending') ?> (<?= count($pending_files) ?>)
                        </button>
                    </h2>
                    <div id="collapsePendingFiles" class="accordion-collapse collapse">
                        <div class="accordion-body p-0">
                            <?php if (empty($pending_files)): ?>
                                <p class="text-muted p-3 mb-0"><?= t('no_files_pending') ?></p>
                            <?php else: ?>
                                <table class="table table-hover mb-0 sortable">
                                    <thead class="table-light">
                                    <tr>
                                        <th data-sort="text"><?= t('file') ?></th>
                                        <th data-sort="text"><?= t('author') ?></th>
                                        <th><?= t('action') ?></th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($pending_files as $pf): ?>
                                        <tr>
                                            <td class="align-middle" data-sort-value="<?= htmlspecialchars($pf['original_name']) ?>">
                                                <div class="small text-muted"><?= htmlspecialchars(html_entity_decode($pf['path'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></div>
                                                <b><?= htmlspecialchars($pf['original_name']) ?></b>
                                            </td>
                                            <td class="align-middle"><?= htmlspecialchars($pf['uploader_email'] ?? t('deleted_user')) ?></td>
                                            <td class="align-middle">
                                                <a href="view.php?id=<?= $pf['id'] ?>" target="_blank" class="btn btn-sm btn-outline-info me-2"><?= t('preview') ?></a>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="hidden" name="file_id" value="<?= $pf['id'] ?>">
                                                    <button type="submit" name="file_action" value="approve" class="btn btn-sm btn-success"><?= t('approve') ?></button>
                                                    <button type="submit" name="file_action" value="reject" class="btn btn-sm btn-danger"><?= t('reject') ?></button>
                                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                </form>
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
            <div class="accordion mt-4" id="announcementAccordion">
                <div class="accordion-item">
                    <h2 class="accordion-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#collapseAnnouncement" aria-expanded="false" aria-controls="collapseAnnouncement">
                            <?= t('announcement') ?>
                        </button>
                    </h2>
                    <div id="collapseAnnouncement" class="accordion-collapse collapse">
                        <div class="accordion-body p-0">
                            <?php
                            $announcement = $promotionRepository->getAnnouncementDetails($promotionId);
                            ?>

                            <form method="post">
                                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <div class="mb-3">
                                    <label for="announcementText" class="form-label"><?= t('announcement_text') ?></label>
                                    <textarea class="form-control" id="announcementText" name="announcement_text" rows="3"><?= htmlspecialchars(html_entity_decode($announcement['announcement_text'] ?? '', ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></textarea>
                                </div>
                                <div class="form-check mb-3">
                                    <input type="hidden" name="announcement_enabled" value="0">
                                    <input class="form-check-input" type="checkbox" id="announcementEnabled" name="announcement_enabled" value="1" <?= !empty($announcement['announcement_enabled']) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="announcementEnabled"><?= t('announcement_enabled') ?></label>
                                </div>
                                <button type="submit" class="btn btn-success"><?= t('save') ?></button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card shadow-sm mt-4">
                <div class="card-header bg-white fw-bold" id="folderHeader">
                    <div class="d-flex justify-content-between align-items-center">
                        <span><?= t('folders') ?></span>
                        <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#createFolderModal"><?= t('create_folder') ?></button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <table class="table table-hover mb-0 sortable" id="folderTable">
                        <thead class="table-light">
                        <tr>
                            <th data-sort="text"><?= t('name') ?></th>
                            <th data-sort="number"><?= t('number_of_files') ?></th>
                            <th data-sort="date"><?= t('created_at') ?></th>
                            <th><?= t('action') ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="createFolderModal" tabindex="-1" aria-labelledby="createFolderModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="createFolderForm" method="POST">
                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                <div class="modal-header">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <h5 class="modal-title" id="createFolderModalLabel"><?= t('new_folder') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('cancel') ?>"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="folderNameInput" class="form-label"><?= t('folder_name') ?></label>
                        <input type="text" class="form-control" id="folderNameInput" name="folder_name" required>
                    </div>
                    <input type="hidden" name="action" value="create_folder">
                    <input type="hidden" name="parent_id" value="">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <button type="submit" class="btn btn-success"><?= t('create_folder') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="deleteForm" method="POST">
                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                <div class="modal-header">
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <h5 class="modal-title" id="deleteModalLabel"><?= t('delete_item') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('cancel') ?>"></button>
                </div>
                <div class="modal-body">
                    <p><?= t('delete_confirmation') ?></p>
                    <input type="hidden" id="deleteAction" name="action" value="delete_folder">
                    <input type="hidden" name="element_id" value="">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <button type="submit" class="btn btn-danger"><?= t('delete') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<div class="modal fade" id="renameFileModal" tabindex="-1" aria-labelledby="renameFileModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="renameFileForm" method="POST">
                <input type="hidden" name="promotion_id" value="<?= htmlspecialchars($promotionId, ENT_QUOTES, 'UTF-8') ?>">
                <div class="modal-header">
                    <h5 class="modal-title" id="renameFileModalLabel"><?= t('rename_file') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= t('cancel') ?>"></button>
                </div>
                <div class="modal-body">
                    <label for="renameFileName" class="form-label"><?= t('file_name') ?></label>
                    <input type="text" class="form-control" id="renameFileName" name="original_name" maxlength="255" required>
                    <input type="hidden" name="action" value="rename_file">
                    <input type="hidden" id="renameFileId" name="element_id">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('cancel') ?></button>
                    <button type="submit" class="btn btn-success"><?= t('save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/table-sort.js"></script>
<script>
    const locale = <?= json_encode(locale()) ?>;
    const promotionId = <?= json_encode($promotionId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const labels = <?= json_encode([
        'back' => t('back'),
        'delete' => t('delete'),
        'view' => t('view'),
        'edit' => t('edit_item'),
        'emptyFolder' => t('empty_folder'),
        'createFolderIn' => t('create_folder_in'),
        'root' => t('root'),
        'error' => t('generic_error'),
    ]) ?>;

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[char]));
    const decodeHtmlEntities = value => {
        const textarea = document.createElement('textarea');
        textarea.innerHTML = String(value ?? '');
        return textarea.value;
    };
    // Folder names and paths are stored already HTML-encoded (see FileRepository::createFolder): escaping them again
    // here keeps the page safe even if one was stored as is.
    const escapeStored = value => escapeHtml(decodeHtmlEntities(value));

    const timestamp = value => {
        const time = value ? new Date(value).getTime() : NaN;
        return Number.isNaN(time) ? '' : time;
    };

    function openFolder(folderId) {
        fetch(`ambassador.php?promotion=${encodeURIComponent(promotionId)}&folderId=${encodeURIComponent(folderId)}`)
            .then(response => response.json())
            .then(data => {
                const rows = [];
                let hasContent = false;
                const currentFolder = data.folder;

                if (currentFolder) {
                    const previousFolderId = currentFolder.parent_id !== null ? currentFolder.parent_id : 'null';
                    rows.push(`
                        <tr data-sort-pinned>
                            <td>
                                <button class="btn btn-sm btn-link p-0 text-decoration-none" data-action="open-folder" data-id="${escapeHtml(previousFolderId)}">
                                    📁.. / ${labels.back}
                                </button>
                            </td>
                            <td></td>
                            <td></td>
                            <td></td>
                        </tr>
                    `);
                }

                if (data.folders && data.folders.length) {
                    hasContent = true;
                    data.folders.forEach(folder => {
                        rows.push(`
                            <tr data-sort-group="0">
                                <td data-sort-value="${escapeStored(folder.name)}">
                                    <button class="btn btn-sm btn-link p-0 text-decoration-none fw-bold" data-action="open-folder" data-id="${escapeHtml(folder.id)}">
                                        📁 ${escapeStored(folder.name)}
                                    </button>
                                </td>
                                <td>${Number(folder.file_count) || 0}</td>
                                <td data-sort-value="${timestamp(folder.created_at)}">${folder.created_at ? new Date(folder.created_at).toLocaleString(locale) : ''}</td>
                                <td>
                                    <button class="btn btn-sm btn-outline-danger" data-action="delete-folder" data-id="${escapeHtml(folder.id)}">${labels.delete}</button>
                                </td>
                            </tr>
                        `);
                    });
                }

                if (data.files && data.files.length) {
                    hasContent = true;
                    data.files.forEach(file => {
                        rows.push(`
                            <tr data-sort-group="1">
                                <td data-sort-value="${escapeHtml(file.original_name)}">📄 ${escapeHtml(file.original_name)}</td>
                                <td></td>
                                <td data-sort-value="${timestamp(file.created_at)}">${file.created_at ? new Date(file.created_at).toLocaleString(locale) : ''}</td>
                                <td><a href="view.php?id=${escapeHtml(encodeURIComponent(file.id))}" target="_blank" class="btn btn-sm btn-outline-info">${labels.view}</a><button class="btn btn-sm btn-outline-warning" data-action="edit-file" data-id="${escapeHtml(file.id)}" data-name="${escapeHtml(file.original_name)}">${labels.edit}</button><button class="btn btn-sm btn-outline-danger" data-action="delete-file" data-id="${escapeHtml(file.id)}">${labels.delete}</button></td>
                            </tr>
                        `);
                    });
                }

                if (!hasContent) {
                    rows.push(`<tr><td colspan="4" class="text-center text-muted py-3">${labels.emptyFolder}</td></tr>`);
                }

                document.querySelector('#folderTable tbody').innerHTML = rows.join('');
                let button = document.querySelector('#folderHeader button');
                button.textContent = labels.createFolderIn.replace(
                    '%name%',
                    currentFolder ? decodeHtmlEntities(currentFolder.name) : labels.root
                );
                document.querySelector('#createFolderForm input[name="parent_id"]').value = folderId ?? 'null';
            })
            .catch(error => console.error(labels.error, error));
    }

    function deleteFolder(folderId) {
        document.querySelector('#deleteForm input[name="element_id"]').value = folderId;
        document.querySelector('#deleteForm input[name="action"]').value = 'delete_folder';
        new bootstrap.Modal(document.getElementById('deleteModal')).show();
    }

    function deleteFile(fileId) {
        document.querySelector('#deleteForm input[name="element_id"]').value = fileId;
        document.querySelector('#deleteForm input[name="action"]').value = 'delete_file';
        new bootstrap.Modal(document.getElementById('deleteModal')).show();
    }

    function editFile(fileId, fileName) {
        document.getElementById('renameFileId').value = fileId;
        document.getElementById('renameFileName').value = fileName;
        new bootstrap.Modal(document.getElementById('renameFileModal')).show();
    }

    document.querySelector('#folderTable tbody').addEventListener('click', event => {
        const button = event.target.closest('[data-action]');
        if (!button) {
            return;
        }
        const handlers = {
            'open-folder': () => openFolder(button.dataset.id),
            'delete-folder': () => deleteFolder(button.dataset.id),
            'delete-file': () => deleteFile(button.dataset.id),
            'edit-file': () => editFile(button.dataset.id, button.dataset.name),
        };
        handlers[button.dataset.action]?.();
    });

    document.addEventListener('DOMContentLoaded', function () {
        openFolder(null);
    });
</script>
</body>
</html>
