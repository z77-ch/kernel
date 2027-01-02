<?php

namespace Z77\Shared\Seo;

/** The sitemap was not published, for a reason a person can act on; the published one stays. */
final class SitemapRefusedException extends \RuntimeException
{
    /** No `canonicalBaseUrl`: nobody could say what the addresses start with. */
    public const NO_ORIGIN = 1;

    /** More than {@see SitemapXml::MAX_ADDRESSES}. */
    public const TOO_MANY = 2;

    public static function noOrigin(): self
    {
        return new self('No sitemap without canonicalBaseUrl (config/client/systemConfig.inc.php).', self::NO_ORIGIN);
    }

    public static function tooMany(int $count): self
    {
        return new self("A sitemap holds at most " . SitemapXml::MAX_ADDRESSES . " addresses, this one has {$count}.", self::TOO_MANY);
    }
}
