<?php

require_once __DIR__ . '/i18n.php';

/** Bytes each promotion can use (PROMOTION_STORAGE_LIMIT_MB), null without a limit. */
function promotionStorageLimit(): ?int
{
    return defined('PROMOTION_STORAGE_LIMIT_MB') ? (int) constant('PROMOTION_STORAGE_LIMIT_MB') * 1024 * 1024 : null;
}

/** "340 Mo", "1,5 Go": one decimal at most, rounded up so that a small file never shows as 0. */
function formatStorage(int $bytes): string
{
    $megabytes = ceil($bytes * 10 / 1024 ** 2) / 10;
    [$size, $unit] = $megabytes < 1024 ? [$megabytes, 'size_megabytes'] : [ceil($bytes * 10 / 1024 ** 3) / 10, 'size_gigabytes'];

    return t($unit, ['size' => str_replace('.', t('decimal_separator'), (string) $size)]);
}

/** "340 Mo sur 1 Go", or only the first part without a limit. */
function storageUsage(int $used, ?int $limit): string
{
    return $limit === null ? formatStorage($used) : t('storage_used_of', ['used' => formatStorage($used), 'limit' => formatStorage($limit)]);
}
