<?php

use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\RememberTokenRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Session\SessionPolicy;

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/display.php';

const REMEMBER_COOKIE = 'campusdrive_remember';

/** The only pages open to an account that must have an app or a passkey and has none yet: every other one asks for it. */
const PAGES_WITHOUT_MFA = [
    'security.php', 'logout.php', 'index.php', 'contact.php', 'maintenance.php', 'login.php', 'login_code.php',
    'register.php', 'activate.php', 'forgot_password.php', 'reset_password.php',
];

/**
 * Opens an authenticated session for a user row (as returned by UserRepository).
 * The session ID and CSRF token are rotated so a pre-login ID can never be reused.
 *
 * The session holds no promotion: each page reads the promotion from its request and checks the membership
 * in the database (utils/access.php).
 *
 * @param array{id: string, role: string, password: string} $user
 */
function startAuthenticatedSession(array $user): void
{
    session_regenerate_id(true);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['auth_fingerprint'] = SessionPolicy::fingerprint($user['password']);
    $_SESSION['auth_time'] = $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    clearFailedReauthentications();
}

/**
 * Counts a wrong password typed in an already authenticated session. Once the limit is
 * reached the session is terminated and the user is sent back to the login page, so a
 * stolen session cannot be used to guess the current password.
 */
function recordFailedReauthentication(): void
{
    $_SESSION['reauth_failures'] = (int) ($_SESSION['reauth_failures'] ?? 0) + 1;

    if (SessionPolicy::isLockedOut($_SESSION)) {
        destroySession();
        header('Location: login.php?locked=1');
        exit;
    }
}

function clearFailedReauthentications(): void
{
    unset($_SESSION['reauth_failures']);
}

/** The token of the "remember me" cookie, if the browser sent a well-formed one. */
function rememberToken(): ?string
{
    $token = $_COOKIE[REMEMBER_COOKIE] ?? null;

    return is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $token : null;
}

function sendRememberCookie(string $value, int $expires): void
{
    $params = session_get_cookie_params();
    setcookie(REMEMBER_COOKIE, $value, [
        'expires' => $expires,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Keeps this device signed in for SessionPolicy::REMEMBER_LIFETIME (never for an administrator).
 *
 * @param array{id: string, role: string, password: string} $user
 */
function rememberDevice(array $user): void
{
    $token = (new RememberTokenRepository())->create($user);
    if ($token !== null) {
        sendRememberCookie($token, time() + SessionPolicy::REMEMBER_LIFETIME);
    }
}

function forgetDevice(): void
{
    if (!isset($_COOKIE[REMEMBER_COOKIE])) {
        return;
    }
    $token = rememberToken();
    if ($token !== null) {
        (new RememberTokenRepository())->delete($token);
    }
    unset($_COOKIE[REMEMBER_COOKIE]);
    sendRememberCookie('', time() - 42000);
}

/** Opens a session for the account this device remembers, if any. */
function resumeRememberedSession(): void
{
    $token = rememberToken();
    if ($token === null) {
        return;
    }
    $user = (new RememberTokenRepository())->findUser($token);
    if ($user === null) {
        forgetDevice();
        return;
    }
    startAuthenticatedSession($user);
    $_SESSION['locale'] = $user['language'];
    $_SESSION['dyslexic_mode'] = (bool) $user['dyslexic_mode'];
    $_SESSION['time_zone'] = $user['time_zone'];
    (new UserRepository())->recordLogin((string) $user['id']);
    (new LogRepository())->log(LogRepository::ACTION_LOGIN_REMEMBERED, true, (string) $user['id']);
}

/**
 * Sends the signed-in account to the security page while it lacks the app or passkey its role requires. Checked on
 * every request: someone just named ambassador is asked at their next page.
 */
function requireSecondFactor(): void
{
    if (!isset($_SESSION['user_id']) || in_array(basename((string) $_SERVER['SCRIPT_NAME']), PAGES_WITHOUT_MFA, true)) {
        return;
    }
    $mfa = new MfaRepository();
    $userId = (string) $_SESSION['user_id'];
    if ($mfa->isRequired($userId, (string) $_SESSION['role']) && !$mfa->isProtected($userId)) {
        header('Location: security.php');
        exit;
    }
}

/** Signs out for good: the device is forgotten too. */
function destroySession(): void
{
    forgetDevice();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);
    }

    session_destroy();
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) SessionPolicy::IDLE_TIMEOUT);

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => SessionPolicy::shouldUseSecureCookie(
            $_SERVER,
            defined('SESSION_COOKIE_SECURE') ? (bool) constant('SESSION_COOKIE_SECURE') : null
        ),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    if (isset($_SESSION['user_id'])) {
        // Revalidate on every request: the account may have been deleted, demoted,
        // or its password changed since this session was opened.
        $state = SessionPolicy::isExpired($_SESSION, time())
            ? null
            : (new UserRepository())->getSessionState((string) $_SESSION['user_id']);

        if (SessionPolicy::matchesUser($_SESSION, $state)) {
            $_SESSION['role'] = $state['role'];
            $_SESSION['last_activity'] = time();
        } else {
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }

    if (!isset($_SESSION['user_id'])) {
        resumeRememberedSession();
    }

    requireSecondFactor();
}