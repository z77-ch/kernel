<?php

namespace Z77\Shared\Backup;

use Z77\Shared\Libraries\ConfigLocator;

/**
 * Installation-wide backup orchestration — deliberately HTTP-free so the
 * backend UI and the CLI entry (`vendor/bin/z77-backup`, ADR-028) share one
 * implementation. Reads its settings from `config/client/backup.inc.php` (seed-once,
 * see docs/topics/backup.md) and the database connection from
 * `config/client/database.inc.php` — the one connection config, shared with
 * the Doctrine driver (ADR-039 decision 4); every failure throws \RuntimeException.
 *
 * Types: data (the data/ tree), db (SQL dump, only when a database is
 * configured), full (project root minus the configured excludes, plus the
 * SQL dump as `database/{name}.sql` when a database is configured).
 */
final class BackupService
{
    private const DEFAULT_DIR       = 'backup';
    private const DEFAULT_RETENTION = ['data' => 10, 'db' => 10, 'full' => 5];
    private const DEFAULT_MAX_AGE_DAYS = 1;

    /** The deny file seeded into the backup root ({@see ensureDir()}); the installer's template. */
    private const DENY_TEMPLATE = __DIR__ . '/../../../core/res/htaccess-deny';

    /**
     * A dump or `.tmp` archive older than this is a leftover of an aborted run ({@see sweepOrphans()}).
     * A day: far longer than any run, so a run in progress never loses its own file.
     */
    private const ORPHAN_AGE_SECONDS = 86400;

    /**
     * `var` — the whole tree, not `var/cache`. Everything below `var/` is
     * scratch space the installation rebuilds by itself: the page cache, the
     * APCu stamp, the release switches, the throttle counters. It may be deleted
     * at any moment without losing information, which is exactly what an archive
     * has no reason to carry. (`var` was `lib` until ADR-035 renamed it; an
     * installation whose seed-once config still says `lib` keeps excluding a
     * directory that no longer exists and silently archives `var/` — the
     * migration step that fixes that is in release-structure.md.)
     *
     * Naming the tree instead of listing its members is the point: a future
     * `var/something` is covered the day it appears. The list would need
     * maintaining, and the one time it was not, the throttle counters ended up
     * in every full archive.
     *
     * `logs/` is deliberately NOT under `var/` and NOT excluded: it carries the
     * form log (FormLog — submitted enquiries), which is a record and belongs in
     * the archive.
     *
     * `.git`, `.vscode`, `.claude` (BACKUP-SCOPE-001, 2026-12-12): development
     * metadata — repository history, editor workspace (`sftp.json` with host and
     * user), assistant settings. Nothing an installation needs to come back, and
     * some of it is credentials. A default, so an operator may take one back into
     * the archive; seed-once, so an existing installation adds them to its own
     * `fullExcludes` by hand (the BACKUP-LIB-001 shape).
     */
    private const DEFAULT_EXCLUDES  = ['vendor', 'node_modules', 'backup', 'var', '.git', '.vscode', '.claude'];

    /**
     * Never part of a data backup, relative to `data/`: the job runtime state
     * (queue, schedules' bookkeeping, lock files, heartbeat).
     *
     * Two reasons, both binding. It is transient state — a restore must not
     * resurrect a queue of work from whenever the archive was taken, the same
     * argument that keeps a running job out of systemConfig (bootstrap.md).
     * And it MOVES while the archive is being written: `ZipArchive` reads the
     * files at `close()`, not at `addFile()`, so a `queue.json` replaced by the
     * very backup job that is running fails the whole archive with
     * "ZipArchive::close(): Read error".
     *
     * Not configurable — this is not an operator's choice.
     *
     * `framework/import` (ADR-032) is the same class of state: the staging
     * area + persisted import plans are transient — restoring them into
     * another environment would resurrect a half-decided import against data
     * that no longer matches its fingerprints.
     *
     * `dms/zips` (DMS-ZIP-001): ZIP bundles of the Drive. Personal manifests with an
     * expiry, rewritten while a job counts their checksums; restored, they would point at
     * documents that may have moved on, and nothing is lost: a bundle is made again in a
     * click.
     */
    private const DATA_EXCLUDES = ['framework/jobs', 'framework/import', 'dms/zips'];

    /**
     * Never part of a full backup, relative to the project root, and — like
     * DATA_EXCLUDES — appended unconditionally, NOT through the seed-once
     * `fullExcludes` config: a changed default never reaches an installation
     * that already has its copy (BACKUP-LIB-001, twice).
     *
     * `logs/stats`: the raw statistics lines (docs/topics/stats.md). They carry
     * a daily visitor key and are deleted after seven days by `stats-rollup` —
     * that deletion is the privacy promise, and an archive that keeps them for
     * months would break it silently (owner decision E2, 2026-09-23). `logs/`
     * itself stays IN: the form log is a record. (Files written before
     * 2026-09-23 lie directly in `logs/` and ride along until the rollup has
     * swept them — at most RAW_RETENTION_DAYS after the deploy; stats.md
     * STATS-008.)
     */
    private const FIXED_EXCLUDES = ['logs/stats'];

    private string $baseDir;
    private array  $config;
    private array  $database;

    /**
     * @param array $config   the backup policy (`config/client/backup.inc.php`)
     * @param array $database the connection (`config/client/database.inc.php`): host, port, name, user, password
     */
    public function __construct(
        string $baseDir,
        array $config = [],
        #[\SensitiveParameter] array $database = [],
        private ?DbDumperInterface $dbDumper = null
    ) {
        $this->baseDir  = rtrim(str_replace('\\', '/', $baseDir), '/');
        $this->config   = $config;
        $this->database = $database;
    }

    /** Builds the service from a project root, reading the backup and database configs when present. */
    public static function fromProjectRoot(string $baseDir): self
    {
        return new self($baseDir, self::readConfig($baseDir, 'backup'), self::readConfig($baseDir, 'database'));
    }

    /**
     * The split lookup every reader uses (ADR-036: config/vendor → config/client
     * → legacy flat), with the root passed explicitly — single-purpose binaries
     * hand over their own root and have no ABS_BASE_PATH.
     */
    private static function readConfig(string $baseDir, string $name): array
    {
        $file = ConfigLocator::path("{$name}.inc.php", $baseDir);
        if ($file === null) {
            return [];
        }
        $config = require $file;

        return is_array($config) ? $config : [];
    }

    /** An empty database name in config/client/database.inc.php means: no database. */
    public function isDatabaseConfigured(): bool
    {
        return trim((string)($this->database['name'] ?? '')) !== '';
    }

    public function history(): BackupHistory
    {
        return new BackupHistory($this->backupRoot());
    }

    /**
     * Runs one backup and applies the retention policy of its type.
     *
     * @param string $trigger 'manual' (backend UI) or 'cron' (CLI)
     */
    public function run(BackupType $type, string $trigger): BackupEntry
    {
        $startedAt = microtime(true);
        $dir       = $this->history()->typeDir($type);
        $this->ensureDir($dir);

        // One run per type at a time, across every entry point (BACKUP-LOCK-001).
        $lock = $this->acquireLock($type);
        try {
            $this->sweepOrphans($dir);

            $zipPath  = $this->reserveArchivePath($dir, $type);
            $archiver = new ZipArchiver($this->allowedRoots());

            // Private at creation (BACKUP-PERMS-001): the dump and the scratch
            // archive are the whole installation in the clear. The mask covers
            // this process and the dump client it starts; the deny file and the
            // directories are created before it, the sidecar after it.
            $previousUmask = umask(0077);
            try {
                $files = match ($type) {
                    BackupType::Data => $archiver->zipDirectory($this->baseDir . '/data', $zipPath, self::DATA_EXCLUDES),
                    BackupType::Full => $this->runFullBackup($archiver, $zipPath),
                    BackupType::Db   => $this->runDbBackup($archiver, $zipPath),
                };
            } finally {
                umask($previousUmask);
            }
            // Owner read/write, group read: a cron and a web process of one shared
            // group can both serve the archive; nobody else (backup.md BACKUP-PERMS-001).
            @chmod($zipPath, 0640);

            $meta = [
                'trigger'          => $trigger,
                'started_at'       => date('c', (int)$startedAt),
                'duration_seconds' => round(microtime(true) - $startedAt, 2),
                'status'           => 'ok',
                'files'            => $files,
            ];
            $skipped = $archiver->skippedOutside();
            if ($skipped !== []) {
                // BACKUP-SYMLINK-002: a link out of the installation is not followed.
                $meta['skipped_outside'] = $skipped;
                error_log('[backup] ' . $type->value . ': ' . count($skipped)
                    . ' linked entries resolve outside the installation and were skipped: '
                    . implode(', ', array_slice($skipped, 0, 10)));
            }
            $this->writeMeta($zipPath, $meta);

            $this->applyRetention($type);

            $scan = $this->history()->scan($type);
            foreach ($scan as $entry) {
                if ($entry->getFileName() === basename($zipPath)) {
                    return $entry;
                }
            }
            // Unreachable unless retention 0-length-deleted the fresh archive.
            throw new \RuntimeException('Backup archive vanished after creation: ' . basename($zipPath));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The type's lock in the shared backup root (`<backupRoot>/.<type>.lock`,
     * BACKUP-LOCK-001). The job runner's per-job lock covers only scheduled runs;
     * the CLI, the backend button and the restore's safety backup all reach
     * {@see run()} directly, so the coordination lives here. Non-blocking: a
     * second run of the same type is refused, not queued. An OS lock frees itself
     * when the process dies; the file is never deleted (the JobLock reasoning).
     *
     * @return resource
     * @throws BackupRunningException when another process holds the lock
     */
    private function acquireLock(BackupType $type)
    {
        $path   = $this->backupRoot() . '/.' . $type->value . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open the backup lock file: {$path}");
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new BackupRunningException(
                "A '{$type->value}' backup is already running — try again when it has finished."
            );
        }

        return $handle;
    }

    /**
     * The final archive path, unique for this run (BACKUP-LOCK-001). Called under
     * the type lock: a second run within the same second takes the next free
     * second, so the name format — and with it the history pattern and retention,
     * which read the time from the name — stays exactly as it was.
     */
    private function reserveArchivePath(string $dir, BackupType $type): string
    {
        $time = time();
        do {
            $path = $dir . '/' . date('Y-m-d_His', $time) . '_' . $type->value . '.zip';
            $time++;
        } while (file_exists($path));

        return $path;
    }

    /**
     * Where a followed link may lead (BACKUP-SYMLINK-002): the project root and,
     * in the release layout (`<base>/releases/<name>`, release-structure.md), the
     * layout's `<base>/shared/` — the stores the release's signposts point at
     * (`data`, `config/client`, `logs`, `public/media` …). The runtime has no copy
     * of `.releases/target.json`, so the shared root is derived from the layout,
     * not read from a list. Anything else a link reaches is skipped.
     *
     * @return list<string>
     */
    private function allowedRoots(): array
    {
        $roots = [$this->baseDir];
        $real  = realpath($this->baseDir);
        if ($real !== false) {
            $real = str_replace('\\', '/', $real);
            if (basename(dirname($real)) === 'releases' && is_dir(dirname($real, 2) . '/shared')) {
                $roots[] = dirname($real, 2) . '/shared';
            }
        }

        return $roots;
    }

    /** This run's own dump file beside the archive: `<final>.zip.<random>.sql` (BACKUP-LOCK-001). */
    private function scratchSqlPath(string $zipPath): string
    {
        return $zipPath . '.' . bin2hex(random_bytes(6)) . '.sql';
    }

    /** Deletes one backup (archive + meta sidecar). Unknown names are rejected upstream. */
    public function delete(BackupType $type, string $fileName): void
    {
        $path = $this->history()->resolvePath($type, $fileName);
        if ($path === null) {
            throw new \RuntimeException("Backup not found: {$fileName}");
        }
        if (!unlink($path)) {
            throw new \RuntimeException("Failed to delete backup: {$fileName}");
        }
        $meta = $this->history()->metaPath($path);
        if (is_file($meta) && !unlink($meta)) {
            throw new \RuntimeException("Failed to delete backup meta file: " . basename($meta));
        }
    }

    /**
     * After how many days without a new backup the backend dashboard asks for
     * one (ADR-052, owner 2026-10-22: daily — default 1). The policy key
     * `maxAgeDays` of `config/client/backup.inc.php`, the one place (Rule 2);
     * a value below 1 is read as 1.
     */
    public function maxAgeDays(): int
    {
        return max(1, (int)($this->config['maxAgeDays'] ?? self::DEFAULT_MAX_AGE_DAYS));
    }

    /** The newest backup of any type, or null when there is none. */
    public function latest(): ?BackupEntry
    {
        $latest  = null;
        $history = $this->history();
        foreach (BackupType::cases() as $type) {
            $newest = $history->scan($type)[0] ?? null;
            if ($newest !== null && ($latest === null || $newest->getCreatedAt() > $latest->getCreatedAt())) {
                $latest = $newest;
            }
        }

        return $latest;
    }
    public function backupRoot(): string
    {
        $dir = trim((string)($this->config['dir'] ?? self::DEFAULT_DIR), '/');

        return $this->baseDir . '/' . ($dir === '' ? self::DEFAULT_DIR : $dir);
    }

    /** @return list<string> project-relative exclude paths for the full backup */
    public function fullExcludes(): array
    {
        $configured = $this->config['fullExcludes'] ?? self::DEFAULT_EXCLUDES;
        $excludes   = is_array($configured) ? array_values($configured) : self::DEFAULT_EXCLUDES;

        // The backup root itself is always excluded — a full backup that
        // contains all previous backups grows without bound (recursion guard).
        $backupRel = ltrim(substr($this->backupRoot(), strlen($this->baseDir)), '/');
        if (!in_array($backupRel, $excludes, true)) {
            $excludes[] = $backupRel;
        }

        // The job runtime state is excluded here too, and unconditionally: the
        // configured list is the operator's, but this one is not negotiable —
        // see DATA_EXCLUDES for why (transient state + it moves mid-archive).
        foreach (self::DATA_EXCLUDES as $jobPath) {
            $rel = 'data/' . $jobPath;
            if (!in_array($rel, $excludes, true)) {
                $excludes[] = $rel;
            }
        }

        // Same standing, own reason — see FIXED_EXCLUDES.
        foreach (self::FIXED_EXCLUDES as $rel) {
            if (!in_array($rel, $excludes, true)) {
                $excludes[] = $rel;
            }
        }

        return $excludes;
    }

    private function runDbBackup(ZipArchiver $archiver, string $zipPath): int
    {
        if (!$this->isDatabaseConfigured()) {
            throw new \RuntimeException(
                'No database configured — set "name" (and the credentials) in config/client/database.inc.php first.'
            );
        }

        $sqlFile = $this->scratchSqlPath($zipPath);

        try {
            $this->dumpDatabase($sqlFile);
            return $archiver->zipFile($sqlFile, $zipPath, basename($zipPath, '.zip') . '.sql');
        } finally {
            @unlink($sqlFile);
        }
    }

    /**
     * The project tree plus — when a database is configured — its SQL dump as
     * `database/{name}.sql` inside the same archive. «Full» means the whole
     * installation, and since ADR-039 that includes the relational data; a full
     * archive that left the database out would restore a project whose
     * invoices, journals and debtors are gone while looking complete. A dump
     * failure therefore fails the whole run (the installer error model: loud,
     * not partial). Without a configured database the archive is the file
     * tree alone, exactly as before.
     *
     * The dump is written next to the archive and packed through the same
     * `.tmp`-then-rename write as the tree; it is removed afterwards — the
     * archive is the only copy.
     */
    private function runFullBackup(ZipArchiver $archiver, string $zipPath): int
    {
        if (!$this->isDatabaseConfigured()) {
            return $archiver->zipDirectory($this->baseDir, $zipPath, $this->fullExcludes());
        }

        $sqlFile = $this->scratchSqlPath($zipPath);

        try {
            $this->dumpDatabase($sqlFile);
            $entryName = 'database/' . trim((string)$this->database['name']) . '.sql';

            return $archiver->zipDirectory(
                $this->baseDir,
                $zipPath,
                $this->fullExcludes(),
                [$entryName => $sqlFile]
            );
        } finally {
            @unlink($sqlFile);
        }
    }

    /** Writes the configured database to $sqlFile through the dumper (`MysqlDumper` unless injected). */
    private function dumpDatabase(string $sqlFile): void
    {
        ($this->dbDumper ?? new MysqlDumper())->dump($this->dumpConfig(), $sqlFile);
    }

    /**
     * The connection as the dumper sees it: host, port, name and the
     * application user from config/client/database.inc.php, the `dump` block
     * of the backup config on top — its binary, and its read-only backup user
     * when one is configured (the one deviation the backup config may record;
     * host and database name are never repeated there).
     */
    private function dumpConfig(): array
    {
        // The connection moved out of the backup config (ADR-039 decision 4).
        // A block left behind would silently dump a database nobody maintains
        // there any more — refuse instead of guessing which copy is current.
        // Only the `db` type cares; data and full backups run regardless.
        if (is_array($this->config['database'] ?? null)) {
            throw new \RuntimeException(
                "config/client/backup.inc.php still carries a 'database' block — the connection lives in "
                . "config/client/database.inc.php now (ADR-039); keep only 'dump' (mysqldump binary, "
                . "optional backup user) in the backup config."
            );
        }

        $dump     = is_array($this->config['dump'] ?? null) ? $this->config['dump'] : [];
        $dbConfig = $this->database;

        if (trim((string)($dump['user'] ?? '')) !== '') {
            $dbConfig['user']     = (string)$dump['user'];
            $dbConfig['password'] = (string)($dump['password'] ?? '');
        }
        $dbConfig['mysqldump'] = $dump['mysqldump'] ?? 'mysqldump';

        return $dbConfig;
    }

    /**
     * Applies the type's retention (config `retention`): an integer keeps the
     * newest N (0 = unlimited), an array is the tiered form — all of the last
     * days, one per week, one per month … so a mistake discovered LATE still
     * has a clean state to restore. The decision itself is
     * {@see RetentionPolicy} (pure, harness-tested); this method only feeds
     * it the names and deletes what it drops.
     */
    private function applyRetention(BackupType $type): void
    {
        $retention = $this->config['retention'][$type->value]
            ?? self::DEFAULT_RETENTION[$type->value];

        $names = array_map(
            static fn(BackupEntry $entry): string => $entry->getFileName(),
            $this->history()->scan($type),
        );

        foreach (RetentionPolicy::drops($names, is_array($retention) ? $retention : (int) $retention) as $name) {
            $this->delete($type, $name);
        }
    }

    private function writeMeta(string $zipPath, array $meta): void
    {
        $metaPath = $this->history()->metaPath($zipPath);
        $json     = json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($metaPath, $json) === false) {
            throw new \RuntimeException('Failed to write backup meta file: ' . basename($metaPath));
        }
    }

    /**
     * Creates the type directory and seeds the deny file into the backup ROOT (BACKUP-DENY-001):
     * the archives carry password hashes, mail credentials and the SQL dump, and the root sits
     * in the project root beside `data/` — the same standing as the stores the installer guards
     * (`Install::DENY_DIRS`). The installer seeds it only where `backup/` exists at install
     * time; the directory usually appears with the first run, so the run seeds it too.
     * Seed-once: an existing `.htaccess` is never touched. A deny file that cannot be written
     * fails the run — loud, not an archive lying unguarded.
     */
    private function ensureDir(string $dir): void
    {
        // 0750 (BACKUP-PERMS-001): the archives are for the installation's owner and its group.
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create backup directory: {$dir}");
        }

        $deny = $this->backupRoot() . '/.htaccess';
        if (is_file($deny)) {
            return;
        }
        $template = @file_get_contents(self::DENY_TEMPLATE);
        if ($template === false || @file_put_contents($deny, $template, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write the deny file into the backup directory: ' . $deny);
        }
    }

    /**
     * Removes the SQL dumps an aborted run left beside its archive (BACKUP-ORPHAN-001). A run
     * deletes its dump in `finally`; a process killed mid-run (timeout, OOM, a deploy) never
     * gets there, and the dump — the whole database in plain text — would lie in the backup
     * directory for good, invisible to the history and to retention. Only dumps older than
     * ORPHAN_AGE_SECONDS go: a run in progress (the backend and the cron at the same time)
     * keeps its own. The `.tmp` archive of an aborted run goes the same way.
     */
    private function sweepOrphans(string $dir): void
    {
        $cutoff = time() - self::ORPHAN_AGE_SECONDS;
        // `*.zip*.sql` / `*.zip*.tmp`: the per-run names (`<final>.zip.<random>.sql`, BACKUP-LOCK-001)
        // and the shared names runs used before 2026-12-12.
        foreach (array_merge(glob($dir . '/*.zip*.sql') ?: [], glob($dir . '/*.zip*.tmp') ?: []) as $orphan) {
            $mtime = @filemtime($orphan);
            if ($mtime !== false && $mtime < $cutoff && !@unlink($orphan)) {
                error_log('[backup] cannot remove a leftover of an aborted run: ' . $orphan);
            }
        }
    }
}
