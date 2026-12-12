<?php

namespace Z77\Core\Libraries\Cache;

use Z77\Core\Http\Response\HtmlResponse;

/**
 * PageCache
 *
 * Stores fully rendered HTML pages on disk for replay on subsequent requests.
 * Each entry has an absolute expiry timestamp written as the first line of the
 * cache file; reads check it and return null on expiry.
 *
 * File path scheme: {cacheDir}/pages/{language}/{module}/{group}/{controller}/{action}.html
 * The structured path (instead of a hash) allows targeted invalidation of all
 * pages under a module, group, or controller without scanning every file.
 *
 * The store talks to its caller in HtmlResponse: get() returns a ready-to-send
 * response on hit, set() takes the live response object and persists its HTML.
 * This keeps the Dispatcher agnostic — it never sees the raw cached string and
 * uses the same response type whether the body came from cache or controller.
 *
 * Writes are synchronous — the page is large, batching gives no benefit, and
 * a deferred write that loses the file on a late crash would be worse than a
 * cache miss.
 *
 * Skip policy (no cache for POST, authenticated users, query strings, etc.)
 * is the caller's responsibility. PageCache itself is a dumb store.
 *
 * GENERATION (PAGE-CACHE-GEN-001): a render that started before an
 * invalidation must not be stored after it — it may show content that was
 * just unpublished, and would live on for a full TTL. The marker file
 * `{cacheDir}/pages.generation` carries the generation in its mtime. Every
 * clearAll() / invalidate*() moves it FIRST (strictly monotonic,
 * max(now, old+1)) and deletes afterwards; the Dispatcher reads it with
 * generation() before the action runs and hands it to set(), which writes
 * nothing when the marker moved and takes its file back when the marker moved
 * during the rename — the pattern of DataCache's CACHE-FLUSH-001. The same
 * marker keeps the mtime ETag strictly increasing across invalidations:
 * set() dates the entry to max(now, marker+1), so a page rewritten in the
 * same second as the invalidation never repeats the previous ETag.
 *
 * LINKS (PAGE-CACHE-GEN-001, EXT-CACHE-06): deleting never descends into a
 * link — a symlink or an NTFS junction inside `pages/` is removed itself, its
 * target is left alone; a `pages/` root that is a link is refused.
 */
class PageCache
{
    private const SUB_DIR    = 'pages';
    private const MARKER     = 'pages.generation';
    private const HEADER_PFX = '<!--z77-cache: expires=';
    private const HEADER_SFX = '-->';

    private string $absCacheDir = '';

    public function setCacheDir(string $absCacheDir): void
    {
        $this->absCacheDir = $absCacheDir;
    }

    /**
     * Returns the file mtime of a fresh cache entry for $identity, or null if
     * the file is missing or expired. Used by PageCachePolicy to compare
     * against the request's If-None-Match header without reading the body.
     * Stale files are deleted lazily here too.
     */
    public function getMtime(PageIdentity $identity): ?int
    {
        $file = $this->pathFor($identity);
        if (!is_readable($file)) {
            return null;
        }

        $handle = fopen($file, 'r');
        if ($handle === false) {
            return null;
        }
        $headerLine = fgets($handle);
        fclose($handle);
        if ($headerLine === false) {
            return null;
        }

        $expires = $this->parseExpiry(rtrim($headerLine, "\r\n"));
        if ($expires === null) {
            return null;
        }
        if ($expires < time()) {
            @unlink($file);
            return null;
        }

        $mtime = filemtime($file);
        return $mtime === false ? null : $mtime;
    }

    /**
     * Returns a ready-to-send response if a fresh entry exists for $identity.
     * Validates freshness via getMtime(); on hit, reads the body past the
     * header line. Stale files are deleted by getMtime().
     */
    public function get(PageIdentity $identity): ?HtmlResponse
    {
        $mtime = $this->getMtime($identity);
        if ($mtime === null) {
            return null;
        }

        $file    = $this->pathFor($identity);
        $content = file_get_contents($file);
        if ($content === false || $content === '') {
            return null;
        }

        $newlinePos = strpos($content, "\n");
        if ($newlinePos === false) {
            return null;
        }

        return HtmlResponse::fromCache(
            substr($content, $newlinePos + 1),
            $mtime
        );
    }

    /**
     * Persists the response's HTML for $identity with an absolute expiry of
     * now + $ttl seconds. Creates the directory tree on demand. Overwrites
     * any existing entry for the same identity. Returns the file mtime
     * (= ETag for the freshly written entry).
     *
     * Writes are atomic: the payload is staged in a temp file in the same
     * directory and then renamed onto the target. POSIX guarantees a single
     * filesystem rename is atomic; concurrent readers always see either the
     * old file or the fully-written new one, never a partially written one.
     *
     * $generation is the marker the caller read with generation() BEFORE it
     * rendered. When the marker moved since, nothing is written and null is
     * returned; when it moves during the rename, the file is taken back and
     * null is returned (PAGE-CACHE-GEN-001). Without it no check is made.
     */
    public function set(PageIdentity $identity, HtmlResponse $response, int $ttl, ?int $generation = null): ?int
    {
        if ($ttl <= 0) {
            throw new \InvalidArgumentException("PageCache::set() requires ttl > 0, got {$ttl}");
        }

        // An invalidation ran since the caller started rendering: what it rendered
        // may be exactly what was invalidated.
        if ($generation !== null && $this->generation() !== $generation) {
            return null;
        }

        $file = $this->pathFor($identity);
        $dir  = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("PageCache: could not create directory {$dir}");
        }

        $header  = self::HEADER_PFX . (time() + $ttl) . self::HEADER_SFX;
        $payload = $header . "\n" . $response->getHtml();

        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $payload) === false) {
            throw new \RuntimeException("PageCache: could not write {$tmp}");
        }
        // The ETag is the mtime: date the entry after the last invalidation, so a
        // page rewritten in the same second never repeats the previous ETag.
        @touch($tmp, max(time(), $this->generation() + 1));
        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("PageCache: could not rename {$tmp} to {$file}");
        }
        // An invalidation that moved the marker after the check above may have
        // passed this directory before the rename: take the file back.
        if ($generation !== null && $this->generation() !== $generation) {
            @unlink($file);
            return null;
        }

        clearstatcache(true, $file);
        $mtime = filemtime($file);
        if ($mtime === false) {
            throw new \RuntimeException("PageCache: could not stat {$file} after write");
        }
        return $mtime;
    }

    /**
     * Removes the cache entry for the given page if it exists.
     */
    public function invalidate(PageIdentity $identity): void
    {
        $this->advanceGeneration();
        $file = $this->pathFor($identity);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Removes every cached page under {module}/{group}/{controller}, across all languages.
     * Called by editor code when a controller's content changes.
     */
    public function invalidateController(string $module, string $group, string $controller): void
    {
        $this->advanceGeneration();
        $root = $this->root();
        if (!is_dir($root)) {
            return;
        }
        foreach (scandir($root) ?: [] as $lang) {
            if ($lang === '.' || $lang === '..') {
                continue;
            }
            $controllerDir = $root . '/' . $lang . '/' . $module . '/' . $group . '/' . $controller;
            if (is_dir($controllerDir)) {
                $this->rrmdir($controllerDir);
            }
        }
    }

    /**
     * Removes every cached page under {module}/{group}, across all languages and controllers.
     * Called by editor code when a navigation group is restructured.
     */
    public function invalidateGroup(string $module, string $group): void
    {
        $this->advanceGeneration();
        $root = $this->root();
        if (!is_dir($root)) {
            return;
        }
        foreach (scandir($root) ?: [] as $lang) {
            if ($lang === '.' || $lang === '..') {
                continue;
            }
            $groupDir = $root . '/' . $lang . '/' . $module . '/' . $group;
            if (is_dir($groupDir)) {
                $this->rrmdir($groupDir);
            }
        }
    }

    /**
     * Removes every cached page under {module}, across all languages and controllers.
     * Called by editor code when a module's cache config or structure changes.
     */
    public function invalidateModule(string $module): void
    {
        $this->advanceGeneration();
        $root = $this->root();
        if (!is_dir($root)) {
            return;
        }
        foreach (scandir($root) ?: [] as $lang) {
            if ($lang === '.' || $lang === '..') {
                continue;
            }
            $moduleDir = $root . '/' . $lang . '/' . $module;
            if (is_dir($moduleDir)) {
                $this->rrmdir($moduleDir);
            }
        }
    }

    /**
     * Removes every cached page. Used during full cache wipes (e.g. deploys).
     *
     * @throws \RuntimeException when `pages/` is a link — never delete outside `var/cache`
     */
    public function clearAll(): void
    {
        $this->advanceGeneration();
        $root = $this->root();
        if (self::isLink($root)) {
            throw new \RuntimeException("PageCache: {$root} is a link — refusing to clear through it.");
        }
        if (!is_dir($root)) {
            return;
        }
        $this->rrmdir($root, keepRoot: true);
    }

    /**
     * The page-cache generation: the marker's mtime, 0 when there is none yet.
     * Read it before rendering and pass it to set() (PAGE-CACHE-GEN-001).
     */
    public function generation(): int
    {
        $marker = $this->markerPath();
        clearstatcache(true, $marker);
        $mtime = @filemtime($marker);
        return $mtime === false ? 0 : $mtime;
    }

    /**
     * Moves the marker — strictly monotonic, because filemtime has one-second
     * resolution: max(now, old+1). Runs BEFORE anything is deleted, so a set()
     * racing the deletion either sees the new marker or wrote a file the
     * deletion still finds. An unwritable cache directory fails set() too —
     * same failure class, must not kill the caller.
     */
    private function advanceGeneration(): void
    {
        if ($this->absCacheDir === '') {
            return;
        }
        $marker = $this->markerPath();
        $dir    = dirname($marker);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        @touch($marker, max(time(), $this->generation() + 1));
        clearstatcache(true, $marker);
    }

    private function markerPath(): string
    {
        return rtrim($this->absCacheDir, '/') . '/' . self::MARKER;
    }

    private function pathFor(PageIdentity $id): string
    {
        return $this->root()
            . '/' . $id->language
            . '/' . $id->module
            . '/' . $id->group
            . '/' . $id->controller
            . '/' . $id->action . '.html';
    }

    private function root(): string
    {
        return rtrim($this->absCacheDir, '/') . '/' . self::SUB_DIR;
    }

    private function parseExpiry(string $header): ?int
    {
        if (!str_starts_with($header, self::HEADER_PFX) || !str_ends_with($header, self::HEADER_SFX)) {
            return null;
        }
        $raw = substr(
            $header,
            strlen(self::HEADER_PFX),
            -strlen(self::HEADER_SFX)
        );
        if (!ctype_digit($raw)) {
            return null;
        }
        return (int) $raw;
    }

    /**
     * Deletes a directory tree. A link (symlink or NTFS junction) is removed
     * itself and never descended into — its target lies outside the cache
     * (EXT-CACHE-06).
     */
    private function rrmdir(string $path, bool $keepRoot = false): void
    {
        if (self::isLink($path)) {
            if (!$keepRoot) {
                self::removeLink($path);
            }
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            if (self::isLink($full)) {
                self::removeLink($full);
            } elseif (is_dir($full)) {
                $this->rrmdir($full);
            } else {
                @unlink($full);
            }
        }
        if (!$keepRoot) {
            @rmdir($path);
        }
    }

    /**
     * True for a symlink, and on Windows also for an NTFS junction, which
     * is_link() does not report (the development platform; `mklink /J` needs no
     * privileges, a symlink does). A junction is a directory whose real path is
     * not its parent's real path plus its own name.
     */
    private static function isLink(string $path): bool
    {
        clearstatcache(true, $path);
        $isLink = is_link($path);
        // On Windows is_link() leaves a stat-cache entry that makes the next
        // is_dir() on a junction answer false — drop it.
        clearstatcache(true, $path);
        if ($isLink) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\' || !is_dir($path)) {
            return false;
        }
        $real   = realpath($path);
        $parent = realpath(dirname($path));
        if ($real === false || $parent === false) {
            return true; // unresolvable — treat as a link, never descend
        }
        $norm = static fn(string $p): string => strtolower(rtrim(str_replace('\\', '/', $p), '/'));
        return $norm($real) !== $norm($parent) . '/' . strtolower(basename($path));
    }

    /** Removes the link itself — a symlink via unlink(), a junction or directory symlink via rmdir(). */
    private static function removeLink(string $path): void
    {
        if (!@unlink($path)) {
            @rmdir($path);
        }
        clearstatcache(true, $path);
    }
}
