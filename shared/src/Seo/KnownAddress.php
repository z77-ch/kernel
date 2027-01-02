<?php

namespace Z77\Shared\Seo;

/** One address of the stock ({@see AddressStock}): it was public once, in a sitemap of this site or of the one before. */
final class KnownAddress
{
    public const SITEMAP = 'sitemap';
    public const IMPORT  = 'import';

    /**
     * @param string                  $origin     how it came in first: {@see SITEMAP} | {@see IMPORT}
     * @param \DateTimeImmutable|null $lastListed the last live publish that held it; null = never
     * @param bool                    $isMailed   the administrator was told that it needs a decision
     */
    public function __construct(
        public readonly string $address,
        public readonly string $origin,
        public readonly \DateTimeImmutable $firstSeen,
        public readonly ?\DateTimeImmutable $lastListed,
        public readonly bool $isMailed = false,
    ) {
    }
}
