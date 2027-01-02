<?php

namespace Z77\Shared\Attributes;

/**
 * Marks an action whose page is no page for a search engine: a thank-you page, a cart, a checkout
 * (SEO-AREA-001, metadata.md). The developer who writes the action knows it, so the mark stands in
 * the code — no switch on a screen, no list of paths. A page behind a login needs no mark: the
 * access rule keeps it out of the sitemap.
 *
 * Two effects from this one place ({@see \Z77\Shared\Seo\PublicPages::isNoIndex()}):
 *
 *   - the page prints `<meta name="robots" content="noindex">` (context key `noIndex`, written by
 *     `AbstractBaseController::html()`, printed by the layout's `head/meta` partial);
 *   - no navigation entry of that action is in the sitemap.
 *
 * ```php
 * #[NoIndex]
 * protected function thanksAction(): HtmlResponse { … }
 * ```
 *
 * On a controller class it holds for every action of that class and of every class that extends it:
 * an area without one page for a search engine marks its base controller (module-member).
 *
 * A method attribute is not inherited by an override of that method: a project that redeclares the
 * action repeats the mark.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class NoIndex
{
}
