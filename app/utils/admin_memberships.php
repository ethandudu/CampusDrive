<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once __DIR__ . '/emails.php';
require_once __DIR__ . '/ambassador_notifications.php';

/*
 * Administrator operations on memberships, used by admin_promotion.php and admin_users.php: each one changes
 * the membership (MembershipRepository::*ForAdmin, which throw InvalidArgumentException on refusal) and then
 * tells the people concerned by email. Each change is logged under the signed-in administrator.
 */

function adminAddMember(string $promotionId, string $userId, string $role): void
{
    (new MembershipRepository())->addMemberForAdmin($promotionId, $userId, $role);
    (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ADDED, adminMembershipActor(), $promotionId, $userId, $role);
    if ($role === MembershipRepository::ROLE_AMBASSADOR) {
        notifyAmbassadorAppointment($promotionId, $userId, null);
        return;
    }
    sendUserEmail((new UserRepository())->getUserDetails($userId), 'membership_added', [
        'promotion' => adminMembershipPromotionName($promotionId),
        'link' => rtrim(APP_BASE_URL, '/') . '/student.php?promotion=' . urlencode($promotionId),
    ]);
}

function adminSetRole(string $promotionId, string $userId, string $role): void
{
    $memberships = new MembershipRepository();
    $previous = $memberships->getRole($promotionId, $userId);
    $memberships->setRoleForAdmin($promotionId, $userId, $role);
    if ($previous === $role) {
        return;
    }
    (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_ROLE_CHANGED, adminMembershipActor(), $promotionId, $userId, $role);
    if ($role === MembershipRepository::ROLE_AMBASSADOR) {
        notifyAmbassadorAppointment($promotionId, $userId, null);
    } else {
        sendUserEmail((new UserRepository())->getUserDetails($userId), 'ambassador_role_removed', ['promotion' => adminMembershipPromotionName($promotionId)]);
    }
}

function adminRemoveMember(string $promotionId, string $userId): void
{
    (new MembershipRepository())->removeMemberForAdmin($promotionId, $userId);
    (new LogRepository())->logMembership(LogRepository::ACTION_MEMBERSHIP_REMOVED, adminMembershipActor(), $promotionId, $userId);
    sendUserEmail((new UserRepository())->getUserDetails($userId), 'membership_removed',
        ['promotion' => adminMembershipPromotionName($promotionId), 'byAdministrator' => true]);
}

function adminMembershipActor(): ?string
{
    return isset($_SESSION['user_id']) ? (string) $_SESSION['user_id'] : null;
}

function adminMembershipPromotionName(string $promotionId): string
{
    return html_entity_decode((string) ((new PromotionRepository())->getPromotionDetails($promotionId)['name'] ?? ''), ENT_QUOTES, 'UTF-8');
}
