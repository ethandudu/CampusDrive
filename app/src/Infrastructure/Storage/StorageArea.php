<?php

namespace CampusDrive\Infrastructure\Storage;

/**
 * Logical storage areas, each backed by its own S3 bucket with its own access rights.
 * The web container may only write to Quarantine and read from Files.
 */
enum StorageArea: string
{
    /** Freshly uploaded, not yet scanned: never served to users. */
    case Quarantine = 'quarantine';

    /** Scanned and clean: the only area view.php may read from. */
    case Files = 'files';
}
