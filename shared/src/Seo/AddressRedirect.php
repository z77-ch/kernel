<?php

namespace Z77\Shared\Seo;

/**
 * The redirect of a decided address (SEO-AREA-001 §7.2), asked only for a request that found no page: a
 * living page always wins. The target counts only while the sitemap of the release that answers holds it.
 * Whatever the two files hold, only an own address in its one spelling ({@see AddressPath}) leaves here:
 * the answer's `Location` header is built from it.
 */
final class AddressRedirect
{
    private function __construct() {}

    /**
     * Where `$requestUri` (path and query as the browser sent them) leads, its query carried over; null =
     * no redirect, the 404 stands. Read from the file on every call: a 404 without a decision costs one
     * read, the sitemap is loaded only behind a decision. An address never leads to itself: an old sitemap may
     * still hold it.
     */
    public static function targetOf(string $requestUri): ?string
    {
        $length  = strcspn($requestUri, '?');
        $address = AddressPath::normalize(substr($requestUri, 0, $length));
        if ($address === null) {
            return null;
        }
        $decisions = new AddressDecisions();
        if ($decisions->of($address)?->target === null) {
            return null;
        }
        try {
            $served = array_fill_keys(array_column((new SitemapPublisher())->served(), 'address'), true);
        } catch (SitemapUnavailableException) {
            return null;
        }
        $target = $decisions->finalTarget($address, static fn(string $path): bool => isset($served[$path]));

        return $target === null || $target === $address || AddressPath::normalize($target) !== $target ? null : $target . substr($requestUri, $length);
    }
}
