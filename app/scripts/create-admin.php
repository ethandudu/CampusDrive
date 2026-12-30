<?php
/**
 * Creates an administrator account. A new installation has none: run it once after the first start.
 *
 *   docker compose exec php php scripts/create-admin.php admin@example.com
 *
 * The password is asked for, never passed as an argument (it would stay in the shell history). Without a
 * terminal, it is read from the first line of the standard input:
 *
 *   docker compose exec -T php php scripts/create-admin.php admin@example.com < password-file
 */

use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Security\PasswordPolicy;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../utils/db.php';
require_once __DIR__ . '/../utils/i18n.php';

$fail = static function (string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$email = trim((string) ($argv[1] ?? ''));
if ($argc !== 2 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $fail('Usage: php scripts/create-admin.php <email>');
}

$interactive = stream_isatty(STDIN);
$ask = static function (string $prompt) use ($interactive): string {
    if (!$interactive) {
        return rtrim((string) fgets(STDIN), "\r\n");
    }
    fwrite(STDERR, $prompt);
    shell_exec('stty -echo');
    try {
        return rtrim((string) fgets(STDIN), "\r\n");
    } finally {
        shell_exec('stty echo');
        fwrite(STDERR, "\n");
    }
};

$password = $ask('Password: ');
$violation = PasswordPolicy::violation($password);
if ($violation !== null) {
    $fail(t($violation));
}
if ($interactive && $ask('Password again: ') !== $password) {
    $fail(t('password_mismatch'));
}

try {
    (new UserRepository())->createAdmin($email, password_hash($password, PASSWORD_DEFAULT));
} catch (InvalidArgumentException $e) {
    $fail($e->getMessage());
}
echo "Administrator {$email} created.\n";
