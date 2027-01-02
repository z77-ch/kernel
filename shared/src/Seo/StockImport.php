<?php

namespace Z77\Shared\Seo;

use Z77\Shared\Site\LiveDoor;

/**
 * Reads an uploaded `sitemap.xml` into addresses for the stock (SEO-AREA-001 §5.1). Nothing is
 * fetched: no URL in the file is opened, a sitemap index is refused, each file is uploaded.
 *
 * The file is a stranger's: it is read as a stream (no tree in memory), a DOCTYPE ends the reading
 * before any entity could be used, the network is off, size and count are bounded. Only `<loc>` of a
 * `<url>` is read, not the `<loc>` of an image extension.
 */
final class StockImport
{
    public const MAX_BYTES     = 2 * 1024 * 1024;
    public const MAX_ADDRESSES = 20000;

    public const FOREIGN = 'foreign';
    public const QUERY   = 'query';
    public const INVALID = 'invalid';

    /** How much of a refused line is kept. */
    private const SHOWN = 300;

    /**
     * @param list<string>                                  $addresses the own addresses of the file, each once
     * @param list<array{address: string, reason: string}>  $refused   as written, with {@see FOREIGN} | {@see QUERY} | {@see INVALID}
     */
    private function __construct(
        public readonly array $addresses,
        public readonly array $refused,
    ) {
    }

    /** @throws StockImportException the file as a whole cannot be used */
    public static function read(string $xml, LiveDoor $door): self
    {
        if ($door->canonicalHost() === '') {
            throw new StockImportException(StockImportException::NO_ORIGIN);
        }
        if (strlen($xml) > self::MAX_BYTES) {
            throw new StockImportException(StockImportException::TOO_LARGE);
        }
        $addresses = [];
        $refused   = [];
        foreach (self::locations($xml) as $location) {
            [$address, $reason] = self::judge($location, $door);
            if ($address !== null) {
                $addresses[$address] = true;
            } else {
                $refused[] = ['address' => mb_strimwidth(mb_scrub($location), 0, self::SHOWN, '…'), 'reason' => $reason];
            }
        }

        return new self(array_keys($addresses), $refused);
    }

    /** @return list<string> the text of every `<url><loc>` */
    private static function locations(string $xml): array
    {
        $errors = libxml_use_internal_errors(true);
        $reader = new \XMLReader();
        try {
            if ($xml === '' || !$reader->XML($xml, null, LIBXML_NONET)) {
                throw new StockImportException(StockImportException::NO_SITEMAP);
            }
            $namespace = null;
            $parent    = '';
            $found     = [];
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    throw new StockImportException(StockImportException::DOCTYPE);
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->depth === 0) {
                    if ($reader->localName !== 'urlset') {
                        throw new StockImportException($reader->localName === 'sitemapindex' ? StockImportException::INDEX : StockImportException::NO_SITEMAP);
                    }
                    $namespace = $reader->namespaceURI;
                } elseif ($reader->depth === 1) {
                    $parent = $reader->localName;
                } elseif ($reader->depth === 2 && $parent === 'url' && $reader->localName === 'loc' && $reader->namespaceURI === $namespace) {
                    if (count($found) >= self::MAX_ADDRESSES) {
                        throw new StockImportException(StockImportException::TOO_MANY);
                    }
                    $found[] = trim($reader->readString());
                }
            }
            if (libxml_get_last_error() !== false) {
                throw new StockImportException(StockImportException::NO_SITEMAP);   // broken off half way: not half an import
            }
            if ($found === []) {
                throw new StockImportException(StockImportException::EMPTY);
            }

            return $found;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    /** @return array{0: ?string, 1: string} the address, or null and the reason */
    private static function judge(string $location, LiveDoor $door): array
    {
        // parse_url() would silently replace a control character.
        $parts = preg_match('/[\x00-\x20\x7f]/', $location) === 1 ? false : parse_url($location);
        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['fragment'])) {
            return [null, self::INVALID];
        }
        if (isset($parts['user']) || !$door->isCanonicalHost(($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''))) {
            return [null, self::FOREIGN];
        }
        if (str_contains($location, '?')) {
            return [null, self::QUERY];
        }
        $address = AddressPath::normalize($parts['path'] ?? '/');

        return [$address, $address === null ? self::INVALID : ''];
    }
}
