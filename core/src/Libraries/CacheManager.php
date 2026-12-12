<?php

namespace Z77\Core\Libraries;

use Z77\Core\Libraries\Cache\DataCache,
    Z77\Core\Libraries\Cache\GeneratedPhpCache,
    Z77\Core\Libraries\Cache\PageCache
;

/**
 * CacheManager
 *
 * Facade over the framework's cache pools. Holds one pool per use case and
 * delegates lifecycle calls (cache directory setup, deferred writes) to
 * whichever pool needs them.
 *
 * Pools:
 *   - data() — two-tier (local → APCu) for structured data
 *   - page() — file-only with per-entry TTL for fully rendered HTML
 *   - generatedPhp() — directories of compiled PHP files that are include()d
 *     (Doctrine metadata/query cache); cleared with OPcache invalidation
 *
 * Add new pools here when a new use case has different storage requirements
 * (e.g. binary asset cache, distributed shared cache). Do not extend the
 * existing pools beyond their charter.
 */
class CacheManager
{
    /** File name of the cross-process APCu stamp inside the shared `var/lib` (CACHE-STAMP-SHARED-001). */
    private const APCU_STAMP_FILE = 'apcu.stamp';

    private DataCache $data;
    private PageCache $page;
    private GeneratedPhpCache $generatedPhp;
    private string $absCacheDir = '';

    public function __construct()
    {
        $this->data         = new DataCache();
        $this->page         = new PageCache();
        $this->generatedPhp = new GeneratedPhpCache();
    }

    public function data(): DataCache
    {
        return $this->data;
    }

    public function page(): PageCache
    {
        return $this->page;
    }

    public function generatedPhp(): GeneratedPhpCache
    {
        return $this->generatedPhp;
    }

    /**
     * Configures the cache directory once at boot and ensures it exists. Pools
     * receive the path and create their own subdirectories on demand.
     *
     * Takes an ABSOLUTE path — the caller (Bootstrap) owns the decision where the
     * cache lives, and since ADR-035 that decision is fixed to `ABS_VAR_PATH/cache`
     * rather than read from config. A relative path is rejected instead of being
     * silently anchored: an installation that still passes the pre-ADR-035
     * `lib/cache` must fail loudly, not resume caching into the shared store.
     *
     * The APCu stamp is NOT in the cache directory: it goes to the shared
     * `var/lib` next to it (`var/lib/apcu.stamp`, ADR-035 amendment 2026-12-12,
     * CACHE-STAMP-SHARED-001) — the stamp follows the data, which every
     * release shares, not the code. `var/lib` is a link to `shared/var/lib`
     * in the release layout (made by deploy.php); elsewhere it is created
     * here. A directory that cannot be created (a dangling link) is left to
     * DataCache, which reports the failed touch.
     */
    public function setCacheDir(string $absCacheDir): void
    {
        if ($this->absCacheDir) {
            throw new \RuntimeException('CacheManager: cache directory must only be set during bootstrap.');
        }

        $absCacheDir = rtrim(str_replace('\\', '/', $absCacheDir), '/');
        if (!str_starts_with($absCacheDir, '/') && !preg_match('~^[A-Za-z]:/~', $absCacheDir)) {
            throw new \RuntimeException(
                "CacheManager: setCacheDir() requires an absolute path, got '{$absCacheDir}'."
            );
        }

        if (!is_dir($absCacheDir) && !mkdir($absCacheDir, 0755, true) && !is_dir($absCacheDir)) {
            throw new \RuntimeException("CacheManager: could not create cache directory {$absCacheDir}");
        }

        $this->absCacheDir = $absCacheDir;
        $this->page->setCacheDir($absCacheDir);
        $this->generatedPhp->setCacheDir($absCacheDir);
        $stampDir = dirname($absCacheDir) . '/lib';
        if (!is_dir($stampDir)) {
            @mkdir($stampDir, 0755, true);
        }
        $this->data->setStampPath($stampDir . '/' . self::APCU_STAMP_FILE);
    }

    /**
     * Persists deferred writes from pools that buffer them.
     * Called once at request shutdown by the Dispatcher.
     */
    public function flush(): void
    {
        $this->data->flush();
        // PageCache writes synchronously — no flush needed.
    }

    /**
     * Wipes this installation's APCu pool (in-process tiers included) and
     * advances the cross-process stamp so CLI and FPM pools invalidate each
     * other. Used at boot in DEBUG mode and on every invalidatesCache entity
     * write. Does not touch file caches.
     */
    public function clearAllApcu(): void
    {
        $this->data->clearAllApcu();
    }
}
