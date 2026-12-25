<?php

use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once __DIR__ . '/emails.php';

/* Emails about requests to join a promotion. */

/** Tells the promotion's ambassadors that $requesterId asked to join, at most once an hour per promotion. */
function notifyJoinRequest(string $promotionId, string $requesterId): void
{
    $promotions = new PromotionRepository();
    $requester = (new UserRepository())->getUserDetails($requesterId);
    if ($requester === null || !$promotions->claimJoinRequestNotification($promotionId)) {
        return;
    }
    $data = [
        'promotion' => joinRequestPromotionName($promotionId),
        'requester' => html_entity_decode((string) $requester['email'], ENT_QUOTES, 'UTF-8'),
        'link' => rtrim(APP_BASE_URL, '/') . '/ambassador.php?promotion=' . urlencode($promotionId),
    ];
    foreach ((new MembershipRepository())->ambassadorAccounts($promotionId) as $ambassador) {
        sendUserEmail($ambassador, 'join_request_received', $data);
    }
}

function notifyJoinRequestAccepted(string $promotionId, string $requesterId): void
{
    sendUserEmail((new UserRepository())->getUserDetails($requesterId), 'join_request_accepted', [
        'promotion' => joinRequestPromotionName($promotionId),
        'link' => rtrim(APP_BASE_URL, '/') . '/student.php?promotion=' . urlencode($promotionId),
    ]);
}

function notifyJoinRequestDeclined(string $promotionId, string $requesterId, string $message): void
{
    sendUserEmail((new UserRepository())->getUserDetails($requesterId), 'join_request_declined',
        ['promotion' => joinRequestPromotionName($promotionId), 'message' => $message, 'days' => JoinRequestRepository::REFUSAL_DELAY_DAYS]);
}

function joinRequestPromotionName(string $promotionId): string
{
    return html_entity_decode((string) ((new PromotionRepository())->getPromotionDetails($promotionId)['name'] ?? ''), ENT_QUOTES, 'UTF-8');
}
