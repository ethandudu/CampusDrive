<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Queue\DatabaseJobQueue;
use CampusDrive\Infrastructure\Queue\JobQueue;
use CampusDrive\Infrastructure\Storage\FileName;
use CampusDrive\Infrastructure\Storage\StoredFileRemover;
use CampusDrive\Infrastructure\Storage\UploadStorage;
use InvalidArgumentException;
use RuntimeException;

final class PromotionRepository extends DatabaseRepository
{
    public const VISIBILITY_HIDDEN = 'hidden';
    public const VISIBILITY_VISIBLE = 'visible';
    public const JOIN_INVITE = 'invite';
    public const JOIN_REQUEST = 'request';
    public const JOIN_OPEN = 'open';
    public const DESCRIPTION_MAX_LENGTH = 500;
    public const JOIN_REQUEST_EMAIL_INTERVAL_MINUTES = 60;

    /**
     * Creates a pending promotion for the signed-in user, who becomes its ambassador (promotion_members).
     *
     * Without $universityId, the promotion belongs to the university of the creator's email domain.
     *
     * @throws InvalidArgumentException 'promotion_university_unknown' if the creator's domain belongs to no university
     */
    public function createPromotion(string $name, ?string $universityId = null): string
    {
        $creatorId = (string) $_SESSION['user_id'];
        if ($universityId === null) {
            $university = (new UniversityRepository($this->connection()))->findForUser($creatorId);
            if ($university === null) {
                throw new InvalidArgumentException('promotion_university_unknown');
            }
            $universityId = $university['id'];
        }

        $connection = $this->connection();
        $promotionId = $connection->query('SELECT UUID()')->fetchColumn();
        if (!is_string($promotionId)) {
            throw new RuntimeException('Could not generate a promotion UUID.');
        }

        $ownTransaction = !$connection->inTransaction();
        if ($ownTransaction) {
            $connection->beginTransaction();
        }
        try {
            $stmt = $connection->prepare("INSERT INTO promotions (id, name, status, university_id, created_by) VALUES (?, ?, 'pending', ?, ?)");
            $stmt->execute([$promotionId, InputSanitizer::sanitize($name), $universityId, $creatorId]);
            (new MembershipRepository($connection))->addMember($promotionId, $creatorId, MembershipRepository::ROLE_AMBASSADOR);
            if ($ownTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $connection->rollBack();
            }
            throw $e;
        }
        return $promotionId;
    }

    /**
     * A user's request for a new promotion, from the hub: one pending request at a time.
     *
     * @throws InvalidArgumentException 'admin_invalid_promotion_name', 'promotion_request_pending' or
     *                                   'promotion_university_unknown'
     */
    public function requestPromotion(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 255) {
            throw new InvalidArgumentException('admin_invalid_promotion_name');
        }
        if ($this->getPendingRequest((string) $_SESSION['user_id']) !== null) {
            throw new InvalidArgumentException('promotion_request_pending');
        }
        return $this->createPromotion($name);
    }

    /**
     * The promotion a user asked for that is still waiting for approval, if any.
     */
    public function getPendingRequest(string $userId): ?array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM promotions WHERE created_by = ? AND status = 'pending' ORDER BY created_at LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Activates a promotion request. Its creator, if the account still exists, is (again) its ambassador:
     * a promotion is never activated without one.
     *
     * @throws InvalidArgumentException 'admin_record_missing' or 'admin_promotion_without_ambassador'
     */
    public function approvePromotion(string $promotionId): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $stmt = $connection->prepare("SELECT created_by FROM promotions WHERE id = ? AND status = 'pending' FOR UPDATE");
            $stmt->execute([$promotionId]);
            $promotion = $stmt->fetch();
            if (!$promotion) {
                throw new InvalidArgumentException('admin_record_missing');
            }
            if ($promotion['created_by'] !== null) {
                $connection->prepare(
                    "INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'ambassador')
                     ON DUPLICATE KEY UPDATE role = 'ambassador'"
                )->execute([$promotionId, $promotion['created_by']]);
            }
            if ((new MembershipRepository($connection))->countAmbassadors($promotionId) === 0) {
                throw new InvalidArgumentException('admin_promotion_without_ambassador');
            }
            $connection->prepare("UPDATE promotions SET status = 'active' WHERE id = ?")->execute([$promotionId]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    public function updatePromotionStatus(string $promotion_id, string $status): bool
    {
        $stmt = $this->connection()->prepare("UPDATE promotions SET status = ? WHERE id = ?");
        return $stmt->execute([InputSanitizer::sanitize($status), $promotion_id]);
    }

    public function deletePendingPromotion(string $promotion_id): bool
    {
        $stmt = $this->connection()->prepare("DELETE FROM promotions WHERE id = ? AND status = 'pending'");
        $stmt->execute([$promotion_id]);
        return $stmt->rowCount() > 0;
    }

    public function getPromotionStatus(?string $promotion_id): ?string
    {
        $stmt = $this->connection()->prepare("SELECT status FROM promotions WHERE id = ?");
        $stmt->execute([InputSanitizer::sanitize($promotion_id)]);
        $result = $stmt->fetch();
        return $result ? $result['status'] : null;
    }

    /**
     * A promotion for the administration: its row with university_name, creator_email, member_count,
     * ambassador_count and file_count.
     */
    public function getPromotionOverview(string $promotionId): ?array
    {
        $stmt = $this->connection()->prepare(
            "SELECT p.*, un.name AS university_name, cu.email AS creator_email,
                    (SELECT COUNT(*) FROM promotion_members m WHERE m.promotion_id = p.id) AS member_count,
                    (SELECT COUNT(*) FROM promotion_members m WHERE m.promotion_id = p.id AND m.role = 'ambassador') AS ambassador_count,
                    (SELECT COUNT(*) FROM files f WHERE f.promotion_id = p.id) AS file_count
             FROM promotions p
             JOIN universities un ON un.id = p.university_id
             LEFT JOIN users cu ON cu.id = p.created_by
             WHERE p.id = ?"
        );
        $stmt->execute([$promotionId]);
        return $stmt->fetch() ?: null;
    }

    public function getPromotionDetails(string $promotion_id): ?array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM promotions WHERE id = ?");
        $stmt->execute([$promotion_id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Promotion requests waiting for approval, oldest first, with university_name and requester_email
     * (null if the requester's account no longer exists).
     */
    public function getPendingPromotions(): array
    {
        return $this->connection()->query(
            "SELECT p.*, un.name AS university_name, u.email AS requester_email
             FROM promotions p
             JOIN universities un ON un.id = p.university_id
             LEFT JOIN users u ON u.id = p.created_by
             WHERE p.status = 'pending'
             ORDER BY p.created_at"
        )->fetchAll();
    }

    /**
     * Every promotion for the administration list: its university, member count and ambassadors' addresses
     * (comma-separated, null if none).
     */
    public function listPromotionsForAdmin(): array
    {
        return $this->connection()->query(
            "SELECT p.id, p.name, p.status, p.university_id, un.name AS university_name,
                    (SELECT COUNT(*) FROM promotion_members m WHERE m.promotion_id = p.id) AS member_count,
                    (SELECT GROUP_CONCAT(u.email ORDER BY u.email SEPARATOR ',')
                       FROM promotion_members m JOIN users u ON u.id = m.user_id
                      WHERE m.promotion_id = p.id AND m.role = 'ambassador') AS ambassador_emails
             FROM promotions p JOIN universities un ON un.id = p.university_id
             ORDER BY p.name, p.id"
        )->fetchAll();
    }

    /**
     * Sets what the hub shows of a promotion and how one joins it. The description is stored as plain text
     * (escape it on display), null when empty. A hidden promotion can only be joined by invitation: the join
     * policy is forced to 'invite'.
     */
    public function updatePrivacy(string $promotionId, string $description, string $visibility, string $joinPolicy): void
    {
        $description = trim(str_replace("\r\n", "\n", $description));
        if (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidArgumentException('promotion_description_too_long');
        }
        if (preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $description)
            || !in_array($visibility, [self::VISIBILITY_HIDDEN, self::VISIBILITY_VISIBLE], true)
            || !in_array($joinPolicy, [self::JOIN_INVITE, self::JOIN_REQUEST, self::JOIN_OPEN], true)) {
            throw new InvalidArgumentException('invalid_privacy_settings');
        }
        if ($visibility === self::VISIBILITY_HIDDEN) {
            $joinPolicy = self::JOIN_INVITE;
        }
        $stmt = $this->connection()->prepare('UPDATE promotions SET description = ?, visibility = ?, join_policy = ? WHERE id = ?');
        $stmt->execute([$description === '' ? null : $description, $visibility, $joinPolicy, $promotionId]);
        if ($stmt->rowCount() === 0 && $this->getPromotionDetails($promotionId) === null) {
            throw new InvalidArgumentException('admin_record_missing');
        }
    }

    /**
     * The promotions the hub shows to $userId: active, visible and of $universityId, by name. Only what a
     * non-member may see (name, description, join policy, member count), plus whether $userId is a member.
     */
    public function listForHub(string $universityId, string $userId): array
    {
        $stmt = $this->connection()->prepare(
            "SELECT p.id, p.name, p.description, p.join_policy,
                    (SELECT COUNT(*) FROM promotion_members m WHERE m.promotion_id = p.id) AS member_count,
                    EXISTS (SELECT 1 FROM promotion_members m WHERE m.promotion_id = p.id AND m.user_id = ?) AS is_member
             FROM promotions p
             WHERE p.university_id = ? AND p.status = 'active' AND p.visibility = 'visible'
             ORDER BY p.name, p.id"
        );
        $stmt->execute([$userId, $universityId]);
        return array_map(static fn(array $row): array => ['member_count' => (int) $row['member_count'], 'is_member' => (bool) $row['is_member']] + $row, $stmt->fetchAll());
    }

    /**
     * Claims the right to email the promotion's ambassadors about a new join request: true at most once per
     * JOIN_REQUEST_EMAIL_INTERVAL_MINUTES, even for requests arriving at the same time (one atomic update).
     */
    public function claimJoinRequestNotification(string $promotionId): bool
    {
        $stmt = $this->connection()->prepare(
            'UPDATE promotions SET join_requests_notified_at = CURRENT_TIMESTAMP
             WHERE id = ? AND (join_requests_notified_at IS NULL
                               OR join_requests_notified_at <= NOW() - INTERVAL ' . self::JOIN_REQUEST_EMAIL_INTERVAL_MINUTES . ' MINUTE)'
        );
        $stmt->execute([$promotionId]);
        return $stmt->rowCount() === 1;
    }

    public function renameForAdmin(string $promotionId, string $name): void
    {
        $name = trim($name);
        $storedName = InputSanitizer::sanitize($name);
        if ($storedName === null || mb_strlen($storedName) > 255 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('admin_invalid_promotion_name');
        }
        $stmt = $this->connection()->prepare('UPDATE promotions SET name = ? WHERE id = ?');
        $stmt->execute([$storedName, $promotionId]);
        if ($stmt->rowCount() === 0 && $this->getPromotionDetails($promotionId) === null) {
            throw new InvalidArgumentException('admin_record_missing');
        }
    }

    /**
     * The active promotions without members, first deleted first, with university_name, file_count and
     * deletion_date (UTC): the worker deletes them from that date on. One the worker has not noted yet (it
     * looks every few hours) is listed too, as if its time started now.
     */
    public function listEmptyPromotions(): array
    {
        return $this->connection()->query(
            "SELECT p.id, p.name, un.name AS university_name,
                    COALESCE(p.empty_since, NOW()) + INTERVAL " . RetentionRepository::EMPTY_PROMOTION_DAYS . " DAY AS deletion_date,
                    (SELECT COUNT(*) FROM files f WHERE f.promotion_id = p.id) AS file_count
             FROM promotions p JOIN universities un ON un.id = p.university_id
             WHERE p.status = 'active'
               AND NOT EXISTS (SELECT 1 FROM promotion_members m WHERE m.promotion_id = p.id)
             ORDER BY deletion_date, p.name"
        )->fetchAll();
    }

    public function deleteForAdmin(string $promotionId, ?UploadStorage $legacyStorage = null, ?JobQueue $queue = null): void
    {
        if (!$this->delete($promotionId, false, $legacyStorage, $queue)) {
            throw new InvalidArgumentException('admin_record_missing');
        }
    }

    /**
     * Deletes an active promotion left without members for RetentionRepository::EMPTY_PROMOTION_DAYS.
     *
     * @return bool false if it no longer meets these conditions, checked again under lock
     */
    public function deleteIfStillEmpty(string $promotionId, ?UploadStorage $legacyStorage = null, ?JobQueue $queue = null): bool
    {
        return $this->delete($promotionId, true, $legacyStorage, $queue);
    }

    /** @return bool false if there is no such promotion, or with $onlyExpiredEmpty if it must be kept */
    private function delete(string $promotionId, bool $onlyExpiredEmpty, ?UploadStorage $legacyStorage, ?JobQueue $queue): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            // Locking the promotion also blocks new members: their row refers to it.
            $stmt = $connection->prepare('SELECT id FROM promotions WHERE id = ?' . ($onlyExpiredEmpty
                ? " AND status = 'active' AND empty_since <= NOW() - INTERVAL " . RetentionRepository::EMPTY_PROMOTION_DAYS . ' DAY' : '')
                . ' FOR UPDATE');
            $stmt->execute([$promotionId]);
            $found = $stmt->fetchColumn() !== false;
            if ($found && $onlyExpiredEmpty) {
                $stmt = $connection->prepare('SELECT 1 FROM promotion_members WHERE promotion_id = ? LIMIT 1 FOR UPDATE');
                $stmt->execute([$promotionId]);
                $found = $stmt->fetchColumn() === false;
            }
            if (!$found) {
                $connection->rollBack();
                return false;
            }
            $stmt = $connection->prepare('SELECT promotion_id, file_path, storage_backend FROM files WHERE promotion_id = ? FOR UPDATE');
            $stmt->execute([$promotionId]);
            $files = $stmt->fetchAll();

            // Legacy files still on disk (transition period) need the upload directory.
            $legacyStorage ??= new UploadStorage();
            $hasLocal = array_filter($files, static fn (array $f): bool => $f['storage_backend'] === 'local') !== [];
            if ($hasLocal && (!is_dir($legacyStorage->directory()) || !is_readable($legacyStorage->directory()))) {
                throw new RuntimeException('Upload directory is unavailable.');
            }

            // S3 files: delete_object jobs are queued in this transaction, so they exist if and only if the rows are gone.
            $remover = new StoredFileRemover($queue ?? new DatabaseJobQueue($connection), $legacyStorage);
            foreach ($files as $file) {
                $remover->remove($file);
            }
            $stmt = $connection->prepare('DELETE FROM promotions WHERE id = ?');
            $stmt->execute([$promotionId]);
            $connection->commit();
            return true;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Figures for the administration dashboard.
     *
     * @return array{universities: int, active_promotions: int, pending_promotions: int, users: int, memberships: int, files: int}
     */
    public function getDashboardCounts(): array
    {
        $row = $this->connection()->query(
            "SELECT (SELECT COUNT(*) FROM universities) AS universities,
                    (SELECT COUNT(*) FROM promotions WHERE status = 'active') AS active_promotions,
                    (SELECT COUNT(*) FROM promotions WHERE status = 'pending') AS pending_promotions,
                    (SELECT COUNT(*) FROM users) AS users,
                    (SELECT COUNT(*) FROM promotion_members) AS memberships,
                    (SELECT COUNT(*) FROM files) AS files"
        )->fetch();
        return array_map('intval', $row);
    }

    public function getEnabledAnnouncement(string $promotion_id): ?string
    {
        $stmt = $this->connection()->prepare(
            "SELECT announcement_text, announcement_enabled FROM promotions WHERE id = ?"
        );
        $stmt->execute([$promotion_id]);
        $announcement = $stmt->fetch();
        if (!$announcement) {
            return null;
        }

        $text = trim($announcement['announcement_text'] ?? '');
        if (empty($announcement['announcement_enabled']) || $text === '') {
            return null;
        }

        return $text;
    }

    public function getAnnouncementDetails(string $promotion_id): ?array
    {
        $stmt = $this->connection()->prepare(
            "SELECT announcement_text, announcement_enabled FROM promotions WHERE id = ?"
        );
        $stmt->execute([$promotion_id]);
        return $stmt->fetch() ?: null;
    }

    public function updateAnnouncement(string $promotion_id, string $announcement_text, bool $announcement_enabled): bool
    {
        $stmt = $this->connection()->prepare(
            "UPDATE promotions SET announcement_text = ?, announcement_enabled = ? WHERE id = ?"
        );
        $stmt->bindValue(1, InputSanitizer::sanitize($announcement_text), \PDO::PARAM_STR);
        $stmt->bindValue(2, $announcement_enabled ? 1 : 0, \PDO::PARAM_INT);
        $stmt->bindValue(3, InputSanitizer::sanitize($promotion_id), \PDO::PARAM_STR);
        return $stmt->execute();
    }

    /** Renames an approved file. Its extension stays the one of its real type (see FileName). */
    public function renamePromotionFile(string $file_id, string $promotion_id, string $original_name): bool
    {
        $original_name = trim($original_name);
        if (preg_match('/\A.{1,255}\z/us', $original_name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $original_name) === 1) {
            return false;
        }

        $fileStmt = $this->connection()->prepare(
            "SELECT file_path FROM files WHERE id = ? AND promotion_id = ? AND status = 'approved'"
        );
        $fileStmt->execute([$file_id, $promotion_id]);
        $storedName = $fileStmt->fetchColumn();
        if ($storedName === false) {
            return false;
        }

        $stmt = $this->connection()->prepare(
            "UPDATE files SET original_name = ? WHERE id = ? AND promotion_id = ? AND status = 'approved'"
        );
        return $stmt->execute([FileName::withStoredExtension($original_name, (string) $storedName), $file_id, $promotion_id]);
    }
}
