<?php

namespace CampusDrive\Infrastructure\Storage;

use RuntimeException;

/** The storage backend failed (network, credentials, quota, unexpected response). Usually retryable. */
class StorageException extends RuntimeException
{
}
