<?php

use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/emailTemplates/join_request_received.php';
require_once __DIR__ . '/emailTemplates/join_request_accepted.php';
require_once __DIR__ . '/emailTemplates/join_request_declined.php';

/*
 * Emails about requests to join a promotion. One Mailer per message: Mailer::sendMail() adds its recipient
 * to the ones already set.
 */

/** Tells the promotion's ambassadors that $requesterId asked to join, at most once an hour per promotion. */
function notifyJoinRequest(string $promotionId, string $requesterId): void
{
    $promotions = new PromotionRepository();
    $requester = (new UserRepository())->getUserDetails($requesterId);
    if ($requester === null || !$promotions->claimJoinRequestNotification($promotionId)) {
        return;
    }
    $template = joinRequestReceivedEmailTemplate(
        joinRequestPromotionName($promotionId),
        html_entity_decode((string) $requester['email'], ENT_QUOTES, 'UTF-8'),
        rtrim(APP_BASE_URL, '/') . '/ambassador.php?promotion=' . urlencode($promotionId)
    );
    foreach ((new MembershipRepository())->ambassadorEmails($promotionId) as $email) {
        (new Mailer())->sendMail(html_entity_decode($email, ENT_QUOTES, 'UTF-8'), $template['subject'], $template['body']);
    }
}

function notifyJoinRequestAccepted(string $promotionId, string $requesterId): void
{
    joinRequestMail($requesterId, joinRequestAcceptedEmailTemplate(
        joinRequestPromotionName($promotionId),
        rtrim(APP_BASE_URL, '/') . '/student.php?promotion=' . urlencode($promotionId)
    ));
}

function notifyJoinRequestDeclined(string $promotionId, string $requesterId, string $message): void
{
    joinRequestMail($requesterId, joinRequestDeclinedEmailTemplate(joinRequestPromotionName($promotionId), $message, JoinRequestRepository::REFUSAL_DELAY_DAYS));
}

function joinRequestPromotionName(string $promotionId): string
{
    return html_entity_decode((string) ((new PromotionRepository())->getPromotionDetails($promotionId)['name'] ?? ''), ENT_QUOTES, 'UTF-8');
}

/** @param array{subject: string, body: string} $template */
function joinRequestMail(string $userId, array $template): void
{
    $account = (new UserRepository())->getUserDetails($userId);
    if ($account !== null) {
        (new Mailer())->sendMail(html_entity_decode((string) $account['email'], ENT_QUOTES, 'UTF-8'), $template['subject'], $template['body']);
    }
}
