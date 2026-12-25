<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\InvitationRepository;
use CampusDrive\Infrastructure\Database\UniversityRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * An ambassador can only invite students of their promotion's university who are not members yet
 * (ambassador.php); invitations expire and can be sent again.
 */
final class InvitationUniversityTest extends TestCase
{
    private PDO $pdo;
    private InvitationRepository $invitations;
    private string $suffix;
    /** @var list<string> */
    private array $universityIds = [];
    private string $promotionId;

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
        $this->invitations = new InvitationRepository($this->pdo);
        $universities = new UniversityRepository($this->pdo);
        $this->suffix = bin2hex(random_bytes(4));
        $this->universityIds[] = $own = $universities->createUniversity(
            "Invitation own {$this->suffix}",
            ["etu.own-{$this->suffix}.fr", "staff.own-{$this->suffix}.fr"]
        );
        $this->universityIds[] = $universities->createUniversity("Invitation other {$this->suffix}", ["etu.other-{$this->suffix}.fr"]);
        $this->promotionId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Invitation test', 'active', ?)")
            ->execute([$this->promotionId, $own]);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->prepare('DELETE FROM users WHERE email LIKE ?')->execute(["%@etu.own-{$this->suffix}.fr"]);
        if (isset($this->promotionId)) {
            $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$this->promotionId]);
        }
        $stmt = $this->pdo->prepare('DELETE FROM universities WHERE id = ?');
        foreach ($this->universityIds as $id) {
            $stmt->execute([$id]);
        }
    }

    public function testStudentsOfThePromotionsUniversityCanBeInvited(): void
    {
        $this->assertNull($this->invitations->inviteeRefusal("jane@etu.own-{$this->suffix}.fr", $this->promotionId));
        $this->assertNull($this->invitations->inviteeRefusal("john@staff.own-{$this->suffix}.fr", $this->promotionId));
        $this->assertNull($this->invitations->inviteeRefusal("JANE@ETU.OWN-{$this->suffix}.FR", $this->promotionId));
    }

    public function testStudentsOfAnotherUniversityAreRefused(): void
    {
        $this->assertSame(
            'invite_other_university',
            $this->invitations->inviteeRefusal("jane@etu.other-{$this->suffix}.fr", $this->promotionId)
        );
    }

    public function testAddressesOutsideAnyUniversityAreRefused(): void
    {
        $this->assertSame('invalid_email_domain', $this->invitations->inviteeRefusal("jane@unknown-{$this->suffix}.fr", $this->promotionId));
        // A subdomain of a listed domain is not listed.
        $this->assertSame('invalid_email_domain', $this->invitations->inviteeRefusal("jane@x.etu.own-{$this->suffix}.fr", $this->promotionId));
        $this->assertSame('invalid_email_domain', $this->invitations->inviteeRefusal('not-an-email', $this->promotionId));
    }

    public function testAnUnknownPromotionIsRefused(): void
    {
        $this->assertSame(
            'invalid_email_domain',
            $this->invitations->inviteeRefusal("jane@etu.own-{$this->suffix}.fr", '00000000-0000-0000-0000-000000000000')
        );
    }

    public function testMembersCannotBeInvitedAgainButFormerMembersCan(): void
    {
        $email = "member@etu.own-{$this->suffix}.fr";
        $userId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'x', 'student')")->execute([$userId, $email]);
        $member = $this->pdo->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')");
        $member->execute([$this->promotionId, $userId]);
        $this->assertSame('invite_already_member', $this->invitations->inviteeRefusal($email, $this->promotionId));
        $this->assertSame('invite_already_member', $this->invitations->inviteeRefusal(strtoupper($email), $this->promotionId));

        $this->pdo->prepare('DELETE FROM promotion_members WHERE promotion_id = ? AND user_id = ?')->execute([$this->promotionId, $userId]);
        $this->assertNull($this->invitations->inviteeRefusal($email, $this->promotionId));
    }

    public function testInvitationsExpireAfterSevenDaysAndCanBeSentAgain(): void
    {
        $email = "jane@etu.own-{$this->suffix}.fr";
        $this->assertTrue($this->invitations->createInvitation($email, $this->promotionId, 'token-a-' . $this->suffix));
        $invitation = $this->invitations->getInvitationByToken('token-a-' . $this->suffix);
        $this->assertNotNull($invitation);
        $lifetime = strtotime($invitation['expires_at']) - strtotime($invitation['created_at']);
        $this->assertEqualsWithDelta(InvitationRepository::LIFETIME_DAYS * 86400, $lifetime, 5);
        $this->assertTrue($this->invitations->checkIfEmailIsAlreadyInvited($email, $this->promotionId));
        $this->assertSame(['pending'], array_column($this->invitations->getPromotionInvitations($this->promotionId), 'state'));

        // Expired: no longer usable, no longer blocking, shown as expired, replaced by a new invitation.
        $this->pdo->prepare('UPDATE invitations SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE token = ?')->execute([hash('sha256', 'token-a-' . $this->suffix)]);
        $this->assertNull($this->invitations->getInvitationByToken('token-a-' . $this->suffix));
        $this->assertNull($this->invitations->consumeInvitation('token-a-' . $this->suffix));
        $this->assertFalse($this->invitations->checkIfEmailIsAlreadyInvited($email, $this->promotionId));
        $this->assertSame(['expired'], array_column($this->invitations->getPromotionInvitations($this->promotionId), 'state'));
        $this->invitations->createInvitation($email, $this->promotionId, 'token-b-' . $this->suffix);
        $list = $this->invitations->getPromotionInvitations($this->promotionId);
        $this->assertSame(['pending'], array_column($list, 'state'));
        $this->assertSame(hash('sha256', 'token-b-' . $this->suffix), $list[0]['token']);
        $this->assertNull($this->invitations->getInvitationByToken($list[0]['token']), 'What the database holds must not open the link.');

        // Used: no longer blocking either, and kept in the list.
        $this->assertNotNull($this->invitations->consumeInvitation('token-b-' . $this->suffix));
        // Created a minute ago, so that the list order (newest first) does not depend on the clock.
        $this->pdo->prepare('UPDATE invitations SET created_at = NOW() - INTERVAL 1 MINUTE WHERE token = ?')->execute([hash('sha256', 'token-b-' . $this->suffix)]);
        $this->assertFalse($this->invitations->checkIfEmailIsAlreadyInvited($email, $this->promotionId));
        $this->invitations->createInvitation($email, $this->promotionId, 'token-c-' . $this->suffix);
        $this->assertSame(['pending', 'used'], array_column($this->invitations->getPromotionInvitations($this->promotionId), 'state'));
        $this->assertTrue($this->invitations->checkIfEmailIsAlreadyInvited($email, $this->promotionId));
    }
}
