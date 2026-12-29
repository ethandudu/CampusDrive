<?php

namespace CampusDrive\Infrastructure\Database;

use InvalidArgumentException;

/**
 * Who belongs to which promotion, and with which role (promotion_members).
 *
 * A user can belong to several promotions, as a member or as an ambassador of each. A promotion keeps at
 * least one ambassador: the last one can neither leave it nor lose the role.
 */
final class MembershipRepository extends DatabaseRepository
{
    public const ROLE_MEMBER = 'member';
    public const ROLE_AMBASSADOR = 'ambassador';
    private const ROLES = [self::ROLE_MEMBER, self::ROLE_AMBASSADOR];

    /**
     * @return 'member'|'ambassador'|null null if the user does not belong to the promotion
     */
    public function getRole(string $promotionId, string $userId): ?string
    {
        $stmt = $this->connection()->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $stmt->execute([$promotionId, $userId]);
        $role = $stmt->fetchColumn();
        return is_string($role) ? $role : null;
    }

    public function isMember(string $promotionId, string $userId): bool
    {
        return $this->getRole($promotionId, $userId) !== null;
    }

    public function isAmbassador(string $promotionId, string $userId): bool
    {
        return $this->getRole($promotionId, $userId) === self::ROLE_AMBASSADOR;
    }

    /**
     * Promotions of a user, by name.
     *
     * @return list<array{id: string, name: string, status: string, university_id: string, role: string, joined_at: string}>
     */
    public function listForUser(string $userId): array
    {
        $stmt = $this->connection()->prepare(
            'SELECT p.id, p.name, p.status, p.university_id, m.role, m.created_at AS joined_at
             FROM promotion_members m
             JOIN promotions p ON p.id = m.promotion_id
             WHERE m.user_id = ?
             ORDER BY p.name, p.id'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /**
     * Members of a promotion, ambassadors first, then by email.
     *
     * @return list<array{id: string, email: string, activation_token: ?string, role: string, joined_at: string}>
     */
    public function listMembers(string $promotionId): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT u.id, u.email, u.activation_token, m.role, m.created_at AS joined_at
             FROM promotion_members m
             JOIN users u ON u.id = m.user_id
             WHERE m.promotion_id = ?
             ORDER BY m.role = 'ambassador' DESC, u.email"
        );
        $stmt->execute([$promotionId]);
        return $stmt->fetchAll();
    }

    /**
     * The promotion's ambassadors, except the given users: what it takes to write to them.
     *
     * @param list<string> $exceptUserIds
     * @return list<array{id: string, email: string, language: string}>
     */
    public function ambassadorAccounts(string $promotionId, array $exceptUserIds = []): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT u.id, u.email, u.language FROM promotion_members m JOIN users u ON u.id = m.user_id
             WHERE m.promotion_id = ? AND m.role = 'ambassador' ORDER BY u.email"
        );
        $stmt->execute([$promotionId]);
        return array_values(array_filter($stmt->fetchAll(), static fn(array $row): bool => !in_array((string) $row['id'], $exceptUserIds, true)));
    }

    public function countAmbassadors(string $promotionId): int
    {
        $stmt = $this->connection()->prepare("SELECT COUNT(*) FROM promotion_members WHERE promotion_id = ? AND role = 'ambassador'");
        $stmt->execute([$promotionId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Promotions in which the user is the only ambassador: they cannot leave them, nor delete their account,
     * until another ambassador is named.
     *
     * @return list<string> promotion ids
     */
    public function promotionsWhereLastAmbassador(string $userId): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT m.promotion_id
             FROM promotion_members m
             WHERE m.user_id = ? AND m.role = 'ambassador'
               AND NOT EXISTS (
                   SELECT 1 FROM promotion_members o
                   WHERE o.promotion_id = m.promotion_id AND o.role = 'ambassador' AND o.user_id <> m.user_id
               )"
        );
        $stmt->execute([$userId]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Adds a user to a promotion. A user who already belongs to it keeps their role. A request of theirs to
     * join it, still waiting, is closed as approved: they are in, whichever way they came. A promotion that
     * was empty no longer is: its deletion (RetentionRepository) is called off.
     *
     * @return bool true if the user was added, false if they already belonged to the promotion
     * @throws InvalidArgumentException 'invalid_membership_role'
     */
    public function addMember(string $promotionId, string $userId, string $role = self::ROLE_MEMBER): bool
    {
        self::assertRole($role);
        $stmt = $this->connection()->prepare('INSERT IGNORE INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $stmt->execute([$promotionId, $userId, $role]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        $this->connection()->prepare(
            "UPDATE join_requests SET status = 'approved', decided_at = CURRENT_TIMESTAMP
             WHERE promotion_id = ? AND user_id = ? AND status = 'pending'"
        )->execute([$promotionId, $userId]);
        // Read first: an update on every arrival could deadlock two people joining at the same time.
        $empty = $this->connection()->prepare('SELECT 1 FROM promotions WHERE id = ? AND empty_since IS NOT NULL');
        $empty->execute([$promotionId]);
        if ($empty->fetchColumn() !== false) {
            $this->connection()->prepare('UPDATE promotions SET empty_since = NULL WHERE id = ?')->execute([$promotionId]);
        }
        return true;
    }

    /**
     * Joins an open promotion from the hub, as a member. The server checks again what the hub showed: the
     * promotion is active, visible, open, and of the university of the account's address.
     *
     * @throws InvalidArgumentException 'join_not_allowed' or 'already_member'
     */
    public function joinOpenPromotion(string $promotionId, string $userId): void
    {
        $this->assertHubPromotion($promotionId, $userId, 'open');
        if (!$this->addMember($promotionId, $userId)) {
            throw new InvalidArgumentException('already_member');
        }
    }

    /**
     * Checks that the hub offers $promotionId to $userId with this join policy.
     *
     * @throws InvalidArgumentException 'join_not_allowed'
     */
    public function assertHubPromotion(string $promotionId, string $userId, string $joinPolicy): void
    {
        $stmt = $this->connection()->prepare('SELECT university_id, status, visibility, join_policy FROM promotions WHERE id = ?');
        $stmt->execute([$promotionId]);
        $promotion = $stmt->fetch();
        $user = $this->account($userId);
        if ($promotion === false || $user === null || $promotion['status'] !== 'active'
            || $promotion['visibility'] !== 'visible' || $promotion['join_policy'] !== $joinPolicy) {
            throw new InvalidArgumentException('join_not_allowed');
        }
        $university = (new UniversityRepository($this->connection()))
            ->findByEmail(html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8'));
        if ($university === null || (string) $university['id'] !== (string) $promotion['university_id']) {
            throw new InvalidArgumentException('join_not_allowed');
        }
    }

    /**
     * Changes the role of a member.
     *
     * @throws InvalidArgumentException 'invalid_membership_role', 'membership_missing' or 'last_ambassador'
     */
    public function setRole(string $promotionId, string $userId, string $role): void
    {
        $this->changeRole($promotionId, $userId, $role, activeOnly: false);
    }

    /**
     * Adds an existing account to a promotion at an administrator's request, without invitation. As for an
     * invitation, the account's address must belong to the promotion's university; an ambassador must have
     * activated their address.
     *
     * @throws InvalidArgumentException 'invalid_membership_role', 'admin_record_missing',
     *                                   'admin_member_other_university', 'admin_member_not_activated'
     *                                   or 'admin_already_member'
     */
    public function addMemberForAdmin(string $promotionId, string $userId, string $role): void
    {
        self::assertRole($role);
        $stmt = $this->connection()->prepare('SELECT university_id FROM promotions WHERE id = ?');
        $stmt->execute([$promotionId]);
        $promotionUniversity = $stmt->fetchColumn();
        $user = $this->account($userId);
        if ($promotionUniversity === false || $user === null) {
            throw new InvalidArgumentException('admin_record_missing');
        }
        $university = (new UniversityRepository($this->connection()))
            ->findByEmail(html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8'));
        if ($university === null || (string) $university['id'] !== (string) $promotionUniversity) {
            throw new InvalidArgumentException('admin_member_other_university');
        }
        if ($role === self::ROLE_AMBASSADOR && $user['activation_token'] !== null) {
            throw new InvalidArgumentException('admin_member_not_activated');
        }
        if (!$this->addMember($promotionId, $userId, $role)) {
            throw new InvalidArgumentException('admin_already_member');
        }
    }

    /**
     * Changes a member's role at an administrator's request: unlike an ambassador, an administrator can take
     * the role away from an ambassador. An active promotion keeps at least one ambassador; a pending one may
     * lose its last one (its approval is then refused).
     *
     * @throws InvalidArgumentException 'invalid_membership_role', 'membership_missing', 'last_ambassador'
     *                                   or 'admin_member_not_activated'
     */
    public function setRoleForAdmin(string $promotionId, string $userId, string $role): void
    {
        self::assertRole($role);
        if ($role === self::ROLE_AMBASSADOR && ($this->account($userId)['activation_token'] ?? null) !== null) {
            throw new InvalidArgumentException('admin_member_not_activated');
        }
        $this->changeRole($promotionId, $userId, $role, activeOnly: true);
    }

    /**
     * Removes a member, ambassadors included, at an administrator's request, under the same rule as
     * setRoleForAdmin(): an active promotion keeps at least one ambassador.
     *
     * @throws InvalidArgumentException 'membership_missing' or 'last_ambassador'
     */
    public function removeMemberForAdmin(string $promotionId, string $userId): void
    {
        $this->inTransaction(function () use ($promotionId, $userId): void {
            if ($this->lockMembership($promotionId, $userId) === self::ROLE_AMBASSADOR) {
                $this->assertNotLastAmbassador($promotionId, $userId, activeOnly: true);
            }
            $stmt = $this->connection()->prepare('DELETE FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
            $stmt->execute([$promotionId, $userId]);
        });
    }

    /**
     * @throws InvalidArgumentException 'invalid_membership_role', 'membership_missing' or 'last_ambassador'
     */
    private function changeRole(string $promotionId, string $userId, string $role, bool $activeOnly): void
    {
        self::assertRole($role);
        $this->inTransaction(function () use ($promotionId, $userId, $role, $activeOnly): void {
            $current = $this->lockMembership($promotionId, $userId);
            if ($current === $role) {
                return;
            }
            if ($current === self::ROLE_AMBASSADOR) {
                $this->assertNotLastAmbassador($promotionId, $userId, $activeOnly);
            }
            $stmt = $this->connection()->prepare('UPDATE promotion_members SET role = ? WHERE promotion_id = ? AND user_id = ?');
            $stmt->execute([$role, $promotionId, $userId]);
        });
    }

    /**
     * Removes a user from a promotion. With $onlyMembers, an ambassador is not removed: an ambassador
     * cannot remove another ambassador, only the person concerned or an administrator can.
     *
     * @throws InvalidArgumentException 'membership_missing', 'last_ambassador' or 'member_is_ambassador'
     */
    public function removeMember(string $promotionId, string $userId, bool $onlyMembers = false): void
    {
        $this->inTransaction(function () use ($promotionId, $userId, $onlyMembers): void {
            if ($this->lockMembership($promotionId, $userId) === self::ROLE_AMBASSADOR) {
                if ($onlyMembers) {
                    throw new InvalidArgumentException('member_is_ambassador');
                }
                $this->assertNotLastAmbassador($promotionId, $userId);
            }
            $stmt = $this->connection()->prepare('DELETE FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
            $stmt->execute([$promotionId, $userId]);
        });
    }

    /**
     * Locks the ambassador rows of the promotion, so that two ambassadors cannot both step down at once,
     * and returns the user's role.
     *
     * @throws InvalidArgumentException 'membership_missing'
     */
    private function lockMembership(string $promotionId, string $userId): string
    {
        $stmt = $this->connection()->prepare(
            "SELECT user_id, role FROM promotion_members WHERE promotion_id = ? AND (role = 'ambassador' OR user_id = ?) FOR UPDATE"
        );
        $stmt->execute([$promotionId, $userId]);
        foreach ($stmt->fetchAll() as $row) {
            if ((string) $row['user_id'] === $userId) {
                return (string) $row['role'];
            }
        }
        throw new InvalidArgumentException('membership_missing');
    }

    /** @return array{email: string, activation_token: ?string}|null */
    private function account(string $userId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT email, activation_token FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * With $activeOnly, the rule only holds for an active promotion.
     *
     * @throws InvalidArgumentException 'last_ambassador'
     */
    private function assertNotLastAmbassador(string $promotionId, string $userId, bool $activeOnly = false): void
    {
        if ($activeOnly) {
            $stmt = $this->connection()->prepare('SELECT status FROM promotions WHERE id = ?');
            $stmt->execute([$promotionId]);
            if ($stmt->fetchColumn() !== 'active') {
                return;
            }
        }
        $stmt = $this->connection()->prepare(
            "SELECT COUNT(*) FROM promotion_members WHERE promotion_id = ? AND role = 'ambassador' AND user_id <> ?"
        );
        $stmt->execute([$promotionId, $userId]);
        if ((int) $stmt->fetchColumn() === 0) {
            throw new InvalidArgumentException('last_ambassador');
        }
    }

    private function inTransaction(callable $action): void
    {
        $connection = $this->connection();
        if ($connection->inTransaction()) {
            $action();
            return;
        }
        $connection->beginTransaction();
        try {
            $action();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private static function assertRole(string $role): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException('invalid_membership_role');
        }
    }
}
