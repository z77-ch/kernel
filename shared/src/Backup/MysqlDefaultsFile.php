<?php

namespace Z77\Shared\Backup;

/**
 * A short-lived mysql defaults file (0600) carrying host, port, user and
 * password — the one way credentials reach `mysqldump` / `mysql` without
 * standing in the process list, where any user of the machine reads them.
 *
 * Shared by {@see MysqlDumper} and {@see MysqlRestorer}: the pair must agree
 * on the file's shape, and a second hand-written copy would be the place where
 * they stop agreeing.
 *
 * Every value goes through ONE encoder ({@see encode()}, BACKUP-MYSQL-OPTIONS-001):
 * the MySQL/MariaDB option-file reader interprets backslash escapes in a value
 * (`\n`, `\t`, `\s`, `\\`, `\"` …) and ends a value at a physical line break, so a
 * password with a literal backslash sequence reached the client as a different
 * password, and an unquoted `#` started a comment. Quoted and escaped, the client
 * reads exactly the configured string; a control character cannot be written
 * safely at all and is refused before any client runs.
 */
final class MysqlDefaultsFile
{
    /** Writes the file and returns its path; the caller deletes it in a `finally`. */
    public static function write(#[\SensitiveParameter] array $dbConfig): string
    {
        $content = self::render($dbConfig);

        $file = tempnam(sys_get_temp_dir(), 'z77db');
        if ($file === false || file_put_contents($file, $content) === false) {
            throw new \RuntimeException('Database access: failed to write the temporary credentials file.');
        }
        @chmod($file, 0600);

        return $file;
    }

    /**
     * The file's text — `[client]` plus one encoded line per value.
     *
     * @throws \InvalidArgumentException when a value carries a control character
     */
    public static function render(#[\SensitiveParameter] array $dbConfig): string
    {
        $lines   = ['[client]'];
        $lines[] = 'host=' . self::encode('host', (string)($dbConfig['host'] ?? 'localhost'));
        if (($dbConfig['port'] ?? null) !== null) {
            $lines[] = 'port=' . self::encode('port', (string)(int)$dbConfig['port']);
        }
        $lines[] = 'user=' . self::encode('user', (string)($dbConfig['user'] ?? ''));
        $lines[] = 'password=' . self::encode('password', (string)($dbConfig['password'] ?? ''));

        return implode("\n", $lines) . "\n";
    }

    /**
     * One option value: double-quoted, `\` → `\\` and `"` → `\"` — the two
     * characters the reader would otherwise interpret. The value itself is never
     * part of the exception message.
     */
    private static function encode(string $key, #[\SensitiveParameter] string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException(
                "Database access: the '{$key}' value contains a line break or another control character, "
                . 'which a MySQL option file cannot carry — change it in config/client/database.inc.php.'
            );
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
