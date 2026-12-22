<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\InvitationRepository;
use CampusDrive\Infrastructure\Database\UniversityRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * An ambassador can only invite students of their promotion's university (ambassador.php).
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
}
