<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Security\PromotionAccess;
use CampusDrive\Infrastructure\Security\PromotionAccessDenied;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

final class PromotionAccessTest extends TestCase
{
    private PDO $pdo;
    private PromotionAccess $access;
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
        $this->access = new PromotionAccess($this->pdo);
        $this->memberships = new MembershipRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $stmt = $this->pdo->prepare('DELETE FROM promotions WHERE id = ?');
        foreach ($this->promotionIds as $id) {
            $stmt->execute([$id]);
        }
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = ?');
        foreach ($this->userIds as $id) {
            $stmt->execute([$id]);
        }
    }

    private function user(string $role = 'student'): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'hash', ?)")
            ->execute([$id, 'access_' . bin2hex(random_bytes(6)) . '@example.com', $role]);
        $this->userIds[] = $id;
        return $id;
    }

    private function promotion(string $status = 'active'): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Access test', ?, ?)")
            ->execute([$id, $status, TestUniversity::forDomain($this->pdo)]);
        $this->promotionIds[] = $id;
        return $id;
    }

    private function assertDenied(string $reason, callable $check, ?string $promotionId = null): void
    {
        try {
            $check();
            $this->fail('Access granted, expected: ' . $reason);
        } catch (PromotionAccessDenied $denied) {
            $this->assertSame($reason, $denied->reason());
            $this->assertSame($promotionId, $denied->promotionId);
        }
    }

    public function testMembersAndAmbassadorsGetTheirRoleAndThePromotion(): void
    {
        $promotion = $this->promotion();
        $member = $this->user();
        $ambassador = $this->user();
        $this->memberships->addMember($promotion, $member);
        $this->memberships->addMember($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);

        $access = $this->access->member($member, $promotion);
        $this->assertSame('member', $access['role']);
        $this->assertSame($promotion, $access['promotion']['id']);
        $this->assertSame('ambassador', $this->access->member($ambassador, $promotion)['role']);
        $this->assertSame('ambassador', $this->access->ambassador($ambassador, $promotion)['role']);
        $this->assertSame($promotion, $this->access->ambassador($ambassador, strtoupper($promotion))['promotion']['id']);
    }

    public function testAMemberIsNotAnAmbassador(): void
    {
        $promotion = $this->promotion();
        $member = $this->user();
        $this->memberships->addMember($promotion, $member);

        $this->assertDenied('not_ambassador', fn() => $this->access->ambassador($member, $promotion), $promotion);
    }

    public function testAnotherPromotionLooksLikeAMissingOne(): void
    {
        $own = $this->promotion();
        $other = $this->promotion();
        $user = $this->user();
        $this->memberships->addMember($own, $user, MembershipRepository::ROLE_AMBASSADOR);

        foreach ([$other, '00000000-0000-0000-0000-000000000000'] as $promotion) {
            $this->assertDenied('promotion_missing', fn() => $this->access->member($user, $promotion));
            $this->assertDenied('promotion_missing', fn() => $this->access->ambassador($user, $promotion));
        }
    }

    public function testAdminsAreNotMembersOfEveryPromotion(): void
    {
        $promotion = $this->promotion();
        $admin = $this->user('admin');

        $this->assertDenied('promotion_missing', fn() => $this->access->member($admin, $promotion));
    }

    public function testMalformedPromotionIdsAreRefused(): void
    {
        $user = $this->user();
        foreach ([null, '', 'not-a-uuid', ['array'], 42, "' OR 1=1 --"] as $value) {
            $this->assertDenied('promotion_missing', fn() => $this->access->member($user, $value));
        }
    }

    public function testAPendingPromotionIsRefusedUnlessAllowed(): void
    {
        $promotion = $this->promotion('pending');
        $ambassador = $this->user();
        $this->memberships->addMember($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);

        $this->assertDenied('promotion_inactive', fn() => $this->access->member($ambassador, $promotion), $promotion);
        $this->assertDenied('promotion_inactive', fn() => $this->access->ambassador($ambassador, $promotion), $promotion);
        $this->assertSame('ambassador', $this->access->member($ambassador, $promotion, requireActive: false)['role']);
    }

    public function testARemovedMembershipIsRefusedAtOnce(): void
    {
        $promotion = $this->promotion();
        $member = $this->user();
        $this->memberships->addMember($promotion, $member);
        $this->access->member($member, $promotion);

        $this->memberships->removeMember($promotion, $member);

        $this->assertDenied('promotion_missing', fn() => $this->access->member($member, $promotion));
    }
}
