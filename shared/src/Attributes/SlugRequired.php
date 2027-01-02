<?php

namespace Z77\Shared\Attributes;

/**
 * Marks an action that answers only WITH a content slug: `/referenz/haus` is a page, the bare `/referenz`
 * is a 404 (SEO-AREA-001, metadata.md). Only the developer of the action knows it: the alias flag
 * `accepts_slugs` also stands on actions that answer without one.
 *
 * One effect ({@see \Z77\Shared\Seo\PublicPages::isSlugRequired()}): the bare address of its navigation entry
 * counts as an address the site does not have. It is not in the sitemap, no redirect target, and a publish
 * does not add it to the stock. The pages below it reach the sitemap through a
 * {@see \Z77\Shared\Seo\SitemapSource}. Nothing is printed in the head: unlike {@see NoIndex}, which would
 * set every page of the action to `noindex`.
 *
 * It enforces nothing: the action itself answers the 404.
 *
 * ```php
 * #[SlugRequired]
 * protected function detailAction(): HtmlResponse { … }
 * ```
 *
 * Not inherited by an override of the method: a project that redeclares the action repeats the mark.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class SlugRequired
{
}
