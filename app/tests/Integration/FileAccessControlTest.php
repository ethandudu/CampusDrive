<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

/**
 * An ambassador acts with the promotion id from their session: every approve / reject / delete
 * must only affect files and folders of that promotion, never another promotion's.
 */
final class FileAccessControlTest extends TestCase
{
    private PDO $pdo;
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
        $this->pdo = DatabaseConnection::getConnection();
        $this->users = new UserRepository($this->pdo);
        $this->promotions = new PromotionRepository($this->pdo);
        $this->files = new FileRepository($this->pdo);
        TestUniversity::forDomain($this->pdo);
    }

    /** @return array{0: string, 1: string} [promotion id, uploader user id] */
    private function createPromotionWithUploader(string $name): array
    {
        $email = 'acl_' . bin2hex(random_bytes(4)) . '@example.com';
        $created = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT));
        $this->users->activateUser($created['activation_token'], 'Secret123!');
        $user = $this->users->loginUser($email, 'Secret123!');
        $_SESSION['user_id'] = $user[0]['id'];

        return [$this->promotions->createPromotion($name), (string) $user[0]['id']];
    }

    private function createFile(string $promotionId, string $userId, ?string $folderId = null): string
    {
        $name = 'acl_' . bin2hex(random_bytes(4)) . '.pdf';
        $this->files->createFileRecord($userId, $promotionId, $name, 'missing_' . $name, 'application/pdf', $folderId);
        $stmt = $this->pdo->prepare('SELECT id FROM files WHERE original_name = ?');
        $stmt->execute([$name]);
        return (string) $stmt->fetchColumn();
    }

    private function fileStatus(string $fileId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM files WHERE id = ?');
        $stmt->execute([$fileId]);
        $status = $stmt->fetchColumn();
        return $status === false ? null : (string) $status;
    }

    private function folderExists(string $folderId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM folders WHERE id = ?');
        $stmt->execute([$folderId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function testCannotApproveAFileOfAnotherPromotion(): void
    {
        [$promoA] = $this->createPromotionWithUploader('ACL A');
        [$promoB, $userB] = $this->createPromotionWithUploader('ACL B');
        $fileB = $this->createFile($promoB, $userB);

        $this->files->approvePromotionFile($promoA, $fileB);

        $this->assertSame('pending', $this->fileStatus($fileB));
    }

    public function testCannotRejectOrDeleteAFileOfAnotherPromotion(): void
    {
        [$promoA] = $this->createPromotionWithUploader('ACL A');
        [$promoB, $userB] = $this->createPromotionWithUploader('ACL B');
        $fileB = $this->createFile($promoB, $userB);

        $this->files->rejectPromotionFile($promoA, $fileB);

        $this->assertSame('pending', $this->fileStatus($fileB), 'Another promotion\'s file row was deleted');
    }

    public function testCannotDeleteAFolderOfAnotherPromotion(): void
    {
        [$promoA] = $this->createPromotionWithUploader('ACL A');
        [$promoB, $userB] = $this->createPromotionWithUploader('ACL B');
        $folderB = $this->files->createFolder($promoB, null, 'B folder');
        $fileB = $this->createFile($promoB, $userB, $folderB);

        $this->assertFalse($this->files->deletePromotionFolder($promoA, $folderB));

        $this->assertTrue($this->folderExists($folderB));
        $this->assertSame('pending', $this->fileStatus($fileB));
    }

    public function testCannotCreateAFolderInsideAFolderOfAnotherPromotion(): void
    {
        [$promoA] = $this->createPromotionWithUploader('ACL A');
        [$promoB] = $this->createPromotionWithUploader('ACL B');
        $folderB = $this->files->createFolder($promoB, null, 'B folder');

        $this->expectException(\RuntimeException::class);
        $this->files->createFolder($promoA, $folderB, 'Intruder');
    }

    public function testCanCreateRootAndNestedFoldersInOwnPromotion(): void
    {
        [$promoA] = $this->createPromotionWithUploader('ACL A');
        $root = $this->files->createFolder($promoA, null, 'Root');
        $nested = $this->files->createFolder($promoA, $root, 'Nested');

        $this->assertTrue($this->folderExists($root));
        $this->assertTrue($this->folderExists($nested));
    }

    public function testCanApproveAndRejectOwnFiles(): void
    {
        [$promoA, $userA] = $this->createPromotionWithUploader('ACL A');
        $toApprove = $this->createFile($promoA, $userA);
        $toReject = $this->createFile($promoA, $userA);

        $this->files->approvePromotionFile($promoA, $toApprove);
        $this->files->rejectPromotionFile($promoA, $toReject);

        $this->assertSame('approved', $this->fileStatus($toApprove));
        $this->assertNull($this->fileStatus($toReject));
    }

    /** These lists go to every member as JSON; only the ambassadors' approval list names the uploader. */
    public function testFileListsDoNotRevealTheUploader(): void
    {
        [$promotion, $user] = $this->createPromotionWithUploader('ACL A');
        $folder = $this->files->createFolder($promotion, null, 'Folder');
        foreach ([$this->createFile($promotion, $user), $this->createFile($promotion, $user, $folder)] as $file) {
            $this->files->approvePromotionFile($promotion, $file);
        }

        $lists = [
            'root' => $this->files->getPromotionFolderFiles(null, $promotion)['files'],
            'folder' => $this->files->getPromotionFolderFiles($folder, $promotion)['files'],
            'search' => $this->files->searchFiles('acl_', $promotion),
        ];
        foreach ($lists as $name => $files) {
            $this->assertNotEmpty($files, $name);
            $this->assertStringNotContainsString('@example.com', (string) json_encode($files), $name);
            $this->assertStringNotContainsString($user, (string) json_encode($files), $name);
        }
    }

    public function testSearchFindsNamesWithSpecialCharacters(): void
    {
        [$promotion, $user] = $this->createPromotionWithUploader('ACL A');
        $file = $this->createFile($promotion, $user);
        $this->files->approvePromotionFile($promotion, $file);
        $this->assertTrue($this->promotions->renamePromotionFile($file, $promotion, "L'examen R&D.pdf"));
        $folder = $this->files->createFolder($promotion, null, "L'examen R&D");

        foreach (["l'examen", 'R&D', " L'examen R&D "] as $term) {
            $this->assertSame([$file], array_column($this->files->searchFiles($term, $promotion), 'id'), $term);
            $this->assertSame([$folder], array_column($this->files->searchFolders($term, $promotion), 'id'), $term);
        }
    }

    public function testCanDeleteOwnFolderContainingFilesAndSubfolders(): void
    {
        [$promoA, $userA] = $this->createPromotionWithUploader('ACL A');
        $parent = $this->files->createFolder($promoA, null, 'Parent');
        $child = $this->files->createFolder($promoA, $parent, 'Child');
        $fileInParent = $this->createFile($promoA, $userA, $parent);
        $fileInChild = $this->createFile($promoA, $userA, $child);

        $this->assertTrue($this->files->deletePromotionFolder($promoA, $parent));

        $this->assertFalse($this->folderExists($parent));
        $this->assertFalse($this->folderExists($child));
        $this->assertNull($this->fileStatus($fileInParent));
        $this->assertNull($this->fileStatus($fileInChild));
    }
}
