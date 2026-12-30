<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;

require_once __DIR__ . '/emails.php';

/**
 * Removes the app, passkeys and recovery codes of an account, and tells its owner.
 *
 * @param array<string, mixed> $user
 * @param string|null $adminId who asked for it, or null from the server (scripts/reset-mfa.php)
 * @return bool false if there was nothing to remove
 */
function resetMfa(array $user, ?string $adminId): bool
{
    if (!(new MfaRepository())->reset((string) $user['id'])) {
        return false;
    }
    (new LogRepository())->logChange(LogRepository::ACTION_MFA_RESET, $adminId, ['account' => $user['email'] . ' (' . $user['id'] . ')']);
    sendUserEmail($user, 'mfa_changed', ['event' => 'reset']);
    return true;
}
