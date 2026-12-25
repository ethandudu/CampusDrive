<?php
/**
 * Removes the authentication app, passkeys and recovery codes of an account: the next sign-in takes the password and
 * a code sent by email. For an administrator who lost them when no other administrator can do it from the site:
 *
 *   docker compose exec php php scripts/reset-mfa.php admin@example.com
 */

use CampusDrive\Infrastructure\Database\UserRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../utils/db.php';
require_once __DIR__ . '/../utils/mfa_reset.php';

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

if ($argc !== 2) {
    $fail('Usage: php scripts/reset-mfa.php <email>');
}
$email = trim($argv[1]);
$users = new UserRepository();
$userId = $users->findIdByEmail($email);
$user = $userId === null ? null : $users->getUserDetails($userId);
if ($user === null) {
    $fail("No account has the address {$email}.");
}
if (!resetMfa($user, null)) {
    $fail("{$email} has neither an authentication app nor a passkey: nothing to reset.");
}
echo "{$email} can now sign in with the password and a code sent by email.\n";
