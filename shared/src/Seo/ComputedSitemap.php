<?php

namespace Z77\Shared\Seo;

use Z77\Persistence\File\Storage\FileStorage;

/**
 * What `/sitemap.xml` answers while this release has published nothing: the set computed on request and
 * kept for {@see TTL} seconds in `var/cache/seo/computed-sitemap.json`, the failure as well. A guest can
 * ask as often as he likes and it is computed once in that time, with APCu or without. It belongs to the
 * release, counts nowhere as published and is never offered as such.
 *
 * Not held back: requests that arrive while the first one still computes compute too.
 */
final class ComputedSitemap
{
    private const PATH = 'seo/computed-sitemap.json';
    private const TTL  = 300;

    private FileStorage $storage;

    public function __construct()
    {
        $this->storage = new FileStorage('var/cache');
    }

    /**
     * @param \Closure(): list<ListedAddress> $compute
     * @return list<ListedAddress>
     * @throws SitemapUnavailableException a source threw, or there are too many addresses for one sitemap
     */
    public function entries(\Closure $compute): array
    {
        try {
            $kept = $this->storage->load(self::PATH);
            $left = ($kept['at'] ?? 0) + self::TTL - time();
            if ($left > 0 && $left <= self::TTL) {
                $entries = $kept['entries'] === null ? null : array_map(ListedAddress::fromArray(...), $kept['entries']);
            } else {
                $left = 0;
            }
        } catch (\Throwable) {
            $left = 0;
        }
        if ($left === 0) {
            $entries = $this->compute($compute);
            $left    = self::TTL;
        }

        return $entries ?? throw new SitemapUnavailableException($left);
    }

    /** @return list<ListedAddress>|null */
    private function compute(\Closure $compute): ?array
    {
        try {
            $entries = $compute();
        } catch (SitemapSourceException|SitemapRefusedException $e) {
            error_log('ComputedSitemap: no sitemap for ' . self::TTL . ' seconds: ' . $e->getMessage());
            $entries = null;
        }
        try {
            $this->storage->save(self::PATH, [
                'at'      => time(),
                'entries' => $entries === null ? null : array_map(static fn(ListedAddress $entry): array => $entry->toArray(), $entries),
            ]);
        } catch (\RuntimeException $e) {
            // The answer stands; only the next request computes again.
            error_log('ComputedSitemap: not kept: ' . $e->getMessage());
        }

        return $entries;
    }
}
