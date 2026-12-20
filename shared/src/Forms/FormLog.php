<?php

namespace Z77\Shared\Forms;

use Z77\Shared\Throttle\FileThrottle;

/**
 * One line per submit of a geo-guarded public form — the answer to «where do
 * these come from?», written where an operator can read it.
 *
 * This is bookkeeping, NOT a gate. It decides nothing and blocks nobody; it
 * records what the gates already decided so a human can look afterwards and
 * judge whether anything systematic is happening. Blocking rules that are
 * built on top read this file's evidence, never the other way round.
 *
 * The writer is {@see PublicFormHandler}: switching the geo guard on IS
 * switching this log on (one switch, not two), and the handler hands in the
 * ip and the country it already read for the gate — one read, one lookup per
 * submit, so the log can never show a different origin than the one the gate
 * decided on.
 *
 * ⚠️ Nothing here throws. It sits behind a public form; a full disk or a
 * read-only directory must cost a log line, never a submit. Every failure
 * path returns silently.
 *
 * Storage: `logs/form-YYYY-MM.jsonl`, one JSON object per line, appended
 * with LOCK_EX. Monthly files because that makes expiry a file deletion
 * instead of a rewrite — a log that has to be rewritten to prune is a log
 * that corrupts under concurrency.
 *
 * ⚠️ PERSONAL DATA. A line carries the IP, the country, the user agent and —
 * only where the form's {@see FormDefinition::identityField()} declares one —
 * an identifying field such as the e-mail address. That is a different
 * purpose from the abuse counters (which store only a hash, and only for
 * their counting window), so it needs its own sentence in the privacy policy
 * and its own retention — see {@see self::sweep()}. Do not widen the record
 * without widening that text.
 *
 * BOUNDED (FORM-LOG-BOUND-001): the log records REJECTED attempts too (csrf, bot, invalid,
 * limited) — the mail limits do not throttle it. So one address writes at most
 * {@see self::PER_IP_PER_HOUR} lines per fixed hour; every further attempt of that hour only
 * increments a counter ({@see \Z77\Shared\Throttle\FileThrottle}, key `formlog:<ip>:dropped`
 * under {@see self::THROTTLE_DIR} — disposable, hourly, like every throttle). The identity is
 * cut to {@see self::IDENTITY_LENGTH}, and {@see self::recent()} reads only the tail of the
 * monthly files ({@see self::TAIL_BYTES}).
 */
final class FormLog
{
    /** Relative to ABS_BASE_PATH. */
    public const DIR = 'logs';

    /** Files older than this are removed by {@see self::sweep()}. */
    public const RETENTION_DAYS = 90;

    /** Lines one address (IPv6: its /64) may write per fixed hour; beyond that only a counter (FORM-LOG-BOUND-001). */
    public const PER_IP_PER_HOUR = 10;

    /** Counter directory of the per-address quota — disposable like every throttle (`var/lib`, ADR-035). */
    public const THROTTLE_DIR = 'var/lib/throttle/formlog';

    /** The identity value is cut to an e-mail address's maximum length (RFC 5321). */
    public const IDENTITY_LENGTH = 254;

    /** {@see self::recent()} reads at most this many bytes from the end of the monthly files — as the access log. */
    public const TAIL_BYTES = 4194304;

    /** Set by the flow during a submit, consumed by the next write(). */
    private static ?string $note = null;

    /**
     * A detail only the project's FLOW knows — `new`, `known`, `throttled`.
     * The form handler cannot tell these apart: it sees one bool, because the
     * page must answer identically whether or not the address has an account
     * (anti-oracle). Server-side the difference is exactly what tells a
     * probe from a customer, so it is recorded.
     *
     * ⚠️ Ordering: the flow runs inside the handler's dispatch, and the
     * handler writes the line AFTER it — so a note set here is picked up by
     * the write() belonging to the same submit. It is cleared on consumption,
     * so a note without a following write cannot leak into a later line.
     */
    public static function note(string $detail): void
    {
        self::$note = $detail;
    }

    /**
     * Records one attempt.
     *
     * @param string      $form     the form's {@see FormDefinition::guardKey()}
     * @param string      $outcome  the PublicFormHandler outcome
     * @param string|null $ip       validated client address, read ONCE by the
     *                              handler and shared with the gate
     * @param string|null $country  resolved by the handler at the moment of
     *                              the attempt — the country map changes over
     *                              time, so an IP looked up next month may
     *                              answer differently than it did today
     * @param string|null $identity the declared identifying field's value, if
     *                              the definition opted in (data minimisation:
     *                              absent by default)
     * @param array<string, scalar|null> $extra additional named facts the
     *                              caller pinned to the handler (e.g. origin)
     */
    public static function write(
        string $form,
        string $outcome,
        ?string $ip,
        ?string $country,
        ?string $identity = null,
        array $extra = [],
    ): void {
        try {
            $note       = self::$note;
            self::$note = null;
            if (!self::withinQuota($ip)) {
                return;
            }

            $row = [
                'at'       => date('c'),
                'form'     => $form,
                'outcome'  => $outcome,
                'ip'       => $ip,
                'country'  => $country,
                'detail'   => $note,
                'identity' => $identity !== null && $identity !== '' ? mb_substr($identity, 0, self::IDENTITY_LENGTH) : null,
                'ua'       => self::userAgent(),
            ];

            foreach ($extra as $key => $value) {
                if (is_string($key) && $key !== '' && !isset($row[$key])) {
                    $row[$key] = is_scalar($value) || $value === null ? $value : null;
                }
            }

            $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($line === false) {
                return;
            }

            $file = self::file();
            if ($file === null) {
                return;
            }

            @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // See the class docblock: a log is never worth a failed submit.
        }
    }

    /**
     * Deletes monthly files older than the retention. Called by the cleanup
     * job; safe to call at any time.
     *
     * @return int how many files were removed
     */
    public static function sweep(?int $now = null): int
    {
        $now ??= time();
        $dir = self::dir();
        if ($dir === null) {
            return 0;
        }

        $removed = 0;
        $cutoff  = $now - self::RETENTION_DAYS * 86400;

        foreach (glob($dir . '/form-*.jsonl') ?: [] as $file) {
            // The FILE's month decides, not its mtime: an untouched month must
            // still expire, and a late append must not extend a whole month's
            // life. The cutoff is the END of that month.
            if (!preg_match('/form-(\d{4})-(\d{2})\.jsonl$/', $file, $m)) {
                continue;
            }
            $monthEnd = mktime(23, 59, 59, (int)$m[2] + 1, 0, (int)$m[1]);
            if ($monthEnd < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * The newest lines with their unix `time`, newest first — the backend view reads this. Only the
     * TAIL of the monthly files is read ({@see self::TAIL_BYTES} in all, newest month first): a
     * month of hostile traffic must not load into memory to show a page of rows (FORM-LOG-BOUND-001).
     * `cut` says that older lines exist which are not here. A line without a readable time is skipped.
     *
     * @return array{rows: list<array<string, mixed>>, cut: bool}
     */
    public static function recent(): array
    {
        $dir = self::dir();
        if ($dir === null) {
            return ['rows' => [], 'cut' => false];
        }

        $files = glob($dir . '/form-[0-9][0-9][0-9][0-9]-[0-9][0-9].jsonl') ?: [];
        rsort($files); // newest month first by name, which sorts chronologically

        $rows   = [];
        $cut    = false;
        $budget = self::TAIL_BYTES;
        foreach ($files as $file) {
            $cut = $cut || (int) @filesize($file) > $budget;
            foreach (array_reverse(self::tail($file, $budget)) as $line) {
                $row = json_decode($line, true);
                $at  = is_array($row) && is_string($row['at'] ?? null) ? strtotime($row['at']) : false;
                if ($at !== false) {
                    $rows[] = ['time' => $at] + $row;
                }
            }
        }
        // Two submits that end together may be written out of order. Stable: the file's order stays within a second.
        usort($rows, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);

        return ['rows' => $rows, 'cut' => $cut];
    }

    /**
     * The complete lines within the last `$budget` bytes of a file, oldest first; the budget is
     * reduced by what was read. A line cut at the start of the window is dropped.
     *
     * @return list<string>
     */
    private static function tail(string $file, int &$budget): array
    {
        $size = @filesize($file);
        if ($size === false || $size === 0 || $budget <= 0) {
            return [];
        }
        $length  = min($size, $budget);
        $budget -= $length;

        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return [];
        }
        try {
            fseek($fh, $size - $length);
            $chunk = (string) stream_get_contents($fh, $length);
        } finally {
            fclose($fh);
        }

        $lines = explode("\n", $chunk);
        if ($length < $size) {
            array_shift($lines); // the first line starts before the window
        }

        return array_values(array_filter($lines, static fn(string $line): bool => trim($line) !== ''));
    }

    /**
     * The per-address quota (FORM-LOG-BOUND-001): true while this address has written fewer than
     * {@see self::PER_IP_PER_HOUR} lines in the current fixed hour; otherwise the attempt is only
     * counted (`formlog:<ip>:dropped`, same window) and false. IPv6 counts per /64
     * ({@see FileThrottle::normalizeIp()}). No address (CLI) → no quota. A counter store that
     * cannot be written → the line is written: the log is evidence, and the form's own address
     * limit already reports the broken store loudly (FORM-IP-001).
     */
    private static function withinQuota(?string $ip): bool
    {
        $address = FileThrottle::normalizeIp((string) $ip);
        if ($address === null || !defined('ABS_BASE_PATH')) {
            return true;
        }

        try {
            $throttle = new FileThrottle(rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/' . self::THROTTLE_DIR);
            if ($throttle->allow('formlog:' . $address, self::PER_IP_PER_HOUR, 3600)) {
                return true;
            }
            $throttle->allow('formlog:' . $address . ':dropped', PHP_INT_MAX, 3600);
        } catch (\RuntimeException) {
            return true;
        }

        return false;
    }

    /** Trimmed to a sane length — a user agent is a free-text field from outside. */
    private static function userAgent(): ?string
    {
        $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return null;
        }

        return mb_substr($ua, 0, 250);
    }

    private static function file(): ?string
    {
        $dir = self::dir();
        if ($dir === null) {
            return null;
        }

        return $dir . '/form-' . date('Y-m') . '.jsonl';
    }

    private static function dir(): ?string
    {
        if (!defined('ABS_BASE_PATH')) {
            return null;
        }

        $dir = ABS_BASE_PATH . '/' . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        return $dir;
    }
}
