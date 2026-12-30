<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Security\FileAccessPolicy;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

/**
 * Who may download a file through view.php, with users belonging to several promotions.
 */
final class FileAccessPolicyTest extends TestCase
{
    private PDO $pdo;
    private FileAccessPolicy $policy;
    private FileRepository $files;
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
        $this->policy = new FileAccessPolicy($this->pdo);
        $this->files = new FileRepository($this->pdo);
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
            ->execute([$id, 'view_' . bin2hex(random_bytes(6)) . '@example.com', $role]);
        $this->userIds[] = $id;
        return $id;
    }

    private function promotion(): string
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'View test', 'active', ?)")
            ->execute([$id, TestUniversity::forDomain($this->pdo)]);
        $this->promotionIds[] = $id;
        return $id;
    }

    private function file(string $promotionId, ?string $authorId, string $status = 'approved', string $processing = 'clean'): array
    {
        $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare(
            "INSERT INTO files (id, user_id, promotion_id, original_name, file_path, file_type, status, processing_status, storage_backend)
             VALUES (?, ?, ?, 'notes.pdf', ?, 'application/pdf', ?, ?, 's3')"
        )->execute([$id, $authorId, $promotionId, 'file_' . bin2hex(random_bytes(16)) . '.pdf', $status, $processing]);
        return $this->files->getFileById($id);
    }

    public function testMembersReadApprovedFilesOfTheirPromotionsOnly(): void
    {
        $a = $this->promotion();
        $b = $this->promotion();
        $c = $this->promotion();
        $user = $this->user();
        $this->memberships->addMember($a, $user);
        $this->memberships->addMember($b, $user, MembershipRepository::ROLE_AMBASSADOR);
        $author = $this->user();

        $this->assertNull($this->policy->refusal($this->file($a, $author), $user, 'student'));
        $this->assertNull($this->policy->refusal($this->file($b, $author), $user, 'student'));
        // Another promotion's file is reported as missing.
        $this->assertSame('file_not_found', $this->policy->refusal($this->file($c, $author), $user, 'student'));
    }

    public function testPendingFilesAreForTheirAuthorAndTheAmbassadorsOfTheirPromotion(): void
    {
        $a = $this->promotion();
        $b = $this->promotion();
        $author = $this->user();
        $member = $this->user();
        $ambassador = $this->user();
        $ambassadorElsewhere = $this->user();
        $this->memberships->addMember($a, $author);
        $this->memberships->addMember($a, $member);
        $this->memberships->addMember($a, $ambassador, MembershipRepository::ROLE_AMBASSADOR);
        // Ambassador of B and plain member of A: no right on A's pending files.
        $this->memberships->addMember($b, $ambassadorElsewhere, MembershipRepository::ROLE_AMBASSADOR);
        $this->memberships->addMember($a, $ambassadorElsewhere);
        $pending = $this->file($a, $author, 'pending');

        $this->assertNull($this->policy->refusal($pending, $author, 'student'));
        $this->assertNull($this->policy->refusal($pending, $ambassador, 'student'));
        $this->assertSame('file_pending_approval', $this->policy->refusal($pending, $member, 'student'));
        $this->assertSame('file_pending_approval', $this->policy->refusal($pending, $ambassadorElsewhere, 'student'));
    }

    public function testAnAuthorWhoLeftThePromotionNoLongerReadsTheirFiles(): void
    {
        $a = $this->promotion();
        $author = $this->user();
        $this->memberships->addMember($a, $author);
        $pending = $this->file($a, $author, 'pending');
        $this->memberships->removeMember($a, $author);

        $this->assertSame('file_not_found', $this->policy->refusal($pending, $author, 'student'));
    }

    public function testFilesAreOnlyServedOnceClean(): void
    {
        $a = $this->promotion();
        $ambassador = $this->user();
        $this->memberships->addMember($a, $ambassador, MembershipRepository::ROLE_AMBASSADOR);

        foreach (['uploaded', 'scanning', 'infected', 'failed'] as $processing) {
            $this->assertSame('file_not_ready', $this->policy->refusal($this->file($a, null, 'approved', $processing), $ambassador, 'student'));
        }
        $this->assertSame('file_not_ready', $this->policy->refusal($this->file($a, null, 'approved', 'scanning'), $this->user('admin'), 'admin'));
    }

    public function testAdministratorsReadEveryFileAndUnknownFilesAreMissing(): void
    {
        $a = $this->promotion();
        $admin = $this->user('admin');

        $this->assertNull($this->policy->refusal($this->file($a, null, 'pending'), $admin, 'admin'));
        $this->assertSame('file_not_found', $this->policy->refusal(null, $admin, 'admin'));
        $this->assertNull($this->files->getFileById('00000000-0000-0000-0000-000000000000'));
    }
}
