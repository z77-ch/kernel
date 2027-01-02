<?php

namespace Z77\Shared\Seo;

use Z77\Core\Http\Response\ResponseInterface;

/**
 * The sitemap as `application/xml`: the ONE named exception of
 * {@see \Z77\Core\Http\Response\DeliveryPolicy}, which makes every inline XML plain text because an
 * uploaded one may carry script (security.md, DMS-ACTIVE-001). It cannot be used for anything else:
 * it takes addresses, never a string, and writes the document itself ({@see SitemapXml}, which
 * escapes). Everything else stays as strict: nosniff and the sandbox.
 *
 * Without entries ({@see unavailable()}) it answers 503 with `Retry-After`: a crawler then keeps what it
 * knows and comes back. An empty sitemap or a 404 would say the pages are gone, a 500 that the site is broken.
 */
final class SitemapResponse implements ResponseInterface
{
    /** @param iterable<ListedAddress> $entries */
    public function __construct(
        private iterable $entries,
        private string $origin,
        private string $defaultLanguage,
        private int $retryAfter = 0,
    ) {
    }

    /** @param int $retryAfter seconds */
    public static function unavailable(int $retryAfter): self
    {
        return new self([], '', '', $retryAfter);
    }

    public function send(): void
    {
        if ($this->retryAfter > 0) {
            http_response_code(503);
            header('Retry-After: ' . $this->retryAfter);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            echo "The sitemap is not available at the moment.\n";
            return;
        }
        $xml = SitemapXml::of($this->entries, $this->origin, $this->defaultLanguage);
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: inline; filename="sitemap.xml"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        header('Content-Length: ' . strlen($xml));
        header('Cache-Control: private, no-cache');
        echo $xml;
    }
}
