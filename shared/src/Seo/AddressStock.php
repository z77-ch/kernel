<?php

namespace Z77\Shared\Seo;

use Z77\Persistence\File\Storage\FileStorage;

/**
 * Every address this site ever published or that was imported (SEO-AREA-001 §5). It only grows: there
 * is no delete, no clean-up, no «older than». Shared by all release doors (`data/`), because it must
 * outlive every release.
 *
 * Who adds: a publish on the LIVE door ({@see SitemapPublisher}) and an import on any door
 * ({@see StockImport}). What a staging door builds was never public and stays out.
 *
 * ⚠️ One file, keyed by address, and no file entity: a collection save searches every row for every
 * row (quadratic: 5000 rows 0.6 s, 20 000 about ten seconds), here each publish touches them all. A row
 * keeps keys this class does not know. An unreadable file throws, it is never started anew.
 */
final class AddressStock
{
    private const PATH = 'framework/seo/addresses.json';

    private FileStorage $storage;

    public function __construct()
    {
        $this->storage = new FileStorage();
    }

    /** @return list<KnownAddress> */
    public function all(): array
    {
        $known = [];
        foreach ($this->storage->load(self::PATH) as $address => $row) {
            $known[] = new KnownAddress(
                $address,
                $row['origin'],
                new \DateTimeImmutable($row['first_seen']),
                $row['last_listed'] === null ? null : new \DateTimeImmutable($row['last_listed']),
                isset($row['mailed_at']),
            );
        }

        return $known;
    }

    /**
     * The live site has published these addresses.
     *
     * @param iterable<ListedAddress> $entries
     */
    public function published(iterable $entries, \DateTimeImmutable $at): void
    {
        $addresses = [];
        foreach ($entries as $entry) {
            $addresses[] = $entry->address;
        }
        $this->write($addresses, KnownAddress::SITEMAP, $at, $at);
    }

    /**
     * @param list<string> $addresses normalised ({@see AddressPath})
     * @return int how many were new
     */
    public function import(array $addresses, \DateTimeImmutable $at): int
    {
        return $this->write($addresses, KnownAddress::IMPORT, $at, null);
    }

    /**
     * The mail of the daily job named these; every other address may be named again. Shared by all
     * doors like the rest of the row, so a release switch does not repeat yesterday's mail.
     *
     * @param list<string> $open every address that needs a decision now and was mailed, today or before
     */
    public function mailed(array $open, \DateTimeImmutable $at): void
    {
        $this->storage->withExclusiveLock(self::PATH, function () use ($open, $at): void {
            $rows = $before = $this->storage->load(self::PATH);
            $open = array_flip($open);
            foreach ($rows as $address => $row) {
                if (!isset($open[$address])) {
                    unset($rows[$address]['mailed_at']);
                } elseif (!isset($row['mailed_at'])) {
                    $rows[$address]['mailed_at'] = $at->format(DATE_ATOM);
                }
            }
            if ($rows !== $before) {
                $this->storage->save(self::PATH, $rows);
            }
        });
    }

    /** The next mail may name `$address` again: its decision was taken back. */
    public function forgetMail(string $address): void
    {
        $this->storage->withExclusiveLock(self::PATH, function () use ($address): void {
            $rows = $this->storage->load(self::PATH);
            if (isset($rows[$address]['mailed_at'])) {
                unset($rows[$address]['mailed_at']);
                $this->storage->save(self::PATH, $rows);
            }
        });
    }

    /** @param list<string> $addresses */
    private function write(array $addresses, string $origin, \DateTimeImmutable $at, ?\DateTimeImmutable $listed): int
    {
        return $this->storage->withExclusiveLock(self::PATH, function () use ($addresses, $origin, $at, $listed): int {
            $rows   = $this->storage->load(self::PATH);
            $before = count($rows);
            foreach ($addresses as $address) {
                $rows[$address] ??= ['origin' => $origin, 'first_seen' => $at->format(DATE_ATOM), 'last_listed' => null];
                if ($listed !== null) {
                    $rows[$address]['last_listed'] = $listed->format(DATE_ATOM);
                }
            }
            $new = count($rows) - $before;
            if ($new > 0 || ($listed !== null && $addresses !== [])) {
                $this->storage->save(self::PATH, $rows);
            }

            return $new;
        });
    }
}
