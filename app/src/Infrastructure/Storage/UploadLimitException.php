<?php

namespace CampusDrive\Infrastructure\Storage;

use RuntimeException;

/** An upload refused because its author or its promotion reached a limit (see UploadService). The message is a translation key. */
final class UploadLimitException extends RuntimeException
{
}
