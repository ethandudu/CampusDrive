<?php
/**
 * Background worker: scans uploads, deletes storage objects, housekeeping.
 *
 *   docker compose exec worker php scripts/worker.php [--max-jobs=500] [--max-seconds=3600]
 *
 * The process exits after --max-jobs jobs or --max-seconds seconds; Docker restarts it.
 */

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\LogRepository;
use CampusDrive\Infrastructure\Database\RetentionRepository;
use CampusDrive\Infrastructure\Queue\CleanupJobHandler;
use CampusDrive\Infrastructure\Queue\DatabaseJobQueue;
use CampusDrive\Infrastructure\Queue\DeleteObjectJobHandler;
use CampusDrive\Infrastructure\Queue\JobType;
use CampusDrive\Infrastructure\Queue\ScanJobHandler;
use CampusDrive\Infrastructure\Queue\Worker;
use CampusDrive\Infrastructure\Security\ClamAvScanner;
use CampusDrive\Infrastructure\Storage\S3FileStorage;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../utils/db.php';
require_once __DIR__ . '/../utils/mail.php';
require_once __DIR__ . '/../utils/emailTemplates/file_infected.php';
require_once __DIR__ . '/../utils/emailTemplates/inactive_account_warning.php';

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
    $stmt = $db->prepare('SELECT email FROM users WHERE id = ?');
    $stmt->execute([$file['user_id']]);
    $email = $stmt->fetchColumn();
    if ($email) {
        $mail = fileInfectedEmailTemplate((string) $file['original_name']);
        (new Mailer())->sendMail($email, $mail['subject'], $mail['body']);
    }
};

$handlers = [
    new ScanJobHandler($db, $storage, ClamAvScanner::fromEnvironment(), $notify),
    new DeleteObjectJobHandler($storage),
    new CleanupJobHandler($db, $storage, $queue, retention: new RetentionRepository($db),
        warnInactiveAccount: static function (string $email, string $deletionDate): void {
            $mail = inactiveAccountWarningEmailTemplate($deletionDate, rtrim(APP_BASE_URL, '/') . '/login.php');
            (new Mailer())->sendMail(html_entity_decode($email, ENT_QUOTES, 'UTF-8'), $mail['subject'], $mail['body']);
        }),
];

if (!$queue->isScheduled(JobType::Cleanup, 6)) {
    $queue->enqueue(JobType::Cleanup);
}

$worker = new Worker($queue, $handlers, static fn (string $line) => error_log('[worker] ' . $line));
error_log('[worker] started');
$handled = $worker->run($maxJobs, $maxSeconds);
error_log("[worker] stopping after {$handled} job(s)");
