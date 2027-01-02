<?php

namespace Z77\Shared\Seo;

/**
 * The check (SEO-AREA-001 §6): looks every address of the stock up in the set this release's code
 * computes now. No request is made and the router is not asked: whether a detail page exists is decided
 * inside its action, and its source says so. A page that answers although no source names it can be
 * called missing by mistake; its redirect would never apply, because a living page always wins.
 *
 * An unreadable decision is written to the log here, once per check, and not by every 404.
 *
 * Runs after every publish and every import, by «Prüfen» and in the daily job.
 */
final class AddressCheck
{
    /**
     * @param string          $by       who, kept in the result
     * @param AddressSet|null $current  the set when the caller has just computed it
     * @param bool            $heldBack {@see CheckResult::$heldBack}
     * @throws SitemapSourceException the last result stays
     */
    public function run(string $by, ?AddressSet $current = null, bool $heldBack = false): CheckResult
    {
        $current ??= CurrentAddresses::fromInstallation()->compute();
        $stock     = [];
        foreach ((new AddressStock())->all() as $known) {
            $stock[$known->address] = $current->find($known->address);
        }
        ksort($stock, SORT_STRING);
        $decisions = new AddressDecisions();
        foreach ($decisions->unreadable() as $address) {
            error_log("AddressCheck: unreadable decision about «{$address}», treated as none");
        }
        $targets = array_filter(array_unique(array_column($decisions->all(), 'target')));
        $result  = new CheckResult(
            new \DateTimeImmutable(),
            $by,
            $stock,
            array_values(array_filter($targets, static fn(string $target): bool => !isset($current->listed[$target]))),
            count($current->listed),
            $heldBack,
        );
        (new CheckStore())->save($result);

        return $result;
    }
}
