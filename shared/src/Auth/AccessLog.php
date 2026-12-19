<?php

namespace Z77\Shared\Auth;

use Z77\Core\DI;
use Z77\Shared\Alert\AccessAlarm;
use Z77\Shared\Throttle\FileThrottle;

/**
 * The sign-in log of every door — backend, member, app: who signed in, who was refused, whose
 * access changed (docs/topics/access-log.md). Read on Service › Protokolle › Anmeldeprotokoll.
 *
 * Bookkeeping, not a gate (like {@see \Z77\Shared\Forms\FormLog}): it decides nothing. ⚠️ Nothing
 * here throws or prints: a full disk costs a line, never a sign-in.
 *
 * Storage: JSON lines, appended with LOCK_EX, monthly files, TWO kinds — `logs/access-YYYY-MM.jsonl`
 * (what happened) and `logs/access-refused-YYYY-MM.jsonl` ({@see self::REFUSED}): an attack must not
 * bury the real sign-ins nor use up the screen's read budget. The write that starts a new monthly
 * file deletes the months past {@see self::RETENTION_DAYS}, so the promise needs no job.
 *
 * ⚠️ PERSONAL DATA. A line never holds a password, a code, a token, a cookie, an e-mail address, or
 * the text typed as user name when no such user exists (people type the password into the wrong
 * field). Member and app lines carry the id only: once the account is deleted, the line no longer
 * says who it was. Do not widen the record without widening the privacy text.
 *
 * Bounded: a refused line where a password or code was JUDGED is never dropped per address — the
 * doors' own limits bound it, and dropping it would hide the real guess behind junk. `throttled`
 * and `locked` (nothing was judged) are one line per address (IPv6: /64), door and hour. On top
 * {@see self::REFUSED_PER_HOUR} refused lines per realm and hour, then ONE `log.capped`.
 */
final class AccessLog
{
    /** Relative to ABS_BASE_PATH. */
    public const DIR = 'logs';

    public const RETENTION_DAYS = 365;

    /** {@see self::recent()} reads at most this much from the end of the files, per kind. */
    public const TAIL_BYTES = 4194304;

    /** Refused lines per realm and hour; noise at one door must not fill the disk. */
    public const REFUSED_PER_HOUR = 500;

    /** Counter directory, disposable like every throttle (`var/lib`, ADR-035). */
    public const THROTTLE_DIR = 'var/lib/throttle/accesslog';

    public const BACKEND = 'backend';
    public const MEMBER  = 'member';
    public const APP     = 'app';

    /** The events that go to the refused file. */
    public const REFUSED = ['login.refused', 'code.refused', 'password.refused', 'device.refused', 'device.reused', 'log.capped'];

    /** Details of a refusal that judged nothing. */
    private const NOT_JUDGED = ['throttled', 'locked'];

    /** The monthly files of one kind: `access-2026-12.jsonl` / `access-refused-2026-12.jsonl`. */
    private const KINDS = ['access', 'access-refused'];

    /**
     * Records one event.
     *
     * @param string          $event  dotted lower-case name (access-log.md, table of events)
     * @param string          $realm  {@see self::BACKEND} | {@see self::MEMBER} | {@see self::APP}
     * @param int|string|null $user   the account concerned, null when nobody is known
     * @param ?string         $name   the backend user's name at this moment; null for the other realms
     * @param ?string         $detail one short technical key, never anything the visitor typed
     * @param ?int            $actor  the backend user who did it to somebody else, else null
     */
    public static function write(
        string $event,
        string $realm,
        int|string|null $user = null,
        ?string $name = null,
        ?string $detail = null,
        ?int $actor = null,
        ?int $now = null,
    ): void {
        try {
            $now ??= time();
            $ip      = null;
            $device  = null;
            if (DI::getInstance()->has('Request')) {
                $request = DI::getRequest();
                $ip      = $request->getClientIp();
                $agent   = trim((string) $request->getUserAgent());
                $device  = $agent !== '' ? DeviceLabel::fromUserAgent($agent) : null;
            }

            $refused = in_array($event, self::REFUSED, true);
            if ($refused) {
                // Counted before any bound of this log: what is not written still counts.
                AccessAlarm::refused($event, $realm, $now);
                if (!self::mayWrite($event, $realm, $detail, $ip, $now)) {
                    return;
                }
            }

            self::append($refused, [
                'at'     => date('c', $now),
                'event'  => $event,
                'realm'  => $realm,
                'user'   => $user === '' ? null : $user,
                'name'   => $name === '' ? null : $name,
                'actor'  => $actor,
                'detail' => $detail !== null && $detail !== '' ? mb_substr($detail, 0, 250) : null,
                'ip'     => $ip,
                'device' => $device,
            ], $now);
        } catch (\Throwable) {
            // See the class docblock: a log is never worth a failed sign-in.
        }
    }

    /**
     * The newest lines of both kinds, newest first. Only the tail of the files is read
     * ({@see self::TAIL_BYTES} per kind); `cut` says that older lines exist which are not here.
     *
     * @return array{rows: list<array<string, mixed>>, cut: bool}
     */
    public static function recent(): array
    {
        $dir = self::dir();
        if ($dir === null) {
            return ['rows' => [], 'cut' => false];
        }

        $rows = [];
        $cut  = false;
        foreach (self::KINDS as $kind) {
            $budget = self::TAIL_BYTES;
            foreach (array_reverse(self::files($dir, $kind)) as $file) {
                $size = (int) @filesize($file);
                $cut  = $cut || $size > $budget;
                foreach (array_reverse(self::tail($file, $size, $budget)) as $line) {
                    $row = json_decode($line, true);
                    $at  = is_array($row) && is_string($row['at'] ?? null) ? strtotime($row['at']) : false;
                    if ($at !== false) {
                        $rows[] = ['time' => $at] + $row;
                    }
                }
                $budget -= min($size, $budget);
            }
        }
        // Stable: within one second each kind keeps its own newest-first order.
        usort($rows, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);

        return ['rows' => $rows, 'cut' => $cut];
    }

    /** May this refused line be written? The bounds of the class docblock; no counter = yes. */
    private static function mayWrite(string $event, string $realm, ?string $detail, ?string $ip, int $now): bool
    {
        $throttle = new FileThrottle(self::base() . '/' . self::THROTTLE_DIR);
        try {
            if (in_array($detail, self::NOT_JUDGED, true)) {
                $address = FileThrottle::normalizeIp((string) $ip) ?? 'unknown';
                if (!@$throttle->allow("line:{$realm}:{$event}:{$address}", 1, 3600, $now)) {
                    return false;
                }
            }
            if (@$throttle->allow("realm:{$realm}", self::REFUSED_PER_HOUR, 3600, $now)) {
                return true;
            }
            if (@$throttle->allow("capped:{$realm}", 1, 3600, $now)) {
                self::append(true, [
                    'at' => date('c', $now), 'event' => 'log.capped', 'realm' => $realm, 'user' => null, 'name' => null,
                    'actor' => null, 'detail' => null, 'ip' => null, 'device' => null,
                ], $now);
            }

            return false;
        } catch (\RuntimeException) {
            return true; // the log is evidence: without a counter the line is written
        }
    }

    /** @param array<string, scalar|null> $row */
    private static function append(bool $refused, array $row, int $now): void
    {
        $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $dir  = self::dir();
        if ($line === false || $dir === null) {
            return;
        }

        $file  = $dir . '/' . self::KINDS[$refused ? 1 : 0] . '-' . date('Y-m', $now) . '.jsonl';
        $isNew = !is_file($file);
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        if ($isNew) {
            self::sweep($dir, $now);
        }
    }

    /** Deletes the monthly files, of both kinds, whose whole month is past the retention. */
    private static function sweep(string $dir, int $now): void
    {
        $cutoff = $now - self::RETENTION_DAYS * 86400;
        foreach (self::KINDS as $kind) {
            foreach (self::files($dir, $kind) as $file) {
                // The FILE's month decides, not its mtime: an untouched month must still expire.
                preg_match('/-(\d{4})-(\d{2})\.jsonl$/', $file, $m);
                if (mktime(23, 59, 59, (int) $m[2] + 1, 0, (int) $m[1]) < $cutoff) {
                    @unlink($file);
                }
            }
        }
    }

    /** @return list<string> the monthly files of one kind, oldest first */
    private static function files(string $dir, string $kind): array
    {
        $files = glob($dir . '/' . $kind . '-[0-9][0-9][0-9][0-9]-[0-9][0-9].jsonl') ?: [];
        sort($files);

        return $files;
    }

    /**
     * The complete lines within the last $budget bytes of a file, oldest first. A line cut at the
     * start of the window is dropped.
     *
     * @return list<string>
     */
    private static function tail(string $file, int $size, int $budget): array
    {
        $length = min($size, $budget);
        if ($length <= 0) {
            return [];
        }
        $chunk = @file_get_contents($file, false, null, $size - $length, $length);
        if ($chunk === false) {
            return [];
        }
        $lines = explode("\n", $chunk);
        if ($length < $size) {
            array_shift($lines);
        }

        return array_values(array_filter($lines, static fn(string $line): bool => trim($line) !== ''));
    }

    private static function base(): string
    {
        return rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/');
    }

    private static function dir(): ?string
    {
        if (!defined('ABS_BASE_PATH')) {
            return null;
        }
        $dir = self::base() . '/' . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        return $dir;
    }
}
