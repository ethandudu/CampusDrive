<?php

namespace CampusDrive\Infrastructure\Security;

use RuntimeException;

final class PromotionAccessDenied extends RuntimeException
{
    public const MISSING = 'promotion_missing';
    public const INACTIVE = 'promotion_inactive';
    public const NOT_AMBASSADOR = 'not_ambassador';

    /**
     * @param string|null $promotionId the promotion, once the user is known to belong to it
     */
    public function __construct(string $reason, public readonly ?string $promotionId = null)
    {
        parent::__construct($reason);
    }

    public function reason(): string
    {
        return $this->getMessage();
    }
}
