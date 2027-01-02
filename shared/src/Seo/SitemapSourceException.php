<?php

namespace Z77\Shared\Seo;

/** A {@see SitemapSource} failed while it was asked; names it, so a screen can too. */
final class SitemapSourceException extends \RuntimeException
{
    public function __construct(public readonly string $label, \Throwable $previous)
    {
        parent::__construct("❌ Sitemap source «{$label}» failed: {$previous->getMessage()}", 0, $previous);
    }
}
