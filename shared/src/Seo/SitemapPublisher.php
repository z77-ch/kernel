<?php

namespace Z77\Shared\Seo;

use Z77\Shared\Site\LiveDoor;

/**
 * Publishes the sitemap of this release and says what `/sitemap.xml` answers (SEO-AREA-001 §4). The
 * ONE way to publish: the button calls it in the request, a job may call it too.
 */
final class SitemapPublisher
{
    public function __construct(private SitemapStore $store = new SitemapStore())
    {
    }

    /**
     * Computes the current set and freezes it as this release's sitemap. On the live door its addresses
     * enter the stock first: nothing is public that the stock does not know. The check follows in the
     * same call, over the same set.
     *
     * @param string          $by      who, as the screen names him
     * @param AddressSet|null $current the set when the caller has just computed it
     * @throws SitemapRefusedException nothing was written, the published sitemap stays
     * @throws SitemapSourceException  likewise
     */
    public function publish(string $by, ?AddressSet $current = null): SitemapSnapshot
    {
        if (CANONICAL_BASE_URL === '') {
            throw SitemapRefusedException::noOrigin();
        }
        $current ??= CurrentAddresses::fromInstallation()->compute();
        $snapshot  = new SitemapSnapshot(new \DateTimeImmutable(), $by, $this->entriesOf($current));
        if (LiveDoor::current()->isLive()) {
            (new AddressStock())->published($snapshot->entries, $snapshot->publishedAt);
        }
        $this->store->save($snapshot);
        (new AddressCheck())->run($by, $current);

        return $snapshot;
    }

    /**
     * What `/sitemap.xml` shows: the published sitemap, or — while this release has none — the
     * current set, kept for a few minutes ({@see ComputedSitemap}). Publishes nothing and touches no
     * stock, so a deploy never leaves the site without a sitemap and a GET changes nothing shared.
     *
     * @return list<ListedAddress>
     * @throws SitemapUnavailableException none published, and the current set cannot be computed
     */
    public function served(): array
    {
        $snapshot = $this->store->load();
        if ($snapshot !== null) {
            return $snapshot->entries;
        }

        return (new ComputedSitemap())->entries(fn(): array => $this->entriesOf(CurrentAddresses::fromInstallation()->compute()));
    }

    /** @return list<ListedAddress> */
    private function entriesOf(AddressSet $current): array
    {
        $entries = array_values($current->listed);
        if (count($entries) > SitemapXml::MAX_ADDRESSES) {
            throw SitemapRefusedException::tooMany(count($entries));
        }

        return $entries;
    }
}
