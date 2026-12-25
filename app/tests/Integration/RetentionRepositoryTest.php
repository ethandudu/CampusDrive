<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Database\RetentionRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

final class RetentionRepositoryTest extends TestCase
{
    private PDO $pdo;
    private ?string $promotionId = null;
    private ?string $userId = null;
    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('DB_PORT') ?: 3306);
        $socket = @fsockopen($host, $port, $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host}:{$port} ({$errstr})");
        }
        fclose($socket);
        $this->pdo = DatabaseConnection::getConnection();
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        if ($this->promotionId !== null) {
            $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$this->promotionId]);
        }
        if ($this->userId !== null) {
            $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        }
        foreach ($this->cleanup as $sql) {
            $this->pdo->exec($sql);
        }
    }

    public function testDataPastItsRetentionPeriodIsDeletedAndTheRestKept(): void
    {
        $tag = bin2hex(random_bytes(6));
        foreach (['13 MONTH' => 'old', '11 MONTH' => 'recent'] as $age => $kind) {
            $this->pdo->prepare("INSERT INTO logs (action, status, ip_address, created_at) VALUES (?, 'success', '127.0.0.1', NOW() - INTERVAL $age)")
                ->execute(["retention_{$kind}_$tag"]);
        }

        $this->promotionId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Retention', 'active', ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->pdo)]);
        $invite = $this->pdo->prepare('INSERT INTO invitations (email, promotion_id, token, is_used, created_at, expires_at) VALUES (?, ?, ?, ?, NOW() - INTERVAL ? DAY, NOW() + INTERVAL ? DAY)');
        $invitations = [
            'used_old' => [1, 31, -24], 'used_recent' => [1, 29, -22],
            'expired_old' => [0, 40, -31], 'expired_recent' => [0, 36, -29], 'valid' => [0, 1, 6],
        ];
        foreach ($invitations as $name => [$used, $sentDaysAgo, $expiresInDays]) {
            $invite->execute(["$name@example.com", $this->promotionId, $name . $tag, $used, $sentDaysAgo, $expiresInDays]);
        }

        $this->userId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'x', 'student')")->execute([$this->userId, "retention_$tag@example.com"]);
        $requests = ['approved' => 91, 'rejected' => 89, 'pending' => null];
        $otherPromotions = [];
        foreach ($requests as $status => $decidedDaysAgo) {
            $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
            $otherPromotions[$status] = $id;
            $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Retention', 'active', ?)")
                ->execute([$id, TestUniversity::forDomain($this->pdo)]);
            $this->pdo->prepare('INSERT INTO join_requests (promotion_id, user_id, status, decided_at) VALUES (?, ?, ?, ' . ($decidedDaysAgo === null ? 'NULL' : "NOW() - INTERVAL $decidedDaysAgo DAY") . ')')
                ->execute([$id, $this->userId, $status]);
        }

        $limits = new RateLimitRepository($this->pdo);
        $limits->hit('retention', "old_$tag", -60);
        $limits->hit('retention', "current_$tag", 60);
        $key = static fn(string $name): string => hash('sha256', "retention|{$name}_$tag");

        try {
            $deleted = (new RetentionRepository($this->pdo))->purge();
            $counters = $this->pdo->prepare('SELECT limit_key FROM rate_limits WHERE limit_key IN (?, ?)');
            $counters->execute([$key('old'), $key('current')]);
            $this->assertSame([$key('current')], $counters->fetchAll(PDO::FETCH_COLUMN));
            $this->assertGreaterThanOrEqual(1, $deleted['logs']);
            $this->assertGreaterThanOrEqual(2, $deleted['invitations']);
            $this->assertGreaterThanOrEqual(1, $deleted['join_requests']);

            $logs = $this->pdo->prepare('SELECT action FROM logs WHERE action LIKE ?');
            $logs->execute(["retention\\_%\\_$tag"]);
            $this->assertSame(["retention_recent_$tag"], $logs->fetchAll(PDO::FETCH_COLUMN));

            $left = $this->pdo->prepare('SELECT email FROM invitations WHERE promotion_id = ? ORDER BY email');
            $left->execute([$this->promotionId]);
            $this->assertSame(['expired_recent@example.com', 'used_recent@example.com', 'valid@example.com'], $left->fetchAll(PDO::FETCH_COLUMN));

            $statuses = $this->pdo->prepare('SELECT status FROM join_requests WHERE user_id = ? ORDER BY status');
            $statuses->execute([$this->userId]);
            $this->assertSame(['pending', 'rejected'], $statuses->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            foreach ($otherPromotions as $id) {
                $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$id]);
            }
        }
    }

    /** An account whose last activity, warning and activation are set as given (SQL expressions). */
    private function account(string $name, string $lastLogin, string $warned = 'NULL', string $role = 'student', bool $activated = true, string $created = 'NOW() - INTERVAL 3 YEAR'): array
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $email = 'inactive_' . $name . '_' . bin2hex(random_bytes(5)) . '@example.com';
        $this->pdo->prepare("INSERT INTO users (id, email, password, role, activation_token, last_login_at, inactivity_warned_at, created_at)
                             VALUES (?, ?, 'x', ?, ?, $lastLogin, $warned, $created)")
            ->execute([$id, $email, $role, $activated ? null : bin2hex(random_bytes(16))]);
        $this->cleanup[] = "DELETE FROM users WHERE id = '$id'";
        return [$id, $email];
    }

    public function testInactiveAccountsAreWarnedThenDeletedAndNeverAdministrators(): void
    {
        $accounts = [
            'recent' => $this->account('recent', 'NOW() - INTERVAL 10 MONTH'),
            'due' => $this->account('due', 'NOW() - INTERVAL 340 DAY'),
            'never_signed_in' => $this->account('never', 'NULL', created: 'NOW() - INTERVAL 13 MONTH'),
            'warned_lately' => $this->account('warned_lately', 'NOW() - INTERVAL 13 MONTH', 'NOW() - INTERVAL 10 DAY'),
            'warned_long_ago' => $this->account('warned_long_ago', 'NOW() - INTERVAL 13 MONTH', 'NOW() - INTERVAL 31 DAY'),
            'admin' => $this->account('admin', 'NOW() - INTERVAL 5 YEAR', 'NOW() - INTERVAL 1 YEAR', 'admin'),
            'unactivated_old' => $this->account('unactivated_old', 'NULL', activated: false, created: 'NOW() - INTERVAL 31 DAY'),
            'unactivated_new' => $this->account('unactivated_new', 'NULL', activated: false, created: 'NOW() - INTERVAL 10 DAY'),
            'lead' => $this->account('lead', 'NOW() - INTERVAL 13 MONTH', 'NOW() - INTERVAL 31 DAY'),
        ];
        // The inactive lead is the only ambassador of an active promotion and of a pending request.
        $active = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $pending = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $insert = $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Inactive lead', ?, ?)");
        $insert->execute([$active, 'active', TestUniversity::forDomain($this->pdo)]);
        $insert->execute([$pending, 'pending', TestUniversity::forDomain($this->pdo)]);
        $this->cleanup[] = "DELETE FROM promotions WHERE id IN ('$active', '$pending')";
        $member = $this->pdo->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'ambassador')");
        $member->execute([$active, $accounts['lead'][0]]);
        $member->execute([$pending, $accounts['lead'][0]]);

        $sent = [];
        (new RetentionRepository($this->pdo))->purgeInactiveAccounts(function (array $account, string $date) use (&$sent): void {
            $this->assertSame('fr', $account['language']);
            $sent[$account['email']] = $date;
        });

        $exists = $this->pdo->prepare('SELECT inactivity_warned_at IS NOT NULL FROM users WHERE id = ?');
        $state = [];
        foreach ($accounts as $name => [$id]) {
            $exists->execute([$id]);
            $warned = $exists->fetchColumn();
            $state[$name] = $warned === false ? 'deleted' : ((int) $warned === 1 ? 'warned' : 'kept');
        }
        $this->assertSame([
            'recent' => 'kept', 'due' => 'warned', 'never_signed_in' => 'warned', 'warned_lately' => 'warned',
            'warned_long_ago' => 'deleted', 'admin' => 'warned', 'unactivated_old' => 'deleted', 'unactivated_new' => 'kept', 'lead' => 'deleted',
        ], $state);
        $this->assertSame([$accounts['due'][1], $accounts['never_signed_in'][1]], array_values(array_intersect(array_keys($sent), array_column($accounts, 1))),
            'one warning each, only to the newly warned accounts');
        $this->assertSame(date('Y-m-d', time() + 30 * 86400), $sent[$accounts['due'][1]]);

        // The active promotion stays, without an ambassador; the pending request is gone.
        $promotion = $this->pdo->prepare('SELECT COUNT(*) FROM promotions WHERE id = ?');
        $promotion->execute([$active]);
        $this->assertSame(1, (int) $promotion->fetchColumn());
        $promotion->execute([$pending]);
        $this->assertSame(0, (int) $promotion->fetchColumn());
        $log = $this->pdo->prepare("SELECT COUNT(*) FROM logs WHERE action = 'account_deleted_inactive' AND user_email = ?");
        $log->execute([$accounts['lead'][1]]);
        $this->assertSame(1, (int) $log->fetchColumn());

        // A second run sends nothing new; signing in voids the warning.
        $again = [];
        (new RetentionRepository($this->pdo))->purgeInactiveAccounts(function (array $account) use (&$again): void {
            $again[] = $account['email'];
        });
        $this->assertSame([], array_values(array_intersect($again, array_column($accounts, 1))));
        (new \CampusDrive\Infrastructure\Database\UserRepository($this->pdo))->recordLogin($accounts['due'][0]);
        $exists->execute([$accounts['due'][0]]);
        $this->assertSame(0, (int) $exists->fetchColumn());
    }
}
