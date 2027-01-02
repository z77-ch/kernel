<?php

namespace Z77\Shared\Seo;

use Z77\Core\DI;
use Z77\Persistence\File\Storage\FileStorage;

/**
 * What a person decided about addresses that no longer exist (SEO-AREA-001 §7): a redirect to an own
 * address, or «404», the address stays gone. Shared by all release doors, so a decision prepared on a
 * staging door acts the moment its release is live.
 *
 * One file keyed by address, as {@see AddressStock} and for the same reason: a bulk decision touches
 * hundreds of rows. An unreadable file throws, it is never started anew; an unreadable row counts as no
 * decision about its address, and {@see AddressCheck} names it.
 *
 * A removed decision leaves no row, so every write also appends one line per address to
 * `logs/seo-decisions-YYYY-MM.jsonl`.
 */
final class AddressDecisions
{
    private const PATH = 'framework/seo/decisions.json';

    /** More steps than this are treated like a loop. */
    private const MAX_STEPS = 5;

    private FileStorage $storage;

    /** @var array<string, mixed>|null as stored, by address; a 404 builds an object of its own row only */
    private ?array $rows = null;

    public function __construct()
    {
        $this->storage = new FileStorage();
    }

    /** @return array<string, AddressDecision> by address */
    public function all(): array
    {
        return array_filter(array_map(AddressDecision::fromRow(...), $this->rows()));
    }

    public function of(string $address): ?AddressDecision
    {
        return AddressDecision::fromRow($this->rows()[$address] ?? null);
    }

    /** @return list<string> the addresses whose row is none */
    public function unreadable(): array
    {
        return array_map(strval(...), array_keys(array_diff_key($this->rows(), $this->all())));
    }

    /**
     * Saves one decision per address, new or changed. The caller has judged address and target
     * ({@see RedirectTargets}). A target that leads back to its address is skipped; that is judged under
     * the lock, over the rows as they stand then: another door may just have decided the opposite.
     *
     * @param array<string, string|null> $targets address => target; null = «404»
     * @return array<string, string|null> what was saved
     */
    public function save(array $targets, string $by): array
    {
        $at    = new \DateTimeImmutable();
        $saved = [];
        $this->write(static function (array $rows) use ($targets, $by, $at, &$saved): array {
            foreach ($targets as $address => $target) {
                if ($target === null || !self::leadsBack($rows, $address, $target)) {
                    $rows[$address]  = (new AddressDecision($target, $by, $at))->toArray();
                    $saved[$address] = $target;
                }
            }

            return $rows;
        });
        foreach ($saved as $address => $target) {
            $this->log($at, $by, $address, $target === null ? 'gone' : 'redirect', $target);
        }

        return $saved;
    }

    /** The address is a 404 nobody decided about again; the daily mail may name it again. */
    public function remove(string $address, string $by): void
    {
        $this->write(static function (array $rows) use ($address): array {
            unset($rows[$address]);

            return $rows;
        });
        (new AddressStock())->forgetMail($address);
        $this->log(new \DateTimeImmutable(), $by, $address, 'removed', null);
    }

    /**
     * Where a redirect really ends: the first target on the way that is alive. A target that was itself
     * redirected is followed, so a visitor never gets two redirects. Null for no decision, «404», a loop,
     * or a way that ends nowhere.
     *
     * @param callable(string): bool $isAlive
     */
    public function finalTarget(string $address, callable $isAlive): ?string
    {
        return self::follow($this->rows(), $address, $isAlive);
    }

    /** True when `$target` is `$address` or is itself redirected to it. */
    private static function leadsBack(array $rows, string $address, string $target): bool
    {
        return $target === $address || self::follow($rows, $target, static fn(string $step): bool => $step === $address) !== null;
    }

    private static function follow(array $rows, string $address, callable $isAlive): ?string
    {
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $address = AddressDecision::fromRow($rows[$address] ?? null)?->target;
            if ($address === null || $isAlive($address)) {
                return $address;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function rows(): array
    {
        return $this->rows ??= $this->storage->load(self::PATH);
    }

    /**
     * Clears the caches: a page that went while it was cached would hide its redirect.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private function write(\Closure $change): void
    {
        $this->storage->withExclusiveLock(self::PATH, fn() => $this->storage->save(self::PATH, $change($this->storage->load(self::PATH))));
        $this->rows = null;
        $caches     = DI::getCacheManager();
        $caches->clearAllApcu();
        $caches->page()->clearAll();
    }

    /** The decision is stored already: a log that cannot be written is reported, not thrown. */
    private function log(\DateTimeImmutable $at, string $by, string $address, string $decision, ?string $target): void
    {
        $dir  = ABS_BASE_PATH . '/logs';
        $line = json_encode(['at' => $at->format(DATE_ATOM), 'by' => $by, 'address' => $address, 'decision' => $decision, 'target' => $target], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ((!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))
            || @file_put_contents($dir . '/seo-decisions-' . $at->format('Y-m') . '.jsonl', $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('AddressDecisions: not logged: ' . $line);
        }
    }
}
