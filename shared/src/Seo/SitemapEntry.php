<?php

namespace Z77\Shared\Seo;

/** One detail page a {@see SitemapSource} names. */
final class SitemapEntry
{
    /**
     * @param string             $path         default-language path as the page prints its canonical: alias plus
     *                                         slugs, `/projekte/haus-am-see`. The kernel localises the alias part.
     * @param list<string>|null  $languages    languages the page exists in; null = every language of its view area
     * @param \DateTimeImmutable|null $lastModified only when the source KNOWS it (a stored change date), never «now»
     * @param bool               $listed       false = the page answers, but is not relevant (a sold item kept online)
     */
    public function __construct(
        public readonly string $path,
        public readonly ?array $languages = null,
        public readonly ?\DateTimeImmutable $lastModified = null,
        public readonly bool $listed = true,
    ) {
    }
}
