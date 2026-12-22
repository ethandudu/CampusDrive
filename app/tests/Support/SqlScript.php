<?php

namespace Tests\Support;

use PDO;

/**
 * Runs a SQL script written for the mariadb command-line client (init.sql, utils/migrate.sql) through PDO.
 *
 * Handles the client's DELIMITER command. A statement ends with the current delimiter at the end of a line,
 * which is how these scripts are written; "--" comment lines are dropped.
 */
final class SqlScript
{
    /**
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $delimiter = ';';
        $statements = [];
        $buffer = '';
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trimmed = trim($line);
            if ($buffer === '' && preg_match('/^DELIMITER\s+(\S+)$/i', $trimmed, $match) === 1) {
                $delimiter = $match[1];
                continue;
            }
            if ($trimmed === '' && $buffer === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $buffer .= $line . "\n";
            if (str_ends_with($trimmed, $delimiter)) {
                $statement = trim(substr(rtrim($buffer), 0, -strlen($delimiter)));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }
        return $statements;
    }

    public static function run(PDO $pdo, string $path): void
    {
        foreach (self::split((string) file_get_contents($path)) as $statement) {
            $pdo->exec($statement);
        }
    }
}
