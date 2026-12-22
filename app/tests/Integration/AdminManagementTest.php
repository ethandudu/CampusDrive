<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Session\SessionPolicy;
use CampusDrive\Infrastructure\Storage\UploadStorage;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestUniversity;

final class AdminManagementTest extends TestCase
{
    private PDO $db;
    private UserRepository $users;
    private PromotionRepository $promotions;
    private FileRepository $files;
    private array $userIds = [];
    private array $promotionIds = [];
    private string $directory;

    protected function setUp(): void
    {
        $host = getenv('ADMIN_TEST_DB_HOST') ?: (getenv('DB_HOST') ?: '127.0.0.1');
        $socket = @fsockopen($host, 3306, $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host}:3306 ({$errstr})");
        }
        fclose($socket);
        $this->db = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, getenv('ADMIN_TEST_DB_NAME') ?: DB_NAME),
            getenv('ADMIN_TEST_DB_USER') ?: DB_USER,
            getenv('ADMIN_TEST_DB_PASSWORD') ?: DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        $this->users = new UserRepository($this->db);
        $this->promotions = new PromotionRepository($this->db);
        $this->files = new FileRepository($this->db);
        TestUniversity::forDomain($this->db);
        $this->directory = sys_get_temp_dir() . '/campusdrive_admin_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        foreach ($this->promotionIds as $id) {
            $stmt = $this->db->prepare('DELETE FROM promotions WHERE id = ?');
            $stmt->execute([$id]);
        }
        foreach ($this->userIds as $id) {
            $this->users->deleteUser($id);
        }
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    private function user(string $role = 'student', ?string $promotionId = null): array
    {
        $email = 'admin_test_' . bin2hex(random_bytes(8)) . '@example.com';
        $created = $this->users->createUser($email, password_hash('Password123!', PASSWORD_DEFAULT), emailVerified: true);
        if ($promotionId !== null) {
            (new MembershipRepository($this->db))->addMember(
                $promotionId,
                $created['id'],
                $role === 'ambassador' ? MembershipRepository::ROLE_AMBASSADOR : MembershipRepository::ROLE_MEMBER
            );
        }
        $user = $this->users->loginUser($email, 'Password123!')[0];
        $this->userIds[] = (string) $user['id'];
        return $user;
    }

    private function promotion(array $owner): string
    {
        $_SESSION['user_id'] = $owner['id'];
        $id = $this->promotions->createPromotion('Test promotion');
        $this->promotionIds[] = $id;
        return $id;
    }

    private function assertInvalid(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected invalid argument: ' . $message);
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function testEmailChangesValidateUniquenessAndInvalidateResetTokens(): void
    {
        $first = $this->user();
        $second = $this->user();
        $hash = hash('sha256', 'token');
        $this->assertSame($first['email'], $this->users->createPasswordResetTokenForUser($first['id'], $hash, time() + 3600));
        $this->assertNull($this->users->createPasswordResetTokenForUser('missing', hash('sha256', 'other'), time() + 3600));
        $this->assertInvalid('invalid_admin_email', fn() => $this->users->updateEmail($first['id'], 'invalid'));
        $this->assertInvalid('admin_email_taken', fn() => $this->users->updateEmail($first['id'], $second['email']));
        $newEmail = 'changed_' . bin2hex(random_bytes(8)) . '@example.com';
        $this->assertTrue($this->users->updateEmail($first['id'], $newEmail));
        $this->assertSame($newEmail, $this->users->getUserDetails($first['id'])['email']);
        $this->assertFalse($this->users->resetPasswordWithToken($hash, 'NewPassword123!'));
        $this->assertInvalid('admin_record_missing', fn() => $this->users->updateEmail('missing', $newEmail));
    }

    public function testAmbassadorMovesAndReplacementsRespectMembership(): void
    {
        $old = $this->user();
        $promotion = $this->promotion($old);
        $other = $this->user('ambassador', $promotion);
        $student = $this->user('student', $promotion);
        $outsider = $this->user();
        $memberships = new MembershipRepository($this->db);

        $this->assertInvalid('admin_confirm_ambassador_move', fn() => $this->users->updatePromotionForAdmin($old['id'], null, false));
        $this->assertInvalid('admin_record_missing', fn() => $this->users->updatePromotionForAdmin($student['id'], 'missing', false));
        $this->assertInvalid('admin_invalid_ambassador', fn() => $this->promotions->replaceAmbassador($promotion, $old['id'], $outsider['id']));
        $this->assertInvalid('admin_invalid_ambassador', fn() => $this->promotions->replaceAmbassador($promotion, $student['id'], $outsider['id']));

        $this->promotions->replaceAmbassador($promotion, $old['id'], $student['id']);
        $this->assertSame('member', $memberships->getRole($promotion, $old['id']));
        $this->assertSame('ambassador', $memberships->getRole($promotion, $student['id']));
        $this->assertSame('ambassador', $memberships->getRole($promotion, $other['id']));
        $this->assertSame('student', $this->users->getUserDetails($student['id'])['role'], 'the account role does not change');

        // Moving a member: they leave every other promotion and join the new one as a member.
        $target = $this->promotion($outsider);
        $this->users->updatePromotionForAdmin($old['id'], $target, false);
        $this->assertNull($memberships->getRole($promotion, $old['id']));
        $this->assertSame('member', $memberships->getRole($target, $old['id']));

        // The last ambassador of a promotion cannot be moved out of it, even with confirmation.
        $this->assertInvalid('last_ambassador', fn() => $this->users->updatePromotionForAdmin($outsider['id'], $promotion, true));
        $this->assertSame('ambassador', $memberships->getRole($target, $outsider['id']));

        $this->assertInvalid('admin_confirm_ambassador_move', fn() => $this->users->updatePromotionForAdmin($student['id'], null, false));
        $this->users->updatePromotionForAdmin($student['id'], null, true);
        $this->assertSame([], $memberships->listForUser($student['id']));
        $this->assertSame('ambassador', $memberships->getRole($promotion, $other['id']));
    }

    public function testLastAmbassadorRuleOnApprovalAndAccountDeletion(): void
    {
        $creator = $this->user();
        $request = $this->promotion($creator);
        $memberships = new MembershipRepository($this->db);

        // Approval: the creator is (again) the ambassador; without one, the promotion stays pending.
        $this->db->prepare('DELETE FROM promotion_members WHERE promotion_id = ?')->execute([$request]);
        $this->promotions->approvePromotion($request);
        $this->assertSame('active', $this->promotions->getPromotionStatus($request));
        $this->assertSame('ambassador', $memberships->getRole($request, $creator['id']));
        $this->assertInvalid('admin_record_missing', fn() => $this->promotions->approvePromotion($request));
        $orphan = $this->promotion($creator);
        $this->db->prepare('UPDATE promotions SET created_by = NULL WHERE id = ?')->execute([$orphan]);
        $this->db->prepare('DELETE FROM promotion_members WHERE promotion_id = ?')->execute([$orphan]);
        $this->assertInvalid('admin_promotion_without_ambassador', fn() => $this->promotions->approvePromotion($orphan));
        $this->assertSame('pending', $this->promotions->getPromotionStatus($orphan));

        // Deletion: refused for the last ambassador of an active promotion, by the user or an admin.
        $admin = $this->user();
        $this->assertInvalid('last_ambassador', fn() => $this->users->deleteAccount($creator['id']));
        $this->assertInvalid('last_ambassador', fn() => $this->users->deleteUserForAdmin($creator['id'], $admin['id']));
        $this->assertNotNull($this->users->getUserDetails($creator['id']));

        // With a second ambassador, the account goes, and its own pending request with it.
        $second = $this->user('ambassador', $request);
        $_SESSION['user_id'] = $creator['id'];
        $pending = $this->promotions->requestPromotion('Pending request');
        $this->promotionIds[] = $pending;
        $this->assertTrue($this->users->deleteAccount($creator['id']));
        $this->assertNull($this->users->getUserDetails($creator['id']));
        $this->assertNull($this->promotions->getPromotionDetails($pending));
        $this->assertSame('active', $this->promotions->getPromotionStatus($request));
        $this->assertSame('ambassador', $memberships->getRole($request, $second['id']));
    }

    public function testDeletionRetainsOrRemovesFilesAsAppropriate(): void
    {
        $owner = $this->user();
        $promotion = $this->promotion($owner);
        $student = $this->user('student', $promotion);
        $session = ['auth_fingerprint' => SessionPolicy::fingerprint($student['password'])];
        file_put_contents($this->directory . '/test.pdf', 'test');
        $this->files->createFileRecord($student['id'], $promotion, 'test.pdf', 'test.pdf', 'application/pdf');
        $this->assertInvalid('admin_cannot_delete_self', fn() => $this->users->deleteUserForAdmin($student['id'], $student['id']));
        $this->assertTrue($this->users->deleteUserForAdmin($student['id'], $owner['id']));
        $this->assertFalse(SessionPolicy::matchesUser($session, $this->users->getSessionState($student['id'])));
        $pending = $this->files->getPromotionPendingFiles($promotion);
        $this->assertCount(1, $pending);
        $this->assertNull($pending[0]['uploader_email']);
        $this->files->approvePromotionFile($promotion, $pending[0]['id']);
        $this->assertCount(1, $this->files->getPromotionFolderFiles(null, $promotion)['files']);
        $this->assertCount(1, $this->files->searchFiles('test', $promotion));
        $this->promotions->renameForAdmin($promotion, 'Renamed');
        $this->assertSame('Renamed', $this->promotions->getPromotionDetails($promotion)['name']);
        $this->assertInvalid('admin_invalid_promotion_name', fn() => $this->promotions->renameForAdmin($promotion, ' '));
        try {
            $this->promotions->deleteForAdmin($promotion, new UploadStorage($this->directory . '/missing'));
            $this->fail('Expected storage failure');
        } catch (RuntimeException $e) {
            $this->assertNotNull($this->promotions->getPromotionDetails($promotion));
        }
        $this->promotions->deleteForAdmin($promotion, new UploadStorage($this->directory));
        $this->assertFileDoesNotExist($this->directory . '/test.pdf');
        $this->assertNull($this->promotions->getPromotionDetails($promotion));
        $this->assertSame([], (new MembershipRepository($this->db))->listForUser($owner['id']));
        $this->assertSame('student', $this->users->getUserDetails($owner['id'])['role']);
    }
}
