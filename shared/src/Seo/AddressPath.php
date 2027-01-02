<?php

namespace Z77\Shared\Seo;

use Z77\Shared\Security\LocalPath;

/**
 * An address of this site (SEO-AREA-001 rule B2): the path as a visitor types it, language prefix
 * included, without host, query and trailing slash — `/`, `/leistungen`, `/fr/projets/maison`.
 *
 * {@see normalize()} gives every address ONE spelling, so the sitemap, the stock, an import and a
 * redirect compare strings: empty segments go, every segment is percent-encoded the way the router
 * encodes it, `/über-uns` and `/%c3%bcber-uns` are the same address.
 */
final class AddressPath
{
    private const MAX_LENGTH = 2000;

    private function __construct() {}

    /**
     * The one spelling of `$path`, or null when it is no address of this site: a URL with a host, a
     * query or a fragment, a raw space or markup, a segment the router would refuse (an encoded
     * slash, backslash or control character, `.` and `..`, text that is no UTF-8), or too long.
     */
    public static function normalize(string $path): ?string
    {
        if (strlen($path) > self::MAX_LENGTH || !LocalPath::isLocal($path) || strpbrk($path, '?#') !== false) {
            return null;
        }

        $segments = [];
        foreach (explode('/', $path) as $raw) {
            if ($raw === '') {
                continue;
            }
            $segment = rawurldecode($raw);
            if ($segment === '.' || $segment === '..' || preg_match('~^[^/\\\\\p{Cc}]+$~uD', $segment) !== 1) {
                return null;
            }
            $segments[] = rawurlencode($segment);
        }
        $address = '/' . implode('/', $segments);

        return strlen($address) > self::MAX_LENGTH ? null : $address;
    }

    /** Names a normalised address in a query string: fifty long addresses would not fit in one. */
    public static function key(string $address): string
    {
        return substr(hash('sha256', $address), 0, 16);
    }

    /** A normalised address as a person reads it: `/über-uns`. For a screen, never for a link. */
    public static function display(string $address): string
    {
        return rawurldecode($address);
    }
}
