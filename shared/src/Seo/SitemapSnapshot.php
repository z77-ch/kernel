<?php

namespace Z77\Shared\Seo;

/** A published sitemap: frozen until the next publish of the same release. */
final class SitemapSnapshot
{
    /** @param list<ListedAddress> $entries sorted by address */
    public function __construct(
        public readonly \DateTimeImmutable $publishedAt,
        public readonly string $publishedBy,
        public readonly array $entries,
    ) {
    }
}
