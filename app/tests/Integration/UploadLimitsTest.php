<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\FileRepository;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Storage\UploadLimitException;
use CampusDrive\Infrastructure\Storage\UploadService;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArrayJobQueue;
use Tests\Support\InMemoryFileStorage;
use Tests\Support\TestUniversity;

/** One person cannot fill the storage or the scan queue (UploadService). */
final class UploadLimitsTest extends TestCase
{
    private PDO $pdo;
    private InMemoryFileStorage $storage;
    private UploadService $uploads;
    private string $userId;
    /** @var list<string> */
    private array $promotions = [];
    private string $path;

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
        $this->storage = new InMemoryFileStorage();
        $this->uploads = new UploadService($this->pdo, $this->storage, new ArrayJobQueue());
        $this->userId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO users (id, email, password) VALUES (?, ?, 'x')")
            ->execute([$this->userId, 'uploads_' . bin2hex(random_bytes(6)) . '@example.com']);
        for ($i = 0; $i < 2; $i++) {
            $this->promotions[] = $id = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
            $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Upload limits', 'active', ?)")
                ->execute([$id, TestUniversity::forDomain($this->pdo)]);
        }
        $this->path = (string) tempnam(sys_get_temp_dir(), 'limit_');
        file_put_contents($this->path, str_repeat('x', 1024 * 1024));
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        foreach ($this->promotions as $id) {
            $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$id]);
        }
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);
        (new RateLimitRepository($this->pdo))->clear('upload_bytes', $this->userId);
        @unlink($this->path);
    }

    private function record(string $status, string $processing): void
    {
        $this->pdo->prepare(
            "INSERT INTO files (user_id, promotion_id, original_name, file_path, file_type, status, processing_status)
             VALUES (?, ?, 'a.pdf', 'a.pdf', 'application/pdf', ?, ?)"
        )->execute([$this->userId, $this->promotions[0], $status, $processing]);
    }

    private function submit(int $promotion = 0): string
    {
        return $this->uploads->submit($this->path, 'pdf', 'application/pdf', $this->userId, $this->promotions[$promotion], 'cours.pdf', null);
    }

    private function refusal(int $promotion = 0): ?string
    {
        try {
            $this->submit($promotion);
            return null;
        } catch (UploadLimitException $e) {
            return $e->getMessage();
        }
    }

    public function testPendingFilesAreLimitedPerPersonInEachPromotion(): void
    {
        for ($i = 1; $i < UploadService::MAX_PENDING_FILES; $i++) {
            $this->record('pending', $i % 2 ? 'clean' : 'scanning');
        }
        // Neither the files already approved nor those the antivirus refused wait for anything.
        $this->record('approved', 'clean');
        $this->record('pending', 'infected');
        $this->record('pending', 'failed');

        $lastId = $this->submit();
        $this->assertSame('upload_pending_limit', $this->refusal());
        $this->assertCount(1, $this->storage->objects['quarantine'], 'A refused file must not be stored.');
        $this->assertNull($this->refusal(1), 'The other promotion has its own limit.');

        $this->assertTrue((new FileRepository($this->pdo))->cancelPendingFile($this->userId, $this->promotions[0], $lastId));
        $this->assertNull($this->refusal());
    }

    public function testTheVolumeSentIn24HoursIsLimited(): void
    {
        $limits = new RateLimitRepository($this->pdo);
        $limits->hit('upload_bytes', $this->userId, 3600, UploadService::MAX_DAILY_BYTES - 1024 * 1024);

        $fileId = $this->submit();
        // Cancelling does not give the volume back, and the other promotion shares the limit.
        $this->assertTrue((new FileRepository($this->pdo))->cancelPendingFile($this->userId, $this->promotions[0], $fileId));
        $this->assertSame('upload_daily_limit', $this->refusal(1));
        $this->assertCount(1, $this->storage->objects['quarantine']);
        $this->assertSame(UploadService::MAX_DAILY_BYTES, $limits->count('upload_bytes', $this->userId));
    }

    public function testTheStorageOfEachPromotionIsLimited(): void
    {
        $files = new FileRepository($this->pdo);
        $this->uploads = new UploadService($this->pdo, $this->storage, new ArrayJobQueue(), 2 * 1024 * 1024);
        $approved = $this->submit();
        $this->pdo->prepare("UPDATE files SET status = 'approved', processing_status = 'clean' WHERE id = ?")->execute([$approved]);
        $pending = $this->submit(); // exactly the limit
        $this->assertSame(2 * 1024 * 1024, $files->getPromotionStorageUsed($this->promotions[0]));

        $this->assertSame('upload_promotion_limit', $this->refusal());
        $this->assertCount(2, $this->storage->objects['quarantine'], 'A refused file must not be stored.');
        $this->assertSame(2 * 1024 * 1024, (new RateLimitRepository($this->pdo))->count('upload_bytes', $this->userId), 'A refused file is not counted.');
        $this->assertNull($this->refusal(1), 'The other promotion has its own limit.');

        // A file the antivirus refused, or one withdrawn, gives its space back.
        $this->pdo->prepare("UPDATE files SET processing_status = 'infected' WHERE id = ?")->execute([$pending]);
        $replacement = $this->submit();
        $this->assertSame('upload_promotion_limit', $this->refusal());
        $this->assertTrue($files->cancelPendingFile($this->userId, $this->promotions[0], $replacement));
        $this->assertNull($this->refusal());

        // Without a limit, as when the variable is not set.
        $this->uploads = new UploadService($this->pdo, $this->storage, new ArrayJobQueue());
        $this->assertNull($this->refusal());
        $this->pdo->prepare("DELETE FROM jobs WHERE type = 'delete_object' AND payload LIKE ?")->execute(['%' . $this->promotions[0] . '%']);
    }

    public function testOnlyTheAuthorCanCancelAFileStillPending(): void
    {
        $files = new FileRepository($this->pdo);
        $fileId = $this->submit();
        $stranger = '00000000-0000-4000-8000-000000000000';

        $this->assertFalse($files->cancelPendingFile($stranger, $this->promotions[0], $fileId));
        $this->assertFalse($files->cancelPendingFile($this->userId, $this->promotions[1], $fileId));
        $this->pdo->prepare("UPDATE files SET status = 'approved' WHERE id = ?")->execute([$fileId]);
        $this->assertFalse($files->cancelPendingFile($this->userId, $this->promotions[0], $fileId));
        $this->assertNotNull($files->getFileById($fileId));

        $this->pdo->prepare("UPDATE files SET status = 'pending' WHERE id = ?")->execute([$fileId]);
        $this->assertTrue($files->cancelPendingFile($this->userId, $this->promotions[0], $fileId));
        $this->assertNull($files->getFileById($fileId));
        // The content goes too, from both areas.
        $jobs = $this->pdo->prepare("SELECT COUNT(*) FROM jobs WHERE type = 'delete_object' AND payload LIKE ?");
        $jobs->execute(['%' . $this->promotions[0] . '%']);
        $this->assertSame(2, (int) $jobs->fetchColumn());
        $this->pdo->prepare("DELETE FROM jobs WHERE type = 'delete_object' AND payload LIKE ?")->execute(['%' . $this->promotions[0] . '%']);
    }
}
