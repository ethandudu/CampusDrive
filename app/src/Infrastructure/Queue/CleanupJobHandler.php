<?php

namespace CampusDrive\Infrastructure\Queue;

use CampusDrive\Infrastructure\Database\RetentionRepository;
use CampusDrive\Infrastructure\Storage\FileStorage;
use CampusDrive\Infrastructure\Storage\ObjectKey;
use CampusDrive\Infrastructure\Storage\StorageArea;
use CampusDrive\Infrastructure\Storage\StorageException;
use PDO;

/**
 * Housekeeping: removes finished jobs, the rows (and leftover quarantine objects) of uploads that were
 * refused as infected or could not be scanned, once users have had time to see the outcome, the personal
 * data past its retention period and the promotions left without members (RetentionRepository).
 */
final class CleanupJobHandler implements JobHandler
{
    public function __construct(
        private readonly PDO $db,
        private readonly FileStorage $storage,
        private readonly DatabaseJobQueue $queue,
        private readonly int $keepDays = 7,
        private readonly ?RetentionRepository $retention = null,
        /** @var (\Closure(array, string): void)|null sends the inactivity warning; null skips the accounts */
        private readonly ?\Closure $warnInactiveAccount = null,
        /** @var (\Closure(array, string): void)|null sends the empty promotion warning; null skips the promotions */
        private readonly ?\Closure $warnEmptyPromotion = null,
    ) {
    }

    public function type(): JobType
    {
        return JobType::Cleanup;
    }

    public function handle(Job $job): void
    {
        $this->queue->purgeDone($this->keepDays);
        $this->retention?->purge();
        if ($this->retention !== null && $this->warnInactiveAccount !== null) {
            $this->retention->purgeInactiveAccounts($this->warnInactiveAccount);
        }
        // After the accounts: deleting one can leave a promotion empty.
        if ($this->retention !== null && $this->warnEmptyPromotion !== null) {
            $this->retention->purgeEmptyPromotions($this->warnEmptyPromotion);
        }

        $stmt = $this->db->prepare(
            "SELECT id, promotion_id, file_path FROM files
              WHERE processing_status IN ('infected', 'failed')
                AND storage_backend = 's3'
                AND COALESCE(processed_at, created_at) < NOW() - INTERVAL ? DAY
              LIMIT 200"
        );
        $stmt->execute([$this->keepDays]);

        foreach ($stmt->fetchAll() as $file) {
            try {
                $key = ObjectKey::forFile((string) $file['promotion_id'], (string) $file['file_path']);
                $this->storage->delete(StorageArea::Quarantine, $key);
            } catch (StorageException $e) {
                continue; // try again at the next run
            } catch (\InvalidArgumentException) {
                // malformed legacy name: no object can exist under it
            }
            $this->db->prepare('DELETE FROM files WHERE id = ?')->execute([$file['id']]);
        }
    }
}
