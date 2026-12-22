<?php

namespace CampusDrive\Infrastructure\Security;

use CampusDrive\Infrastructure\Database\MembershipRepository;
use PDO;

/**
 * Who may download a file (view.php). The promotion is the file's own, read from the database: never one
 * taken from the session or the request.
 *
 *  - an administrator may read every file;
 *  - otherwise the user must belong to the file's promotion; a non-member is told the file does not exist,
 *    so that file ids of other promotions cannot be probed;
 *  - a file not yet approved is only shown to its author and to the ambassadors of its promotion;
 *  - a file is only served once the antivirus has declared it clean.
 */
final class FileAccessPolicy
{
    private MembershipRepository $memberships;

    public function __construct(?PDO $connection = null)
    {
        $this->memberships = new MembershipRepository($connection);
    }

    /**
     * @param array{promotion_id: string, user_id: ?string, status: string, processing_status?: ?string}|null $file
     * @return 'file_not_found'|'file_pending_approval'|'file_not_ready'|null the translation key of the refusal,
     *         or null if the file may be served
     */
    public function refusal(?array $file, string $userId, string $globalRole): ?string
    {
        if ($file === null) {
            return 'file_not_found';
        }
        if ($globalRole !== 'admin') {
            $role = $this->memberships->getRole((string) $file['promotion_id'], $userId);
            if ($role === null) {
                return 'file_not_found';
            }
            $isAuthor = $file['user_id'] !== null && (string) $file['user_id'] === $userId;
            if ($file['status'] !== 'approved' && !$isAuthor && $role !== MembershipRepository::ROLE_AMBASSADOR) {
                return 'file_pending_approval';
            }
        }
        if (($file['processing_status'] ?? 'clean') !== 'clean') {
            return 'file_not_ready';
        }
        return null;
    }
}
