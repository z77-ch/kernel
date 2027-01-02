<?php

namespace Z77\Shared\Seo;

/**
 * Where an address without a page may lead (SEO-AREA-001 §7): an own address that this release lists now
 * AND that its published sitemap holds. The sitemap is what the redirect itself is judged by
 * ({@see AddressRedirect}), so a saved redirect acts at once. Before the first publish there is only what
 * the release lists now.
 */
final class RedirectTargets
{
    /** @param array<string, ListedAddress> $addresses by address */
    private function __construct(private AddressSet $current, private array $addresses)
    {
    }

    /** @throws SitemapSourceException when a source throws */
    public static function fromInstallation(): self
    {
        $current = CurrentAddresses::fromInstallation()->compute();
        $targets = [];
        foreach ((new SitemapStore())->load()?->entries ?? $current->listed as $entry) {
            if (isset($current->listed[$entry->address])) {
                $targets[$entry->address] = $entry;
            }
        }

        return new self($current, $targets);
    }

    /** @return list<ListedAddress> */
    public function all(): array
    {
        return array_values($this->addresses);
    }

    public function has(string $address): bool
    {
        return isset($this->addresses[$address]);
    }

    /**
     * The proposal for `$address`: the nearest page above it (`/fr/projets/maison` → `/fr/projets`), else
     * the start page of its language, else the start page. Never `$address` itself; null when there is none.
     */
    public function proposalFor(string $address): ?string
    {
        $path = $address;
        while ($path !== '/') {
            $path   = substr($path, 0, max(1, (int) strrpos($path, '/')));
            $target = $this->current->listedFor($path);
            if ($target !== null && $target !== $address && $this->has($target)) {
                return $target;
            }
        }

        return null;
    }
}
