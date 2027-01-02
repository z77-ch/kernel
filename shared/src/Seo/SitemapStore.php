<?php

namespace Z77\Shared\Seo;

use Z77\Persistence\File\Storage\FileStorage;

/**
 * The published sitemap of THIS release, `var/state/seo/sitemap.json` (SEO-AREA-001, the door rule
 * B7): it was computed by this release's code, so it is never shared with another release door, and
 * it is not in the backup — one click rebuilds it.
 */
final class SitemapStore
{
    private const PATH = 'seo/sitemap.json';

    private FileStorage $storage;

    public function __construct()
    {
        $this->storage = new FileStorage('var/state');
    }

    /** Null when this release has published none. An unreadable file is none too, and is logged. */
    public function load(): ?SitemapSnapshot
    {
        try {
            $data = $this->storage->load(self::PATH);

            return $data === [] ? null : new SitemapSnapshot(
                new \DateTimeImmutable($data['published_at']),
                $data['published_by'],
                array_map(ListedAddress::fromArray(...), $data['entries']),
            );
        } catch (\Throwable $e) {
            error_log('SitemapStore: the published sitemap is unreadable, treated as none: ' . $e->getMessage());

            return null;
        }
    }

    public function save(SitemapSnapshot $snapshot): void
    {
        $this->storage->save(self::PATH, [
            'published_at' => $snapshot->publishedAt->format(DATE_ATOM),
            'published_by' => $snapshot->publishedBy,
            'entries'      => array_map(static fn(ListedAddress $entry): array => $entry->toArray(), $snapshot->entries),
        ]);
    }
}
