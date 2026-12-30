<?php

/**
 * A text field of a request ($_GET or $_POST), or '' if it is missing or not a string: PHP turns "name[]=x"
 * into an array, which string functions refuse with a fatal error.
 *
 * @param array<string, mixed> $source
 */
function inputString(array $source, string $name): string
{
    $value = $source[$name] ?? '';
    return is_string($value) ? $value : '';
}
