<?php

namespace Z77\Shared\Seo;

/** What {@see CurrentAddresses} computed: the addresses this release's code knows, at this moment. */
final class AddressSet
{
    /**
     * @param array<string, ListedAddress> $listed   address => entry, sorted by address: the sitemap
     * @param array<string, true>          $unlisted addresses that answer but are not relevant: switched off,
     *                                               `#[NoIndex]`, `listed: false`, no public view area
     * @param array<string, int>           $invalid  source label => number of addresses dropped as invalid
     * @param array<string, string>        $spellings another address that reaches the same page => its address in
     *                                               `$listed` or `$unlisted`: `/` of the start page, a second alias,
     *                                               the technical path, the default language with its prefix
     */
    public function __construct(
        public readonly array $listed,
        public readonly array $unlisted,
        public readonly array $invalid,
        public readonly array $spellings = [],
    ) {
    }

    /** The listed address that reaches the same page, or null. */
    public function listedFor(string $address): ?string
    {
        $address = isset($this->listed[$address]) ? $address : ($this->spellings[$address] ?? $address);

        return isset($this->listed[$address]) ? $address : null;
    }

    /** @return string {@see CheckResult::LISTED} | SERVED | MISSING */
    public function find(string $address): string
    {
        return match (true) {
            isset($this->unlisted[$address])                                       => CheckResult::SERVED,
            $this->listedFor($address) !== null                                    => CheckResult::LISTED,
            isset($this->spellings[$address])                                      => CheckResult::SERVED,
            default                                                                => CheckResult::MISSING,
        };
    }
}
