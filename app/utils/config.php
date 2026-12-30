<?php

// Every setting is read from the environment: set the values in the project's .env file
// (see .env.example for what each one does), docker-compose.yaml passes them to the php container.

$campusDriveEnv = static function (string $name, ?string $default = null): string {
    $value = getenv($name);
    if ($value === false || $value === '') {
        if ($default === null) {
            throw new RuntimeException("{$name} is not set, see .env");
        }
        return $default;
    }
    return $value;
};
$campusDriveList = static fn(string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
$campusDriveBool = static function (string $name): bool {
    $value = filter_var(getenv($name), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($value === null) {
        throw new RuntimeException("{$name} must be true or false, see .env");
    }
    return $value;
};

// Database configuration
define('DB_HOST', $campusDriveEnv('MYSQL_HOST', 'mariadb'));
define('DB_NAME', $campusDriveEnv('MYSQL_DATABASE'));
define('DB_USER', $campusDriveEnv('MYSQL_USER'));
define('DB_PASSWORD', $campusDriveEnv('MYSQL_PASSWORD'));

// Mail configuration
define('MAIL_HOST', $campusDriveEnv('MAIL_HOST'));
define('MAIL_ENCRYPTION', $campusDriveEnv('MAIL_ENCRYPTION', 'starttls'));
if (!in_array(MAIL_ENCRYPTION, ['starttls', 'ssl', 'none'], true)) {
    throw new RuntimeException('MAIL_ENCRYPTION must be starttls, ssl or none, see .env');
}
$campusDrivePort = filter_var(
    $campusDriveEnv('MAIL_PORT', ['starttls' => '587', 'ssl' => '465', 'none' => '25'][MAIL_ENCRYPTION]),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 65535]]
);
if ($campusDrivePort === false) {
    throw new RuntimeException('MAIL_PORT must be a port number between 1 and 65535, see .env');
}
define('MAIL_PORT', $campusDrivePort);
unset($campusDrivePort);
define('MAIL_AUTH', $campusDriveEnv('MAIL_AUTH', '') === '' || $campusDriveBool('MAIL_AUTH'));
define('MAIL_USERNAME', $campusDriveEnv('MAIL_USERNAME'));
define('MAIL_PASSWORD', $campusDriveEnv('MAIL_PASSWORD'));
define('MAIL_FROM', $campusDriveEnv('MAIL_FROM'));
define('MAIL_FROM_NAME', $campusDriveEnv('MAIL_FROM_NAME', 'CampusDrive'));
define('APP_BASE_URL', $campusDriveEnv('APP_BASE_URL', 'https://campusdrive.fr'));

// S3 configuration
if ($campusDriveEnv('S3_ENDPOINT', '') !== '') {
    define('S3_ENDPOINT', $campusDriveEnv('S3_ENDPOINT'));
}
if ($campusDriveEnv('S3_ACCESS_KEY', '') !== '') {
    define('S3_ACCESS_KEY', $campusDriveEnv('S3_ACCESS_KEY'));
}
if ($campusDriveEnv('S3_SECRET_KEY', '') !== '') {
    define('S3_SECRET_KEY', $campusDriveEnv('S3_SECRET_KEY'));
}
if ($campusDriveEnv('S3_BUCKET_FILES', '') !== '') {
    define('S3_BUCKET_FILES', $campusDriveEnv('S3_BUCKET_FILES'));
}
if ($campusDriveEnv('S3_BUCKET_QUARANTINE', '') !== '') {
    define('S3_BUCKET_QUARANTINE', $campusDriveEnv('S3_BUCKET_QUARANTINE'));
}
define('S3_REGION', $campusDriveEnv('S3_REGION', 'us-east-1'));
if ($campusDriveEnv('S3_USE_PATH_STYLE', '') !== '') {
    define('S3_USE_PATH_STYLE', $campusDriveBool('S3_USE_PATH_STYLE'));
}

// Optional settings: only defined when their variable is set and not empty.
if ($campusDriveEnv('PROMOTION_STORAGE_LIMIT_MB', '') !== '') {
    $campusDriveLimit = filter_var($campusDriveEnv('PROMOTION_STORAGE_LIMIT_MB'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000000]]);
    if ($campusDriveLimit === false) {
        throw new RuntimeException('PROMOTION_STORAGE_LIMIT_MB must be a whole number of megabytes above 0, see .env');
    }
    define('PROMOTION_STORAGE_LIMIT_MB', $campusDriveLimit);
    unset($campusDriveLimit);
}
if ($campusDriveEnv('UPLOAD_DIR', '') !== '') {
    define('UPLOAD_DIR', $campusDriveEnv('UPLOAD_DIR'));
}
if ($campusDriveEnv('MFA_KEY', '') !== '') {
    define('MFA_KEY', $campusDriveEnv('MFA_KEY'));
}
if ($campusDriveEnv('SESSION_COOKIE_SECURE', '') !== '') {
    define('SESSION_COOKIE_SECURE', $campusDriveBool('SESSION_COOKIE_SECURE'));
}
if ($campusDriveEnv('TRUSTED_PROXIES', '') !== '') {
    define('TRUSTED_PROXIES', $campusDriveList($campusDriveEnv('TRUSTED_PROXIES')));
}
if ($campusDriveEnv('BEHIND_CLOUDFLARE', '') !== '') {
    define('BEHIND_CLOUDFLARE', $campusDriveBool('BEHIND_CLOUDFLARE'));
}

unset($campusDriveEnv, $campusDriveList, $campusDriveBool);
