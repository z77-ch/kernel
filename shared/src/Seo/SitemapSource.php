<?php

namespace Z77\Shared\Seo;

/**
 * Names the pages that have no navigation entry: the detail pages of a controller (projects, news,
 * shop items). Only their module knows them, and the kernel never crawls — a page no source names is
 * missing from the sitemap. Registered as described in {@see SitemapSources}.
 */
interface SitemapSource
{
    /** The word for these pages on the backend screens, German, short: `Projekte`. */
    public function label(): string;

    /**
     * The detail pages that exist now. Answered from an index query, not by loading every record:
     * the backend asks inside a request. An exception fails the build and leaves the published
     * sitemap as it was — never return a partial list instead.
     *
     * @return iterable<SitemapEntry>
     */
    public function entries(): iterable;
}
