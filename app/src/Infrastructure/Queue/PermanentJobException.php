<?php

namespace CampusDrive\Infrastructure\Queue;

use RuntimeException;

/** The job can never succeed (unknown file, invalid payload): do not retry. */
final class PermanentJobException extends RuntimeException
{
}
