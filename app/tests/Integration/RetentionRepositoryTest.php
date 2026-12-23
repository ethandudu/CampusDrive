<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\RetentionRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

final class RetentionRepositoryTest extends TestCase
{
    private PDO $pdo;
    private ?string $promotionId = null;
    private ?string $userId = null;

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

        try {
            $deleted = (new RetentionRepository($this->pdo))->purge();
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
}
