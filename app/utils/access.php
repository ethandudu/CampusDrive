<?php

use CampusDrive\Infrastructure\Security\PromotionAccess;
use CampusDrive\Infrastructure\Security\PromotionAccessDenied;

require_once __DIR__ . '/session.php';

/**
 * Page guards for the promotion areas. Each one ends the request with a redirection when access is refused:
 *  - not signed in: login page;
 *  - no such promotion, or not a member of it: student.php, which opens one of the user's promotions or the hub;
 *  - promotion still waiting for approval: the hub;
 *  - member but not ambassador: the student area of that promotion.
 *
 * Pass the promotion from the request: $_GET['promotion'] for a page, the hidden promotion_id field of a form.
 */

/**
 * @return array{promotion: array<string, mixed>, role: string}
 */
function requirePromotionMember(mixed $promotionId): array
{
    return guardPromotionAccess(static fn(PromotionAccess $access, string $userId): array => $access->member($userId, $promotionId));
}

/**
 * @return array{promotion: array<string, mixed>, role: string}
 */
function requirePromotionAmbassador(mixed $promotionId): array
{
    return guardPromotionAccess(static fn(PromotionAccess $access, string $userId): array => $access->ambassador($userId, $promotionId));
}

/**
 * @param callable(PromotionAccess, string): array{promotion: array<string, mixed>, role: string} $check
 * @return array{promotion: array<string, mixed>, role: string}
 */
function guardPromotionAccess(callable $check): array
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
    try {
        return $check(new PromotionAccess(), (string) $_SESSION['user_id']);
    } catch (PromotionAccessDenied $denied) {
        header('Location: ' . promotionAccessRedirect($denied));
        exit;
    }
}

function promotionAccessRedirect(PromotionAccessDenied $denied): string
{
    return match ($denied->reason()) {
        PromotionAccessDenied::INACTIVE => 'discover.php?error=promotion_inactive',
        PromotionAccessDenied::NOT_AMBASSADOR => 'student.php?promotion=' . urlencode((string) $denied->promotionId),
        default => 'student.php',
    };
}
