<?php

namespace CampusDrive\Infrastructure\Database;

use InvalidArgumentException;
use PDOException;

/**
 * Requests to join a promotion whose join policy is 'request' (join_requests).
 *
 * One row per account and promotion: a new request reuses the row of an earlier one. A request waits
 * ('pending') until an ambassador accepts ('approved') or declines it ('rejected'), the account cancels it
 * (the row is deleted), or the account joins the promotion another way (MembershipRepository::addMember
 * closes it as approved). After a refusal, the account must wait REFUSAL_DELAY_DAYS before asking again.
 */
final class JoinRequestRepository extends DatabaseRepository
{
    public const REFUSAL_DELAY_DAYS = 7;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    /**
     * @throws InvalidArgumentException 'join_not_allowed', 'already_member', 'join_request_pending' or
     *                                   'join_request_too_soon'
     */
    public function request(string $promotionId, string $userId): void
    {
        $memberships = new MembershipRepository($this->connection());
        $memberships->assertHubPromotion($promotionId, $userId, PromotionRepository::JOIN_REQUEST);
        if ($memberships->isMember($promotionId, $userId)) {
            throw new InvalidArgumentException('already_member');
        }
        $current = $this->find($promotionId, $userId);
        if ($current === null) {
            try {
                $this->connection()->prepare('INSERT INTO join_requests (promotion_id, user_id) VALUES (?, ?)')
                    ->execute([$promotionId, $userId]);
                return;
            } catch (PDOException $e) {
                // Two clicks at once: the other one created the request.
                if ($e->getCode() === '23000') {
                    throw new InvalidArgumentException('join_request_pending');
                }
                throw $e;
            }
        }
        if ($current['status'] === self::STATUS_PENDING) {
            throw new InvalidArgumentException('join_request_pending');
        }
        if ($current['status'] === self::STATUS_REJECTED && $current['can_ask_again_at'] !== null) {
            throw new InvalidArgumentException('join_request_too_soon');
        }
        // An earlier request, accepted (the account has left since) or declined long enough ago.
        $this->connection()->prepare(
            "UPDATE join_requests SET status = 'pending', created_at = CURRENT_TIMESTAMP, decided_at = NULL, decided_by = NULL
             WHERE promotion_id = ? AND user_id = ? AND status <> 'pending'"
        )->execute([$promotionId, $userId]);
    }

    /** The waiting requests of a promotion, oldest first: user_id, email (as stored), created_at. */
    public function listPending(string $promotionId): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT r.user_id, u.email, r.created_at FROM join_requests r JOIN users u ON u.id = r.user_id
             WHERE r.promotion_id = ? AND r.status = 'pending' ORDER BY r.created_at, u.email"
        );
        $stmt->execute([$promotionId]);
        return $stmt->fetchAll();
    }

    /** @return array<string, int> the number of waiting requests of each promotion $userId leads, by promotion id */
    public function countPendingForAmbassador(string $userId): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT r.promotion_id, COUNT(*) AS waiting FROM join_requests r
             JOIN promotion_members m ON m.promotion_id = r.promotion_id AND m.user_id = ? AND m.role = 'ambassador'
             WHERE r.status = 'pending' GROUP BY r.promotion_id"
        );
        $stmt->execute([$userId]);
        return array_map('intval', array_column($stmt->fetchAll(), 'waiting', 'promotion_id'));
    }

    /**
     * An ambassador accepts a waiting request: the account becomes a member. The promotion's settings may
     * have changed since (decision of the ambassadors), but the account must still belong to its university.
     *
     * @throws InvalidArgumentException 'join_request_missing' or 'join_request_other_university'
     */
    public function accept(string $promotionId, string $userId, string $deciderId): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $stmt = $connection->prepare(
                "SELECT u.email, p.university_id FROM join_requests r
                 JOIN users u ON u.id = r.user_id JOIN promotions p ON p.id = r.promotion_id
                 WHERE r.promotion_id = ? AND r.user_id = ? AND r.status = 'pending' FOR UPDATE"
            );
            $stmt->execute([$promotionId, $userId]);
            $request = $stmt->fetch();
            if ($request === false) {
                throw new InvalidArgumentException('join_request_missing');
            }
            $university = (new UniversityRepository($connection))->findByEmail(html_entity_decode((string) $request['email'], ENT_QUOTES, 'UTF-8'));
            if ($university === null || (string) $university['id'] !== (string) $request['university_id']) {
                throw new InvalidArgumentException('join_request_other_university');
            }
            $this->decide($promotionId, $userId, self::STATUS_APPROVED, $deciderId);
            (new MembershipRepository($connection))->addMember($promotionId, $userId);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /** @throws InvalidArgumentException 'join_request_missing' */
    public function reject(string $promotionId, string $userId, string $deciderId): void
    {
        if (!$this->decide($promotionId, $userId, self::STATUS_REJECTED, $deciderId)) {
            throw new InvalidArgumentException('join_request_missing');
        }
    }

    private function decide(string $promotionId, string $userId, string $status, string $deciderId): bool
    {
        $stmt = $this->connection()->prepare(
            "UPDATE join_requests SET status = ?, decided_at = CURRENT_TIMESTAMP, decided_by = ?
             WHERE promotion_id = ? AND user_id = ? AND status = 'pending'"
        );
        $stmt->execute([$status, $deciderId, $promotionId, $userId]);
        return $stmt->rowCount() === 1;
    }

    /** Withdraws a waiting request. @return bool false if there was none. */
    public function cancel(string $promotionId, string $userId): bool
    {
        $stmt = $this->connection()->prepare("DELETE FROM join_requests WHERE promotion_id = ? AND user_id = ? AND status = 'pending'");
        $stmt->execute([$promotionId, $userId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The account's request for a promotion: status, created_at, decided_at, and can_ask_again_at (the end of
     * the waiting time after a recent refusal, otherwise null). Null if it never asked.
     */
    public function find(string $promotionId, string $userId): ?array
    {
        $stmt = $this->connection()->prepare(self::SELECT . ' WHERE promotion_id = ? AND user_id = ?');
        $stmt->execute([$promotionId, $userId]);
        return $stmt->fetch() ?: null;
    }

    /** @return array<string, array> the account's requests, by promotion id (same fields as find()). */
    public function forUser(string $userId): array
    {
        $stmt = $this->connection()->prepare(self::SELECT . ' WHERE user_id = ?');
        $stmt->execute([$userId]);
        $requests = [];
        foreach ($stmt->fetchAll() as $row) {
            $requests[(string) $row['promotion_id']] = $row;
        }
        return $requests;
    }

    private const SELECT = "SELECT promotion_id, status, created_at, decided_at,
            CASE WHEN status = 'rejected' AND decided_at > NOW() - INTERVAL " . self::REFUSAL_DELAY_DAYS . " DAY
                 THEN decided_at + INTERVAL " . self::REFUSAL_DELAY_DAYS . " DAY END AS can_ask_again_at
        FROM join_requests";
}
