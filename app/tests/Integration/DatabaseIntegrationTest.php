<?php

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Session\SessionPolicy;
use Tests\Support\TestUniversity;

/**
 * These tests exercise the database repositories against a real MySQL/MariaDB
 * instance using the schema defined in init.sql. They are skipped when no
 * database is reachable (e.g. running "composer test" locally without
 * Docker), and run for real in the GitHub Actions workflow, which starts a
 * MariaDB service and loads init.sql before executing the suite.
 */
final class DatabaseIntegrationTest extends TestCase
{
    private UserRepository $users;
    private PromotionRepository $promotions;
    private FileRepository $files;

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('DB_PORT') ?: 3306);

        $socket = @fsockopen($host, $port, $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host}:{$port} ({$errstr})");
        }
        fclose($socket);

        $_SESSION = [];
        $pdo = DatabaseConnection::getConnection();
        $this->users = new UserRepository($pdo);
        $this->promotions = new PromotionRepository($pdo);
        $this->files = new FileRepository($pdo);
        TestUniversity::forDomain($pdo);
    }

    public function testCreateAndLoginUser(): void
    {
        $email = 'integration_' . bin2hex(random_bytes(4)) . '@example.com';
        $password = password_hash('Secret123!', PASSWORD_DEFAULT);

        $this->assertNotEmpty($this->users->createUser($email, $password, emailVerified: true)['id']);

        $user = $this->users->loginUser($email, 'Secret123!');
        $this->assertNotNull($user);
        $this->assertSame($email, $user[0]['email']);
        $this->assertSame('student', $user[0]['role']);
    }

    public function testLoginFailsWithWrongPassword(): void
    {
        $email = 'integration_' . bin2hex(random_bytes(4)) . '@example.com';
        $password = password_hash('Secret123!', PASSWORD_DEFAULT);

        $this->users->createUser($email, $password, emailVerified: true);

        $this->assertNull($this->users->loginUser($email, 'WrongPassword!'));
    }

    public function testPasswordChangeInvalidatesTheSessionFingerprint(): void
    {
        $email = 'session_' . bin2hex(random_bytes(4)) . '@example.com';
        $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true);
        $user = $this->users->loginUser($email, 'Secret123!');
        $session = ['auth_fingerprint' => SessionPolicy::fingerprint($user[0]['password'])];

        $this->assertTrue(SessionPolicy::matchesUser($session, $this->users->getSessionState($user[0]['id'])));

        $this->assertTrue($this->users->updateUserPassword($user[0]['id'], 'Secret123!', 'NewSecret456!'));

        $this->assertFalse(SessionPolicy::matchesUser($session, $this->users->getSessionState($user[0]['id'])));
    }

    public function testFailedPasswordChangeOutputsNothingAndKeepsTheSession(): void
    {
        $email = 'session_' . bin2hex(random_bytes(4)) . '@example.com';
        $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true);
        $user = $this->users->loginUser($email, 'Secret123!');
        $session = ['auth_fingerprint' => SessionPolicy::fingerprint($user[0]['password'])];

        $this->expectOutputString('');
        $this->assertFalse($this->users->updateUserPassword($user[0]['id'], 'WrongPassword!', 'NewSecret456!'));

        $this->assertTrue(SessionPolicy::matchesUser($session, $this->users->getSessionState($user[0]['id'])));
    }

    public function testSessionStateIsMissingForADeletedUser(): void
    {
        $email = 'session_' . bin2hex(random_bytes(4)) . '@example.com';
        $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true);
        $user = $this->users->loginUser($email, 'Secret123!');

        $this->users->deleteUser($user[0]['id']);

        $this->assertNull($this->users->getSessionState($user[0]['id']));
    }

    public function testPromotionLifecycle(): void
    {
        $email = 'ambassador_' . bin2hex(random_bytes(4)) . '@example.com';
        $created = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT));
        $this->assertTrue($this->users->activateUser($created['activation_token'], 'Secret123!'));
        $user = $this->users->loginUser($email, 'Secret123!');

        $_SESSION['user_id'] = $user[0]['id'];

        $promotionId = $this->promotions->createPromotion('Integration Test Promotion');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $promotionId
        );
        $this->assertSame('pending', $this->promotions->getPromotionStatus($promotionId));

        $this->assertTrue($this->promotions->updatePromotionStatus($promotionId, 'active'));
        $this->assertSame('active', $this->promotions->getPromotionStatus($promotionId));

        $details = $this->promotions->getPromotionDetails($promotionId);
        $this->assertSame('Integration Test Promotion', $details['name']);

        $this->assertTrue($this->promotions->updateAnnouncement($promotionId, 'Important update', false));
        $this->assertSame(0, (int) $this->promotions->getAnnouncementDetails($promotionId)['announcement_enabled']);
        $this->assertNull($this->promotions->getEnabledAnnouncement($promotionId));

        $this->assertTrue($this->promotions->updateAnnouncement($promotionId, 'Important update', true));
        $this->assertSame('Important update', $this->promotions->getEnabledAnnouncement($promotionId));
    }

    public function testPromotionBelongsToTheUniversityOfItsCreator(): void
    {
        $email = 'creator_' . bin2hex(random_bytes(4)) . '@example.com';
        $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true);
        $_SESSION['user_id'] = $this->users->loginUser($email, 'Secret123!')[0]['id'];

        $promotionId = $this->promotions->createPromotion('University Test Promotion');
        try {
            $details = $this->promotions->getPromotionDetails($promotionId);
            $this->assertSame(TestUniversity::forDomain(DatabaseConnection::getConnection()), $details['university_id']);
            $this->assertSame('hidden', $details['visibility']);
            $this->assertSame('invite', $details['join_policy']);
        } finally {
            $this->promotions->deletePendingPromotion($promotionId);
        }
    }

    public function testTheCreatorBecomesAmbassadorAndCanOnlyHaveOnePendingRequest(): void
    {
        $email = 'requester_' . bin2hex(random_bytes(4)) . '@example.com';
        $userId = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true)['id'];
        $_SESSION['user_id'] = $userId;
        $memberships = new MembershipRepository(DatabaseConnection::getConnection());

        $promotionId = $this->promotions->requestPromotion('  Requested promotion  ');
        try {
            $this->assertSame('Requested promotion', $this->promotions->getPromotionDetails($promotionId)['name']);
            $this->assertTrue($memberships->isAmbassador($promotionId, $userId));
            $this->assertSame($promotionId, $this->promotions->getPendingRequest($userId)['id']);
            try {
                $this->promotions->requestPromotion('Another one');
                $this->fail('A second pending request was accepted.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('promotion_request_pending', $e->getMessage());
            }

            $this->promotions->updatePromotionStatus($promotionId, 'active');
            $this->assertNull($this->promotions->getPendingRequest($userId));
            $second = $this->promotions->requestPromotion('Another one');
            $this->promotions->deletePendingPromotion($second);
        } finally {
            DatabaseConnection::getConnection()->prepare('DELETE FROM promotions WHERE id = ?')->execute([$promotionId]);
        }
        foreach (['', '   ', str_repeat('a', 256)] as $name) {
            try {
                $this->promotions->requestPromotion($name);
                $this->fail('Invalid name accepted.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('admin_invalid_promotion_name', $e->getMessage());
            }
        }
    }

    public function testPromotionCreationIsRefusedOutsideAKnownUniversity(): void
    {
        $email = 'outsider_' . bin2hex(random_bytes(4)) . '@unknown-' . bin2hex(random_bytes(4)) . '.org';
        $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true);
        $_SESSION['user_id'] = $this->users->loginUser($email, 'Secret123!')[0]['id'];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('promotion_university_unknown');
        $this->promotions->createPromotion('Outsider Promotion');
    }

    public function testFolderCreationAndListing(): void
    {
        $email = 'folderowner_' . bin2hex(random_bytes(4)) . '@example.com';
        $created = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT));
        $this->assertTrue($this->users->activateUser($created['activation_token'], 'Secret123!'));
        $user = $this->users->loginUser($email, 'Secret123!');
        $_SESSION['user_id'] = $user[0]['id'];

        $promotionId = $this->promotions->createPromotion('Folder Test Promotion');

        $folderId = $this->files->createFolder($promotionId, null, 'Root Folder');
        $this->assertIsString($folderId);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $folderId
        );

        $folders = $this->files->getPromotionFolders($promotionId);
        $this->assertNotEmpty($folders);
        $this->assertSame('Root Folder', $folders[0]['name']);

        $this->assertTrue($this->files->createFileRecord($user[0]['id'], $promotionId, 'Original name.pdf', 'unused.pdf', 'application/pdf'));
        $fileId = (string) $this->files->getPromotionPendingFiles($promotionId)[0]['id'];
        $this->assertTrue($this->files->approvePromotionFile($promotionId, $fileId));
        $this->assertTrue($this->promotions->renamePromotionFile($fileId, $promotionId, 'Renamed document.pdf'));
        $this->assertSame('Renamed document.pdf', $this->files->getFile($promotionId, $fileId)['original_name']);
        // A file cannot be renamed into a program: the extension of its real type is added.
        $this->assertTrue($this->promotions->renamePromotionFile($fileId, $promotionId, 'exam.bat'));
        $this->assertSame('exam.bat.pdf', $this->files->getFile($promotionId, $fileId)['original_name']);
        $this->assertFalse($this->promotions->renamePromotionFile($fileId, '00000000-0000-0000-0000-000000000000', 'Wrong promotion.pdf'));
    }
}
