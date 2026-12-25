<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\LoginCodeRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Session\SessionPolicy;

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/emailTemplates/login_code.php';

/*
 * A sign-in in two steps: the password (login.php), then a passkey or a code of the authentication app if
 * the account has one, otherwise a code sent by email (login_code.php). Between the two, the session only holds who
 * gave the right password; no page considers that person as signed in. A passkey can also replace both (login.php).
 */

/** Seconds to enter the code after the password, long enough to wait for a second code. */
const PENDING_SIGN_IN_LIFETIME = 1800;

/** @param array<string, mixed> $user the account whose password was just checked */
function startPendingSignIn(array $user, bool $remember, ?string $returnPath): never
{
    session_regenerate_id(true);
    $_SESSION['pending_sign_in'] = [
        'user_id' => (string) $user['id'],
        'auth_fingerprint' => SessionPolicy::fingerprint((string) $user['password']),
        'remember' => $remember,
        'return_path' => $returnPath,
        'time' => time(),
    ];
    $sent = (new MfaRepository())->isProtected((string) $user['id']) ? null : sendLoginCode($user);
    header('Location: login_code.php' . ($sent === false ? '?error=not_sent' : ''));
    exit;
}

/** @return array<string, mixed>|null the account that gave its password, unless it changed or took too long */
function pendingSignInUser(): ?array
{
    $pending = $_SESSION['pending_sign_in'] ?? null;
    if (!is_array($pending) || time() - $pending['time'] > PENDING_SIGN_IN_LIFETIME) {
        return null;
    }
    $user = (new UserRepository())->getUserDetails($pending['user_id']);
    return SessionPolicy::matchesUser($pending, $user) ? $user : null;
}

/** @return bool|null whether the code was sent, or null if the previous one has not expired: nothing is sent */
function sendLoginCode(array $user): ?bool
{
    $codes = new LoginCodeRepository();
    $code = $codes->create((string) $user['id']);
    if ($code === null) {
        return null;
    }
    $email = loginCodeEmailTemplate($code, intdiv(LoginCodeRepository::LIFETIME, 60));
    $sent = (bool) (new Mailer())->sendMail(html_entity_decode((string) $user['email'], ENT_QUOTES, 'UTF-8'), $email['subject'], $email['body']);
    if (!$sent) {
        $codes->delete((string) $user['id']); // never received: another one can be asked at once
    }
    (new LogRepository())->log(LogRepository::ACTION_LOGIN_CODE_SENT, $sent, (string) $user['id']);
    return $sent;
}

/** Opens the session once the sign-in is complete, and goes to the page asked before the sign-in or to the home page. */
function completeSignIn(array $user, bool $remember, ?string $returnPath): never
{
    unset($_SESSION['pending_sign_in']);
    (new LogRepository())->logLogin(true, (string) $user['id'], $user['email']);
    (new UserRepository())->recordLogin((string) $user['id']);
    startAuthenticatedSession($user);
    // Whoever was remembered on this device no longer is.
    forgetDevice();
    if ($remember) {
        rememberDevice($user);
    }
    $_SESSION['locale'] = array_key_exists($user['language'] ?? '', SUPPORTED_LOCALES) ? $user['language'] : DEFAULT_LOCALE;
    header('Location: ' . ($returnPath ?? userHomePage((string) $user['id'], (string) $user['role'])));
    exit;
}

/** "j•••@example.com": enough to know which mailbox to open. */
function maskedEmail(string $email): string
{
    $email = html_entity_decode($email, ENT_QUOTES, 'UTF-8');
    return mb_substr($email, 0, 1) . '•••' . strrchr($email, '@');
}
