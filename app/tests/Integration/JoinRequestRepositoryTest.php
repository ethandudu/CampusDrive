<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\JoinRequestRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

final class JoinRequestRepositoryTest extends TestCase
{
    private PDO $pdo;
    private JoinRequestRepository $requests;
    private MembershipRepository $memberships;
    /** @var list<string> */
    private array $userIds = [];
    /** @var list<string> */
    private array $promotionIds = [];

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
        $this->requests = new JoinRequestRepository($this->pdo);
        $this->memberships = new MembershipRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        foreach ($this->promotionIds as $id) {
            $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$id]);
        }
        foreach ($this->userIds as $id) {
            $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
    }

    private function user(string $domain = 'example.com'): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'hash', 'student')")
            ->execute([$id, 'request_' . bin2hex(random_bytes(6)) . '@' . $domain]);
        $this->userIds[] = $id;
        return $id;
    }

    private function promotion(string $joinPolicy = 'request', string $visibility = 'visible', string $status = 'active'): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id, visibility, join_policy) VALUES (?, 'Requests', ?, ?, ?, ?)")
            ->execute([$id, $status, TestUniversity::forDomain($this->pdo), $visibility, $joinPolicy]);
        $this->promotionIds[] = $id;
        return $id;
    }

    private function assertRefused(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected refusal: ' . $message);
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function decide(string $promotionId, string $userId, string $status, string $when): void
    {
        $this->pdo->prepare("UPDATE join_requests SET status = ?, decided_at = NOW() - INTERVAL $when WHERE promotion_id = ? AND user_id = ?")
            ->execute([$status, $promotionId, $userId]);
    }

    public function testOneWaitingRequestPerAccountAndPromotionWhichCanBeCancelled(): void
    {
        $promotion = $this->promotion();
        $user = $this->user();

        $this->assertNull($this->requests->find($promotion, $user));
        $this->requests->request($promotion, $user);
        $this->assertSame('pending', $this->requests->find($promotion, $user)['status']);
        $this->assertRefused('join_request_pending', fn() => $this->requests->request($promotion, $user));
        $this->assertSame(['pending'], array_column($this->requests->forUser($user), 'status'));

        $this->assertTrue($this->requests->cancel($promotion, $user));
        $this->assertFalse($this->requests->cancel($promotion, $user));
        $this->assertNull($this->requests->find($promotion, $user));
        $this->requests->request($promotion, $user);
        $this->assertSame('pending', $this->requests->find($promotion, $user)['status']);
    }

    public function testOnlyVisibleActiveRequestPromotionsOfTheSameUniversityTakeRequests(): void
    {
        $user = $this->user();
        foreach ([$this->promotion('open'), $this->promotion('invite'), $this->promotion('request', 'hidden'), $this->promotion('request', 'visible', 'pending')] as $promotion) {
            $this->assertRefused('join_not_allowed', fn() => $this->requests->request($promotion, $user));
        }
        $promotion = $this->promotion();
        $this->assertRefused('join_not_allowed', fn() => $this->requests->request($promotion, $this->user('elsewhere.test')));
        $this->memberships->addMember($promotion, $user);
        $this->assertRefused('already_member', fn() => $this->requests->request($promotion, $user));
        $this->assertSame([], $this->requests->forUser($user));
    }

    public function testARefusedAccountWaitsSevenDaysBeforeAskingAgain(): void
    {
        $promotion = $this->promotion();
        $user = $this->user();
        $this->requests->request($promotion, $user);

        $this->decide($promotion, $user, 'rejected', '1 DAY');
        $request = $this->requests->find($promotion, $user);
        $this->assertNotNull($request['can_ask_again_at']);
        $this->assertFalse($this->requests->cancel($promotion, $user), 'a decided request cannot be cancelled');
        $this->assertRefused('join_request_too_soon', fn() => $this->requests->request($promotion, $user));

        $this->decide($promotion, $user, 'rejected', '8 DAY');
        $this->assertNull($this->requests->find($promotion, $user)['can_ask_again_at']);
        $this->requests->request($promotion, $user);
        $request = $this->requests->find($promotion, $user);
        $this->assertSame('pending', $request['status']);
        $this->assertNull($request['decided_at']);
    }

    public function testJoiningAnotherWayClosesTheRequestAndLeavingAllowsANewOne(): void
    {
        $promotion = $this->promotion();
        $user = $this->user();
        $this->requests->request($promotion, $user);

        $this->assertTrue($this->memberships->addMember($promotion, $user));
        $request = $this->requests->find($promotion, $user);
        $this->assertSame('approved', $request['status']);
        $this->assertNotNull($request['decided_at']);

        $this->memberships->removeMember($promotion, $user);
        $this->requests->request($promotion, $user);
        $this->assertSame('pending', $this->requests->find($promotion, $user)['status']);
    }

    public function testAmbassadorsAcceptOrDeclineWaitingRequests(): void
    {
        $promotion = $this->promotion();
        $ambassador = $this->user();
        $this->memberships->addMember($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);
        [$first, $second, $moved] = [$this->user(), $this->user(), $this->user()];
        foreach ([$first, $second, $moved] as $user) {
            $this->requests->request($promotion, $user);
        }
        $this->assertCount(3, $this->requests->listPending($promotion));
        $this->assertSame([$promotion => 3], $this->requests->countPendingForAmbassador($ambassador));
        $this->assertSame([], $this->requests->countPendingForAmbassador($first), 'only ambassadors see the count');

        // The settings changed since the request: the ambassadors still decide.
        $this->pdo->prepare("UPDATE promotions SET visibility = 'hidden', join_policy = 'invite' WHERE id = ?")->execute([$promotion]);
        $this->requests->accept($promotion, $first, $ambassador);
        $this->assertSame('member', $this->memberships->getRole($promotion, $first));
        $decided = $this->pdo->prepare('SELECT status, decided_by FROM join_requests WHERE promotion_id = ? AND user_id = ?');
        $decided->execute([$promotion, $first]);
        $this->assertSame(['status' => 'approved', 'decided_by' => $ambassador], $decided->fetch());
        $this->assertRefused('join_request_missing', fn() => $this->requests->accept($promotion, $first, $ambassador));

        $this->requests->reject($promotion, $second, $ambassador);
        $this->assertNull($this->memberships->getRole($promotion, $second));
        $this->assertNotNull($this->requests->find($promotion, $second)['can_ask_again_at']);
        $this->assertRefused('join_request_missing', fn() => $this->requests->reject($promotion, $second, $ambassador));
        $this->assertRefused('join_request_missing', fn() => $this->requests->accept($promotion, $second, $ambassador));

        // An account whose address left the university cannot be accepted.
        $this->pdo->prepare("UPDATE users SET email = CONCAT('moved_', id, '@elsewhere.test') WHERE id = ?")->execute([$moved]);
        $this->assertRefused('join_request_other_university', fn() => $this->requests->accept($promotion, $moved, $ambassador));
        $this->assertNull($this->memberships->getRole($promotion, $moved));
        $this->assertSame('pending', $this->requests->find($promotion, $moved)['status']);
        $this->assertSame([$promotion => 1], $this->requests->countPendingForAmbassador($ambassador));
    }

    public function testAmbassadorsAreEmailedAboutRequestsAtMostOnceAnHour(): void
    {
        $promotions = new \CampusDrive\Infrastructure\Database\PromotionRepository($this->pdo);
        $promotion = $this->promotion();
        $this->assertTrue($promotions->claimJoinRequestNotification($promotion));
        $this->assertFalse($promotions->claimJoinRequestNotification($promotion));
        $this->pdo->prepare('UPDATE promotions SET join_requests_notified_at = NOW() - INTERVAL 59 MINUTE WHERE id = ?')->execute([$promotion]);
        $this->assertFalse($promotions->claimJoinRequestNotification($promotion));
        $this->pdo->prepare('UPDATE promotions SET join_requests_notified_at = NOW() - INTERVAL 61 MINUTE WHERE id = ?')->execute([$promotion]);
        $this->assertTrue($promotions->claimJoinRequestNotification($promotion));
        $this->assertTrue($promotions->claimJoinRequestNotification($this->promotion()), 'each promotion has its own hour');
    }
}
