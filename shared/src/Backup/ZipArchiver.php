<?php

namespace Z77\Shared\Backup;

/**
 * Recursive ZIP packing with an exclude list (`ext-zip`). Writes to a `.tmp`
 * name and renames on success, so an aborted run never leaves a file that
 * {@see BackupHistory} would list as a valid backup. Files only — empty
 * directories are not recorded (the installer recreates the project tree).
 *
 * SYMLINKED DIRECTORIES ARE FOLLOWED — the release layout (see
 * docs/01-handbook/release-structure.md) turns `data/`, `config/`, `logs/`
 * and `public/media` into links into `shared/`, and the previous
 * RecursiveDirectoryIterator treated a link as a leaf: `hasChildren()` said
 * no (link view), `isFile()` said no (target view — a directory), and the
 * whole tree silently dropped out of the archive.
 *
 * The walk is therefore an explicit scandir()/is_dir() recursion, NOT the
 * iterator with FOLLOW_SYMLINKS: the decision «may I descend?» is asked
 * PATH-BASED, and path resolution treats a real directory, a symlink and an
 * NTFS junction identically. (The flag does not: it consults the directory
 * entry's type, and a Windows junction reports «unknown» there, so the
 * iterator still refuses to descend — measured, not assumed.) Entries keep
 * the link-side path, so the exclude list matches unchanged.
 *
 * The price of following is paid right next to it: a realpath visited set on
 * directories. It stops a cycle (a link pointing at an ancestor would recurse
 * forever) and packs a tree that is reachable under two names only once.
 * ⚠️ Following and the set are a PAIR — never keep one without the other. A
 * flat installation has no links, the set never hits, behaviour is unchanged.
 *
 * Following is BOUNDED (BACKUP-SYMLINK-002): every file and directory is
 * resolved, and a target outside the allowed roots — the source directory, or
 * what the caller names (BackupService: the project root and the release
 * layout's `shared/`) — is skipped and listed in {@see skippedOutside()}. A link
 * to a neighbouring application's directory therefore never lands in an
 * archive. The excludes apply to the resolved target as well as to the archive
 * name, so an excluded tree reached under a second name stays out.
 *
 * Every run writes its own scratch archive (`<final>.<random>.tmp`), so two
 * processes never share one temporary file (BACKUP-LOCK-001).
 */
final class ZipArchiver
{
    /** @var list<string> archive-relative names skipped because they resolve outside the allowed roots */
    private array $skippedOutside = [];

    /**
     * @param list<string> $allowedRoots absolute directories a followed link may
     *                                   resolve into; empty = the source directory alone
     */
    public function __construct(private array $allowedRoots = []) {}

    /**
     * What the last {@see zipDirectory()} left out because it resolved outside
     * the allowed roots (archive-relative names; a directory is listed once).
     *
     * @return list<string>
     */
    public function skippedOutside(): array
    {
        return $this->skippedOutside;
    }
    /**
     * Packs $sourceDir recursively into $zipPath.
     *
     * @param list<string> $excludeRelPaths paths relative to $sourceDir (forward
     *                                      slashes, no leading slash); an entry
     *                                      excludes that file or whole subtree.
     * @param array<string, string> $extraFiles files from OUTSIDE the tree to pack
     *                                      into the same archive, entry name =>
     *                                      absolute path (the full backup adds
     *                                      the database dump this way). They must
     *                                      exist until this method returns —
     *                                      `ZipArchive` reads at close().
     *
     * @return int number of files added (tree + extras)
     */
    public function zipDirectory(string $sourceDir, string $zipPath, array $excludeRelPaths = [], array $extraFiles = []): int
    {
        $sourceDir = rtrim(str_replace('\\', '/', $sourceDir), '/');
        if (!is_dir($sourceDir)) {
            throw new \RuntimeException("Backup source directory not found: {$sourceDir}");
        }

        $excludes = array_values(array_filter(array_map(
            static fn(string $p): string => trim(str_replace('\\', '/', $p), '/'),
            $excludeRelPaths
        ), static fn(string $p): bool => $p !== ''));

        $this->skippedOutside = [];
        $tmpPath = $this->tmpPath($zipPath);
        $zip     = $this->openForWrite($tmpPath);

        // Cycle/duplicate guard (see class docblock). Seeded with the root so
        // a link pointing back AT the source is a no-op instead of an endless
        // descent.
        $visited  = [];
        $rootReal = realpath($sourceDir);
        if ($rootReal !== false) {
            $visited[str_replace('\\', '/', $rootReal)] = true;
        }

        // Containment (BACKUP-SYMLINK-002): resolved roots, and the resolved
        // targets of the excludes — compared component-wise ({@see within()}).
        $roots = [];
        foreach ($this->allowedRoots === [] ? [$sourceDir] : $this->allowedRoots as $allowed) {
            $real = realpath($allowed);
            if ($real !== false) {
                $roots[] = $this->compareKey($real);
            }
        }
        $realExcludes = [];
        foreach ($excludes as $exclude) {
            $real = realpath($sourceDir . '/' . $exclude);
            if ($real !== false) {
                $realExcludes[] = $this->compareKey($real);
            }
        }

        try {
            $count = $this->addTree($zip, $sourceDir, '', $excludes, $visited, $roots, $realExcludes);
            foreach ($extraFiles as $entryName => $filePath) {
                if (!is_file($filePath)) {
                    throw new \RuntimeException("Backup source file not found: {$filePath}");
                }
                if (!$zip->addFile($filePath, $entryName)) {
                    throw new \RuntimeException("Failed to add file to backup archive: {$entryName}");
                }
                $count++;
            }
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($tmpPath);
            throw $e;
        }

        $this->finalize($zip, $tmpPath, $zipPath);

        return $count;
    }

    /**
     * Adds one directory level and recurses. Excluded subtrees are pruned at
     * descend time (never walks into vendor/ etc.); a dangling link is
     * neither a directory nor a file and is skipped silently.
     *
     * ⚠️ An unreadable directory is LOUD, not skipped: a backup that quietly
     * leaves things out is the failure mode this class exists to avoid.
     *
     * @param array<string, true> $visited realpath (forward slashes) of every
     *                                     directory already descended into
     * @param list<string> $roots          allowed roots, as {@see compareKey()}
     * @param list<string> $realExcludes   resolved exclude targets, as {@see compareKey()}
     */
    private function addTree(
        \ZipArchive $zip,
        string $dir,
        string $relPrefix,
        array $excludes,
        array &$visited,
        array $roots,
        array $realExcludes
    ): int {
        $entries = scandir($dir);
        if ($entries === false) {
            throw new \RuntimeException("Backup: cannot read directory '{$dir}'.");
        }

        $count = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $rel = $relPrefix === '' ? $entry : $relPrefix . '/' . $entry;
            foreach ($excludes as $exclude) {
                if ($rel === $exclude || str_starts_with($rel, $exclude . '/')) {
                    continue 2;
                }
            }

            $path  = $dir . '/' . $entry;
            $isDir = is_dir($path);
            if (!$isDir && !is_file($path)) {
                continue;   // a dangling link: nothing to pack
            }

            // realpath answers the same string for every route to a file or
            // directory — false means a dangling link, which has nothing to
            // pack either.
            $real = realpath($path);
            if ($real === false) {
                continue;
            }
            $key = $this->compareKey($real);
            if ($this->within($key, $realExcludes)) {
                continue;   // an excluded tree reached under another name
            }
            if (!$this->within($key, $roots)) {
                $this->skippedOutside[] = $rel;
                continue;
            }

            if ($isDir) {
                $real = str_replace('\\', '/', $real);
                if (isset($visited[$real])) {
                    continue;
                }
                $visited[$real] = true;
                $count += $this->addTree($zip, $path, $rel, $excludes, $visited, $roots, $realExcludes);
            } else {
                if (!$zip->addFile($path, $rel)) {
                    throw new \RuntimeException("Failed to add file to backup archive: {$rel}");
                }
                $count++;
            }
        }

        return $count;
    }

    /** Packs a single file into $zipPath under $entryName (used for DB dumps). */
    public function zipFile(string $filePath, string $zipPath, string $entryName): int
    {
        if (!is_file($filePath)) {
            throw new \RuntimeException("Backup source file not found: {$filePath}");
        }

        $tmpPath = $this->tmpPath($zipPath);
        $zip     = $this->openForWrite($tmpPath);
        if (!$zip->addFile($filePath, $entryName)) {
            $zip->close();
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to add file to backup archive: {$entryName}");
        }
        $this->finalize($zip, $tmpPath, $zipPath);

        return 1;
    }

    private function openForWrite(string $tmpPath): \ZipArchive
    {
        $zip    = new \ZipArchive();
        $result = $zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($result !== true) {
            throw new \RuntimeException("Failed to create backup archive (ZipArchive error {$result}): {$tmpPath}");
        }
        return $zip;
    }

    private function finalize(\ZipArchive $zip, string $tmpPath, string $zipPath): void
    {
        if (!$zip->close()) {
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to write backup archive: {$zipPath}");
        }
        if (!rename($tmpPath, $zipPath)) {
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to move backup archive into place: {$zipPath}");
        }
    }

    /**
     * This run's own scratch archive beside the final one: `<final>.<random>.tmp`.
     * Never listed (the history pattern ends in `.zip`), swept by
     * BackupService::sweepOrphans() when a dead run leaves it behind.
     */
    private function tmpPath(string $zipPath): string
    {
        return $zipPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
    }

    /** A resolved path in the form the containment checks compare (slashes; case-folded on Windows). */
    private function compareKey(string $real): string
    {
        $key = rtrim(str_replace('\\', '/', $real), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($key) : $key;
    }

    /**
     * True when $key is one of $bases or lies below one of them — component-wise,
     * so `/a/bc` is not below `/a/b`.
     *
     * @param list<string> $bases
     */
    private function within(string $key, array $bases): bool
    {
        foreach ($bases as $base) {
            if ($key === $base || str_starts_with($key, $base . '/')) {
                return true;
            }
        }

        return false;
    }

    private function relativePath(string $baseDir, string $path): string
    {
        return ltrim(substr(str_replace('\\', '/', $path), strlen($baseDir)), '/');
    }
}
