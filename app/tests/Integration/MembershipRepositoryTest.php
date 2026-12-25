<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

final class MembershipRepositoryTest extends TestCase
{
    private PDO $pdo;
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
        $this->memberships = new MembershipRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $deletePromotion = $this->pdo->prepare('DELETE FROM promotions WHERE id = ?');
        foreach ($this->promotionIds as $id) {
            $deletePromotion->execute([$id]);
        }
        $deleteUser = $this->pdo->prepare('DELETE FROM users WHERE id = ?');
        foreach ($this->userIds as $id) {
            $deleteUser->execute([$id]);
        }
    }

    private function user(string $prefix = 'member'): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'hash', 'student')")
            ->execute([$id, $prefix . '_' . bin2hex(random_bytes(6)) . '@example.com']);
        $this->userIds[] = $id;
        return $id;
    }

    private function promotion(string $name, string $status = 'active'): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare('INSERT INTO promotions (id, name, status, university_id) VALUES (?, ?, ?, ?)')
            ->execute([$id, $name, $status, TestUniversity::forDomain($this->pdo)]);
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

    public function testAUserCanBelongToSeveralPromotionsWithADifferentRoleInEach(): void
    {
        $user = $this->user();
        $a = $this->promotion('Membership B');
        $b = $this->promotion('Membership A', 'pending');

        $this->assertTrue($this->memberships->addMember($a, $user));
        $this->assertTrue($this->memberships->addMember($b, $user, MembershipRepository::ROLE_AMBASSADOR));

        $this->assertSame('member', $this->memberships->getRole($a, $user));
        $this->assertTrue($this->memberships->isMember($a, $user));
        $this->assertFalse($this->memberships->isAmbassador($a, $user));
        $this->assertTrue($this->memberships->isAmbassador($b, $user));

        $list = $this->memberships->listForUser($user);
        $this->assertSame([$b, $a], array_column($list, 'id'));
        $this->assertSame(['ambassador', 'member'], array_column($list, 'role'));
        $this->assertSame(['pending', 'active'], array_column($list, 'status'));
    }

    public function testAddingAnExistingMemberKeepsTheirRole(): void
    {
        $user = $this->user();
        $promotion = $this->promotion('Membership keep');
        $this->memberships->addMember($promotion, $user, MembershipRepository::ROLE_AMBASSADOR);

        $this->assertFalse($this->memberships->addMember($promotion, $user));
        $this->assertSame('ambassador', $this->memberships->getRole($promotion, $user));
        $this->assertRefused('invalid_membership_role', fn() => $this->memberships->addMember($promotion, $this->user(), 'admin'));
    }

    public function testNonMembersHaveNoRole(): void
    {
        $promotion = $this->promotion('Membership none');
        $outsider = $this->user('outsider');

        $this->assertNull($this->memberships->getRole($promotion, $outsider));
        $this->assertFalse($this->memberships->isMember($promotion, $outsider));
        $this->assertFalse($this->memberships->isAmbassador($promotion, $outsider));
        $this->assertSame([], $this->memberships->listForUser($outsider));
        $this->assertRefused('membership_missing', fn() => $this->memberships->setRole($promotion, $outsider, 'ambassador'));
        $this->assertRefused('membership_missing', fn() => $this->memberships->removeMember($promotion, $outsider));
    }

    public function testListMembersPutsAmbassadorsFirst(): void
    {
        $promotion = $this->promotion('Membership list');
        $member = $this->user('a_member');
        $ambassador = $this->user('z_ambassador');
        $this->memberships->addMember($promotion, $member);
        $this->memberships->addMember($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);

        $members = $this->memberships->listMembers($promotion);
        $this->assertSame([$ambassador, $member], array_column($members, 'id'));
        $this->assertSame(1, $this->memberships->countAmbassadors($promotion));
    }

    public function testThePromotionKeepsAtLeastOneAmbassador(): void
    {
        $promotion = $this->promotion('Membership last');
        $first = $this->user('first');
        $second = $this->user('second');
        $this->memberships->addMember($promotion, $first, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->addMember($promotion, $second);

        $this->assertSame([$promotion], $this->memberships->promotionsWhereLastAmbassador($first));
        $this->assertRefused('last_ambassador', fn() => $this->memberships->setRole($promotion, $first, 'member'));
        $this->assertRefused('last_ambassador', fn() => $this->memberships->removeMember($promotion, $first));
        $this->assertTrue($this->memberships->isAmbassador($promotion, $first));

        $this->memberships->setRole($promotion, $second, MembershipRepository::ROLE_AMBASSADOR);
        $this->assertSame([], $this->memberships->promotionsWhereLastAmbassador($first));
        $this->memberships->setRole($promotion, $first, MembershipRepository::ROLE_MEMBER);
        $this->assertSame('member', $this->memberships->getRole($promotion, $first));
        $this->assertSame([$promotion], $this->memberships->promotionsWhereLastAmbassador($second));

        $this->memberships->removeMember($promotion, $first);
        $this->assertFalse($this->memberships->isMember($promotion, $first));
        // A plain member can always leave.
        $this->memberships->addMember($promotion, $first);
        $this->memberships->removeMember($promotion, $first);
        $this->assertFalse($this->memberships->isMember($promotion, $first));
    }

    public function testRemovingOnlyMembersLeavesAmbassadorsInPlace(): void
    {
        $promotion = $this->promotion('Only members');
        $first = $this->user();
        $second = $this->user();
        $member = $this->user();
        $this->memberships->addMember($promotion, $first, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->addMember($promotion, $second, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->addMember($promotion, $member);

        $this->assertRefused('member_is_ambassador', fn() => $this->memberships->removeMember($promotion, $second, onlyMembers: true));
        $this->assertTrue($this->memberships->isAmbassador($promotion, $second));
        $this->memberships->removeMember($promotion, $member, onlyMembers: true);
        $this->assertFalse($this->memberships->isMember($promotion, $member));
    }

    public function testAmbassadorAccountsLeaveOutTheGivenUsers(): void
    {
        $promotion = $this->promotion('Ambassador emails');
        $first = $this->user();
        $second = $this->user();
        $third = $this->user();
        $member = $this->user();
        foreach ([$first, $second, $third] as $id) {
            $this->memberships->addMember($promotion, $id, MembershipRepository::ROLE_AMBASSADOR);
        }
        $this->memberships->addMember($promotion, $member);
        $email = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
        $emailOf = function (string $id) use ($email): string {
            $email->execute([$id]);
            return (string) $email->fetchColumn();
        };

        $all = array_column($this->memberships->ambassadorAccounts($promotion), 'email');
        $this->assertEqualsCanonicalizing([$emailOf($first), $emailOf($second), $emailOf($third)], $all);
        // The new ambassador and the one who appointed them are not told.
        $this->pdo->prepare("UPDATE users SET language = 'en' WHERE id = ?")->execute([$second]);
        $this->assertSame([['id' => $second, 'email' => $emailOf($second), 'language' => 'en']], $this->memberships->ambassadorAccounts($promotion, [$first, $third]));
    }

    public function testSettingTheSameRoleChangesNothing(): void
    {
        $promotion = $this->promotion('Membership same');
        $ambassador = $this->user();
        $this->memberships->addMember($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);

        // The only ambassador stays one: not a demotion, so not refused.
        $this->memberships->setRole($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);
        $this->assertTrue($this->memberships->isAmbassador($promotion, $ambassador));
    }

    public function testMembershipsDisappearWithThePromotionOrTheUser(): void
    {
        $promotion = $this->promotion('Membership cascade');
        $user = $this->user();
        $this->memberships->addMember($promotion, $user);

        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$user]);
        $this->assertSame([], $this->memberships->listMembers($promotion));

        $other = $this->user();
        $this->memberships->addMember($promotion, $other);
        $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$promotion]);
        $this->assertSame([], $this->memberships->listForUser($other));
    }

    public function testAdminAddsAccountsOfThePromotionsUniversityOnly(): void
    {
        $promotion = $this->promotion('Admin add');
        $member = $this->user();
        $ambassador = $this->user();
        $inactive = $this->user();
        $this->pdo->prepare("UPDATE users SET activation_token = ? WHERE id = ?")->execute([bin2hex(random_bytes(8)), $inactive]);
        $outsider = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'hash', 'student')")
            ->execute([$outsider, 'outsider_' . bin2hex(random_bytes(6)) . '@unknown-university.test']);
        $this->userIds[] = $outsider;

        $this->memberships->addMemberForAdmin($promotion, $member, MembershipRepository::ROLE_MEMBER);
        $this->memberships->addMemberForAdmin($promotion, $ambassador, MembershipRepository::ROLE_AMBASSADOR);
        $this->assertSame('member', $this->memberships->getRole($promotion, $member));
        $this->assertSame('ambassador', $this->memberships->getRole($promotion, $ambassador));

        $this->assertRefused('admin_already_member', fn() => $this->memberships->addMemberForAdmin($promotion, $member, 'ambassador'));
        $this->assertSame('member', $this->memberships->getRole($promotion, $member));
        $this->assertRefused('admin_member_other_university', fn() => $this->memberships->addMemberForAdmin($promotion, $outsider, 'member'));
        $this->assertRefused('admin_member_not_activated', fn() => $this->memberships->addMemberForAdmin($promotion, $inactive, 'ambassador'));
        $this->memberships->addMemberForAdmin($promotion, $inactive, MembershipRepository::ROLE_MEMBER);
        $this->assertRefused('admin_member_not_activated', fn() => $this->memberships->setRoleForAdmin($promotion, $inactive, 'ambassador'));
        $this->assertRefused('admin_record_missing', fn() => $this->memberships->addMemberForAdmin('00000000-0000-0000-0000-000000000000', $outsider, 'member'));
        $this->assertRefused('admin_record_missing', fn() => $this->memberships->addMemberForAdmin($promotion, '00000000-0000-0000-0000-000000000000', 'member'));
        $this->assertRefused('invalid_membership_role', fn() => $this->memberships->addMemberForAdmin($promotion, $outsider, 'admin'));
    }

    public function testAdminTakesTheRoleAwayButAnActivePromotionKeepsAnAmbassador(): void
    {
        $active = $this->promotion('Admin roles');
        $pending = $this->promotion('Admin roles pending', 'pending');
        $first = $this->user();
        $second = $this->user();
        $this->memberships->addMember($active, $first, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->addMember($active, $second, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->addMember($pending, $first, MembershipRepository::ROLE_AMBASSADOR);

        // Another ambassador remains: the admin takes the role away, then removes the member.
        $this->memberships->setRoleForAdmin($active, $second, MembershipRepository::ROLE_MEMBER);
        $this->assertSame('member', $this->memberships->getRole($active, $second));
        $this->assertRefused('last_ambassador', fn() => $this->memberships->setRoleForAdmin($active, $first, 'member'));
        $this->assertRefused('last_ambassador', fn() => $this->memberships->removeMemberForAdmin($active, $first));
        $this->memberships->setRoleForAdmin($active, $second, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->removeMemberForAdmin($active, $first);
        $this->assertNull($this->memberships->getRole($active, $first));

        // A pending promotion may lose its last ambassador: its approval will be refused.
        $this->memberships->removeMemberForAdmin($pending, $first);
        $this->assertSame(0, $this->memberships->countAmbassadors($pending));
        $this->assertRefused('membership_missing', fn() => $this->memberships->removeMemberForAdmin($pending, $first));

        // The ambassadors' own operations keep the rule for pending promotions too.
        $this->memberships->addMember($pending, $first, MembershipRepository::ROLE_AMBASSADOR);
        $this->assertRefused('last_ambassador', fn() => $this->memberships->removeMember($pending, $first));
    }
}
