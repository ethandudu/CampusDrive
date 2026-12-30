<?php

namespace CampusDrive\Infrastructure\Security;

use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use PDO;

/**
 * Checks that a user may act in a promotion.
 *
 * The promotion always comes from the request (form field or URL) and the membership is read from the
 * database on every check, never from the session: with two tabs open on two promotions, each request acts on
 * the promotion it names, and a membership removed meanwhile is refused at once.
 */
final class PromotionAccess
{
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private MembershipRepository $memberships;
    private PromotionRepository $promotions;

    public function __construct(?PDO $connection = null)
    {
        $this->memberships = new MembershipRepository($connection);
        $this->promotions = new PromotionRepository($connection);
    }

    /**
     * @param mixed $promotionId the raw value from the request
     * @return array{promotion: array<string, mixed>, role: string}
     * @throws PromotionAccessDenied 'promotion_missing' (no such promotion, or the user does not belong to it: the
     *                               two are not told apart) or 'promotion_inactive' (still waiting for approval)
     */
    public function member(string $userId, mixed $promotionId, bool $requireActive = true): array
    {
        if (!is_string($promotionId) || preg_match(self::UUID_PATTERN, $promotionId) !== 1) {
            throw new PromotionAccessDenied(PromotionAccessDenied::MISSING);
        }
        $role = $this->memberships->getRole($promotionId, $userId);
        $promotion = $role === null ? null : $this->promotions->getPromotionDetails($promotionId);
        if ($promotion === null) {
            throw new PromotionAccessDenied(PromotionAccessDenied::MISSING);
        }
        if ($requireActive && $promotion['status'] !== 'active') {
            throw new PromotionAccessDenied(PromotionAccessDenied::INACTIVE, (string) $promotion['id']);
        }
        return ['promotion' => $promotion, 'role' => $role];
    }

    /**
     * @param mixed $promotionId the raw value from the request
     * @return array{promotion: array<string, mixed>, role: string}
     * @throws PromotionAccessDenied as member(), or 'not_ambassador'
     */
    public function ambassador(string $userId, mixed $promotionId, bool $requireActive = true): array
    {
        $access = $this->member($userId, $promotionId, $requireActive);
        if ($access['role'] !== MembershipRepository::ROLE_AMBASSADOR) {
            throw new PromotionAccessDenied(PromotionAccessDenied::NOT_AMBASSADOR, (string) $access['promotion']['id']);
        }
        return $access;
    }
}
