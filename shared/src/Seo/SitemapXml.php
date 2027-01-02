<?php

namespace Z77\Shared\Seo;

/**
 * Writes a sitemap as XML (sitemaps.org 0.9). Every address is absolute with the configured origin,
 * whatever host asked. A page in more than one language names every language version plus
 * `x-default`, the set the page prints in its head. No `changefreq`, no `priority`: search engines
 * ignore them, and there is nothing honest to write.
 */
final class SitemapXml
{
    /** The protocol's limit for one file. */
    public const MAX_ADDRESSES = 50000;

    /**
     * @param iterable<ListedAddress> $entries
     * @param string $origin          `https://example.ch`, no trailing slash
     * @param string $defaultLanguage the language `x-default` points at
     */
    public static function of(iterable $entries, string $origin, string $defaultLanguage): string
    {
        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('urlset');
        $xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
        foreach ($entries as $entry) {
            $xml->startElement('url');
            $xml->writeElement('loc', $origin . $entry->address);
            if ($entry->lastModified !== null) {
                $xml->writeElement('lastmod', $entry->lastModified->format(DATE_ATOM));
            }
            if (count($entry->alternates) > 1) {
                $links = $entry->alternates;
                if (isset($links[$defaultLanguage])) {
                    $links['x-default'] = $links[$defaultLanguage];
                }
                foreach ($links as $language => $address) {
                    $xml->startElement('xhtml:link');
                    $xml->writeAttribute('rel', 'alternate');
                    $xml->writeAttribute('hreflang', (string) $language);
                    $xml->writeAttribute('href', $origin . $address);
                    $xml->endElement();
                }
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }
}
