<?php
/**
 * Background worker: scans uploads, deletes storage objects, sends password reset links, housekeeping.
 *
 *   docker compose exec worker php scripts/worker.php [--max-jobs=500] [--max-seconds=3600]
 *
 * The process exits after --max-jobs jobs or --max-seconds seconds; Docker restarts it.
 */

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\RetentionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use CampusDrive\Infrastructure\Queue\CleanupJobHandler;
use CampusDrive\Infrastructure\Queue\DatabaseJobQueue;
use CampusDrive\Infrastructure\Queue\DeleteObjectJobHandler;
use CampusDrive\Infrastructure\Queue\JobType;
use CampusDrive\Infrastructure\Queue\PasswordResetJobHandler;
use CampusDrive\Infrastructure\Queue\ScanJobHandler;
use CampusDrive\Infrastructure\Queue\Worker;
use CampusDrive\Infrastructure\Security\ClamAvScanner;
use CampusDrive\Infrastructure\Storage\S3FileStorage;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../utils/db.php';
require_once __DIR__ . '/../utils/emails.php';

$options = getopt('', ['max-jobs::', 'max-seconds::']);
$maxJobs = max(1, (int) ($options['max-jobs'] ?? 500));
$maxSeconds = max(1, (int) ($options['max-seconds'] ?? 3600));

$db = DatabaseConnection::getConnection();
$queue = new DatabaseJobQueue();
$storage = S3FileStorage::fromConstants();

$notify = static function (array $file, string $verdict) use ($db): void {
    (new LogRepository())->log('file_scan_' . $verdict, $verdict === 'clean', $file['user_id'] !== null ? (string) $file['user_id'] : null);
    if ($verdict !== 'infected' || $file['user_id'] === null) {
        return;
    }
    sendUserEmail((new UserRepository($db))->getUserDetails((string) $file['user_id']), 'file_infected', ['fileName' => (string) $file['original_name']]);
};

$handlers = [
    new ScanJobHandler($db, $storage, ClamAvScanner::fromEnvironment(), $notify),
    new DeleteObjectJobHandler($storage),
    new PasswordResetJobHandler(new UserRepository($db), static fn(array $user, string $token): bool
        => sendUserEmail($user, 'password_reset', ['link' => rtrim(APP_BASE_URL, '/') . '/reset_password.php?token=' . urlencode($token)])),
    new CleanupJobHandler($db, $storage, $queue, retention: new RetentionRepository($db),
        warnInactiveAccount: static function (array $account, string $deletionDate): void {
            sendUserEmail($account, 'inactive_account_warning', ['date' => $deletionDate, 'link' => rtrim(APP_BASE_URL, '/') . '/login.php']);
        },
        warnEmptyPromotion: static function (array $promotion, string $deletionDate) use ($db): void {
            foreach ((new UserRepository($db))->adminAccounts() as $admin) {
                sendUserEmail($admin, 'promotion_empty_warning', [
                    'promotion' => html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8'),
                    'date' => $deletionDate,
                    'link' => rtrim(APP_BASE_URL, '/') . '/admin_promotion.php?id=' . urlencode((string) $promotion['id']),
                ]);
            }
        }),
];

if (!$queue->isScheduled(JobType::Cleanup, 6)) {
    $queue->enqueue(JobType::Cleanup);
}

$worker = new Worker($queue, $handlers, static fn (string $line) => error_log('[worker] ' . $line));
error_log('[worker] started');
$handled = $worker->run($maxJobs, $maxSeconds);
error_log("[worker] stopping after {$handled} job(s)");
