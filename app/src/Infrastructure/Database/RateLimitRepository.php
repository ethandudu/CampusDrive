<?php

namespace CampusDrive\Infrastructure\Database;

use CampusDrive\Infrastructure\Security\ClientIpResolver;

/**
 * Counts attempts over a period of time (passwords, emails sent).
 *
 * Hundreds of students share the IP address of their university or residence: reaching a limit "per network"
 * must never lock them out. It only adds a captcha, or is set far above what a whole campus can do. The strict
 * limits are those of one account or one email address.
 *
 * The table holds no address: each counter is stored under a hash of its name and subject.
 */
final class RateLimitRepository extends DatabaseRepository
{
    /** Wrong passwords, per account and per network. */
    public const LOGIN_WINDOW = 900;
    /** From here, a captcha is asked for this account... */
    public const LOGIN_ACCOUNT_CAPTCHA = 10;
    /** ...and from here it is refused until the end of the period, or until its password is reset by email. */
    public const LOGIN_ACCOUNT_MAX = 50;
    /** From here, a captcha is asked for every account signing in from this network. */
    public const LOGIN_NETWORK_CAPTCHA = 100;
    /** Wrong passwords per activation link. */
    public const ACTIVATION_MAX = 10;

    /** Emails sent, per recipient (or sender, for the contact form) and per network. */
    public const EMAIL_WINDOW = 3600;
    public const EMAIL_ADDRESS_MAX = 3;
    /** Password reset requests from a network before a captcha is asked. */
    public const RESET_NETWORK_CAPTCHA = 30;
    /** Registrations and contact messages from a network: they already ask for a captcha. */
    public const REGISTER_NETWORK_MAX = 500;
    public const CONTACT_NETWORK_MAX = 30;

    /**
     * Counts one attempt and returns the number of attempts in the current period, this one included. Count
     * before checking a password, then release() a correct one: simultaneous requests cannot exceed the limit.
     *
     * @param int $amount what the attempt weighs, when the limit is not a number of attempts (bytes sent)
     */
    public function hit(string $name, string $subject, int $window, int $amount = 1): int
    {
        $now = time();
        $this->connection()->prepare(
            'INSERT INTO rate_limits (limit_key, hits, expires_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE
                hits = IF(expires_at <= ?, VALUES(hits), hits + VALUES(hits)),
                expires_at = IF(expires_at <= ?, VALUES(expires_at), expires_at)'
        )->execute([self::key($name, $subject), $amount, $now + $window, $now, $now]);
        return $this->count($name, $subject);
    }

    /** The number of attempts in the current period, without adding one. */
    public function count(string $name, string $subject): int
    {
        $stmt = $this->connection()->prepare('SELECT hits FROM rate_limits WHERE limit_key = ? AND expires_at > ?');
        $stmt->execute([self::key($name, $subject), time()]);
        return (int) $stmt->fetchColumn();
    }

    /** Takes back one attempt that must not count, such as a correct password. */
    public function release(string $name, string $subject): void
    {
        $this->connection()->prepare('UPDATE rate_limits SET hits = hits - 1 WHERE limit_key = ? AND hits > 0')
            ->execute([self::key($name, $subject)]);
    }

    /** Forgets every attempt. */
    public function clear(string $name, string $subject): void
    {
        $this->connection()->prepare('DELETE FROM rate_limits WHERE limit_key = ?')->execute([self::key($name, $subject)]);
    }

    /** The visitor's network, as the subject of a limit. */
    public static function network(): string
    {
        return ClientIpResolver::network(ClientIpResolver::fromRequest());
    }

    private static function key(string $name, string $subject): string
    {
        return hash('sha256', $name . '|' . mb_strtolower(trim($subject)));
    }
}
