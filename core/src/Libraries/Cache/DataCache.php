<?php

namespace Z77\Core\Libraries\Cache;

/**
 * DataCache
 *
 * Two-tier cache for structured data (arrays, scalars).
 *
 * Read order:  local request cache → APCu
 * Write paths: in-memory always; APCu on flush() if marked persistent (cachePersist)
 *
 * Not for HTML output — see PageCache for that. JSON encoding makes raw HTML bloated
 * and unreadable, and APCu's small memory pool would be evicted by even a few pages.
 *
 * The pool prefix is NAMESPACED PER INSTALLATION (hash of ABS_BASE_PATH):
 * APCu is shared across every vhost of a PHP pool, so two z77 installations
 * on the same hosting account would otherwise read each other's entries —
 * observed live 2026-08-06 (cyon: axo3.ch served another project's cached
 * layout/config the moment both ran with debug off). Same reason
 * clearAllApcu() deletes only this pool's keys, never the whole APCu.
 *
 * CROSS-PROCESS INVALIDATION (CACHE-CLI-001): APCu is per process tree. A
 * CLI run (cron, z77-run, installer) has its own pool and cannot reach the
 * FPM pool with apcu_delete(). So every clearAllApcu() also touches a stamp
 * file on disk (var/lib/apcu.stamp), and each process compares that
 * file's mtime with the mtime it stored in ITS pool the last time it
 * synced — a newer file means "somebody else invalidated": wipe and resync.
 * One filemtime() per request. A touch that fails is reported once per
 * process (E_USER_WARNING with the path, CACHE-STAMP-WARN-001): the data
 * write already succeeded, only the other process trees miss it.
 *
 * The stamp lives in the SHARED `var/lib` (ADR-035 amendment 2026-12-12,
 * CACHE-STAMP-SHARED-001): it follows the data, not the code. The pool stays
 * per release (its prefix hashes the release path), but every release writes
 * the same shared `data/` — a write on the staging release, a cron on any
 * release or a rollback onto an old release's warm pool must all invalidate
 * every release's pool. A release-local stamp reached only its own release.
 *
 * NO WRITE-BACK OF A STALE READ (CACHE-FLUSH-001): flush() runs at request end,
 * long after the values were read. A request that read the DMS ACL index while
 * another request revoked a grant (entity write → clearAllApcu()) would store
 * the old index again, and the revoked right would live on for the TTL. So the
 * pool carries a GENERATION (`{pool}::__generation`, a random token) that every
 * clear() replaces FIRST; a request remembers the generation it started with,
 * and flush() writes only while it is unchanged — and takes back what it wrote
 * if the generation changed during the writes. A request that cleared the pool
 * itself (its in-process tiers dropped with it) adopts the new generation.
 *
 * NO READ ACROSS GENERATIONS (CACHE-GEN-ENVELOPE-001): every APCu value is an
 * envelope `['g' => generation, 'v' => value]`, and get() takes a value only
 * when its `g` is the request's generation. A clear() replaces the generation
 * before it deletes the keys, so a request starting in between (or after a
 * stale write that the retraction has not taken back yet) reads the old
 * entries as misses instead of deriving new values from them. A value without
 * an envelope (written before 2026-12-12) is a miss too.
 */
class DataCache
{
    private array $localCache = [];
    private array $toCache = [];
    private int $defaultTTL = 31536000; // 1 year
    private string $poolPrefix;
    private ?string $stampPath = null;
    /** The pool generation this request's reads are based on; null = APCu off. */
    private ?string $generation = null;

    public function __construct(?string $basePath = null)
    {
        $this->poolPrefix = self::poolPrefixFor(
            $basePath ?? (defined('ABS_BASE_PATH') ? ABS_BASE_PATH : '')
        );
        // Before the first read: what this request reads from a source is
        // based on the pool as it stands now.
        $this->generation = $this->currentGeneration();
    }

    /**
     * Installation-scoped pool prefix: first 12 hex chars of md5(basePath).
     * Hashing the FULL path matters — sibling installations share long path
     * prefixes (/home/{account}/public_html/…), so a substring of the path
     * itself would not separate them.
     */
    public static function poolPrefixFor(string $basePath): string
    {
        return 'Z77-apcu-pool-' . substr(md5($basePath), 0, 12);
    }

    /**
     * Builds a stable cache key from a class name and arbitrary components.
     * Each component is rawurlencode()d — lossless, so `a/b` and `a_b` stay two
     * keys, and a `:` becomes `%3A`, so the `::` separator that clear() matches
     * on cannot appear inside a component (CACHE-KEY-ENCODE-001).
     */
    public function generateKey(string $className, array $components = []): string
    {
        $safeComponents = array_map(
            fn($c) => rawurlencode((string) $c),
            $components
        );
        $key = "{$this->poolPrefix}::{$className}";
        if (!empty($safeComponents)) {
            $key .= '::' . implode('::', $safeComponents);
        }
        return $key;
    }

    /**
     * Stores a value in the local request cache.
     * Optionally marks it for persistent write to APCu at flush().
     */
    public function set(
        string $className,
        array $components,
        $value,
        bool $cachePersist = false,
        ?int $ttl = null,
    ): void {
        $key = $this->generateKey($className, $components);
        $this->localCache[$key] = $value;

        if ($cachePersist) {
            $this->toCache[$key] = ['ttl' => $ttl ?? $this->defaultTTL];
        }
    }

    /**
     * Reads a value from local cache, then APCu. Returns null on miss.
     */
    public function get(string $className, array $components)
    {
        $key = $this->generateKey($className, $components);

        // 1. Local request cache
        if (isset($this->localCache[$key])) {
            return $this->localCache[$key];
        }

        // 2. APCu — only an envelope of this request's generation counts
        //    (CACHE-GEN-ENVELOPE-001). An entry of an older generation is one a
        //    clear() has not deleted yet; a value without an envelope is legacy.
        if (self::apcuOn() && $this->generation !== null) {
            $entry = apcu_fetch($key, $success);
            if ($success
                && is_array($entry)
                && array_key_exists('g', $entry)
                && array_key_exists('v', $entry)
                && $entry['g'] === $this->generation
                && $entry['v'] !== false
            ) {
                $this->localCache[$key] = $entry['v'];
                return $entry['v'];
            }
        }

        // 3. Miss
        return null;
    }

    /**
     * Persists every value marked at set() time to APCu.
     * Called once at request shutdown.
     */
    public function flush(): void
    {
        if (!self::apcuOn() || $this->toCache === []) {
            return;
        }
        // Somebody cleared the pool since this request started reading: what it
        // read may be what was just invalidated (a revoked ACL). Write nothing —
        // the next request reads the source again (CACHE-FLUSH-001).
        if (!$this->generationUnchanged()) {
            $this->toCache = [];
            return;
        }
        $written = [];
        foreach ($this->toCache as $key => $entry) {
            if (!isset($this->localCache[$key])) {
                continue;
            }
            apcu_store(
                $key,
                ['g' => $this->generation, 'v' => $this->localCache[$key]],
                $entry['ttl'] ?? $this->defaultTTL
            );
            $written[] = $key;
        }
        // A clear() that ran DURING the writes replaced the generation before it
        // listed the keys: a key written after its listing survived it — take it back.
        if (!$this->generationUnchanged()) {
            foreach ($written as $key) {
                apcu_delete($key);
            }
        }
        $this->toCache = [];
    }

    /**
     * Removes APCu entries owned by this pool. Without a class prefix, every key
     * starting with the pool prefix is deleted.
     */
    public function clear(?string $classPrefix = null): void
    {
        $this->wipe($classPrefix);
    }

    /**
     * clear() — returning the new generation, for the callers that dropped their
     * in-process tiers too and may therefore adopt it. The generation is replaced
     * BEFORE the keys are listed, so a flush() racing this either sees the new
     * generation or wrote a key this listing still finds (CACHE-FLUSH-001).
     */
    private function wipe(?string $classPrefix = null): ?string
    {
        if (!self::apcuOn()) {
            return null;
        }
        $generation = bin2hex(random_bytes(8));
        apcu_store($this->generationKey(), $generation, 0);

        $info = apcu_cache_info();
        if (empty($info['cache_list'])) {
            return $generation;
        }

        $prefix = "{$this->poolPrefix}::";
        if ($classPrefix) {
            $prefix .= "{$classPrefix}::";
        }

        foreach ($info['cache_list'] as $entry) {
            $key = $entry['info'] ?? '';
            if ($key !== $this->generationKey() && str_starts_with($key, $prefix)) {
                apcu_delete($key);
            }
        }
        return $generation;
    }

    private function generationKey(): string
    {
        return "{$this->poolPrefix}::__generation";
    }

    /** The pool's generation now — one is created when the pool has none (fresh, evicted). */
    private function currentGeneration(): ?string
    {
        if (!self::apcuOn()) {
            return null;
        }
        $generation = apcu_fetch($this->generationKey(), $success);
        if (!$success) {
            // apcu_add(): two requests creating it at once agree on the first one.
            apcu_add($this->generationKey(), bin2hex(random_bytes(8)), 0);
            $generation = apcu_fetch($this->generationKey(), $success);
        }
        return $success ? (string) $generation : null;
    }

    private function generationUnchanged(): bool
    {
        $now = apcu_fetch($this->generationKey(), $success);
        return $success && $this->generation !== null && (string) $now === $this->generation;
    }

    /**
     * Registers the cross-process invalidation stamp and syncs against it
     * immediately: a stamp newer than the one this pool remembers means
     * another process (typically a CLI job) invalidated since this pool was
     * filled — wipe it. Called once at boot via CacheManager::setCacheDir().
     */
    public function setStampPath(string $path): void
    {
        $this->stampPath = $path;
        $this->syncWithStamp();
    }

    /**
     * APCu usable in THIS process — loaded AND enabled. `function_exists()` alone is not enough:
     * on the CLI the extension is often loaded with `apc.enable_cli=0` (cyon), where
     * `apcu_cache_info()` warns «No APC info available» and the store/fetch calls do nothing
     * (CACHE-APCU-CLI-001). One answer per process.
     */
    private static function apcuOn(): bool
    {
        static $on = null;
        return $on ??= function_exists('apcu_enabled') && apcu_enabled();
    }

    private function stampKey(): string
    {
        return "{$this->poolPrefix}::__stamp";
    }

    private function stampMtime(): int
    {
        clearstatcache(true, $this->stampPath);
        $mtime = @filemtime($this->stampPath);
        return $mtime === false ? 0 : $mtime;
    }

    private function syncWithStamp(): void
    {
        if ($this->stampPath === null || !self::apcuOn()) {
            return;
        }
        $onDisk = $this->stampMtime();
        $known  = apcu_fetch($this->stampKey(), $success);
        if ($success && (int) $known === $onDisk) {
            return;
        }
        $this->generation = $this->wipe();
        $this->localCache = [];
        $this->toCache    = [];
        apcu_store($this->stampKey(), $onDisk, 0);
    }

    /**
     * Advances the stamp so every OTHER pool wipes on its next sync. Strictly
     * monotonic: filemtime has one-second resolution, so a touch within the
     * same second as the last sync would go unnoticed — hence max(now, old+1).
     * Our own pool is re-marked as in sync (it was just wiped by the caller).
     *
     * Two invalidators may compute the same value (read, compute, touch without
     * a lock). Harmless: each one's data write precedes its stamp read, so a
     * pool that synced to that value after the first touch re-reads data that
     * already holds the second write; an invalidator that read the stamp after
     * the first touch computes a higher value.
     */
    private function touchStamp(): void
    {
        if ($this->stampPath === null) {
            return;
        }
        $next = max(time(), $this->stampMtime() + 1);
        if (!@touch($this->stampPath, $next)) {
            // Must not kill the request — the data write already succeeded. But the
            // other process trees (cron vs web, other releases) keep their pool
            // until the next successful touch: say so, once per process
            // (CACHE-STAMP-WARN-001).
            static $warned = false;
            if (!$warned) {
                $warned = true;
                trigger_error(
                    "DataCache: could not touch the APCu stamp {$this->stampPath} — other process trees "
                    . 'keep their cached data until the next successful invalidation.',
                    E_USER_WARNING
                );
            }
            return;
        }
        if (self::apcuOn()) {
            apcu_store($this->stampKey(), $next, 0);
        }
    }

    /**
     * Full invalidation primitive for THIS INSTALLATION: drops every APCu key
     * of this pool prefix AND the in-process tiers (local read cache +
     * deferred writes). Used at boot in DEBUG mode and on every entity write
     * (FileEntityManager). The local tier MUST be dropped too — otherwise a
     * read-after-write in the SAME request (e.g. granting an ACE and
     * re-rendering effective rights) would return the stale value the local
     * cache still holds, since it is read before APCu.
     *
     * Deliberately NOT apcu_clear_cache(): APCu is shared across the PHP
     * pool, a full wipe would evict every co-hosted installation's cache on
     * each entity write / debug boot (the pre-2026-08-06 behaviour).
     */
    public function clearAllApcu(): void
    {
        // Our in-process tiers go too, so what this request reads from now on is
        // based on the new generation — it may write it back.
        $this->generation = $this->wipe();
        $this->localCache = [];
        $this->toCache    = [];
        $this->touchStamp();
    }
}
