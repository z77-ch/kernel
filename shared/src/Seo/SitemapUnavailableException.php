<?php

namespace Z77\Shared\Seo;

/** This release has published no sitemap and cannot compute one now; the cause is in the log. */
final class SitemapUnavailableException extends \RuntimeException
{
    /** @param int $retryAfter seconds until it is computed again */
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('No sitemap: none published, and the current set cannot be computed.');
    }
}
