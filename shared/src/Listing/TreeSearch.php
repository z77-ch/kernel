<?php

namespace Z77\Shared\Listing;

/**
 * A hierarchy that searches like a list (backend-screen.md §4, table rule, the addendum «hierarchies
 * search like a list», owner 2026-12-09 — first user the chart of accounts; contact groups, product
 * groups, the navigation and the tax codes follow): which nodes of a tree a filter and a column
 * search leave, which groups open to show the hits, and how many hits stand under each node.
 * Pure and generic (Rule 9) — it knows ids and parents, not accounts; the caller decides what
 * passes its filter and what a search value hits, the server renders the result (Rule 7: the
 * script never filters).
 *
 *   - KEPT: what passes the list's filter (the active state). Without a search every kept node is
 *     shown, with its ancestors as its path (an inactive group above an active account still
 *     shows where the account stands).
 *   - HIT: what the search finds. A hit GROUP brings its subtree along (searching «Flüssige
 *     Mittel» shows the group with its accounts); only kept nodes count. Shown: the hits, their
 *     ancestors (the path) — nothing else; the ancestors of a hit OPEN, so the hit is in view.
 *   - COUNTABLE: what a count counts (the accounts, not the groups) — `count($id)` is the number
 *     of countable shown nodes BELOW $id («· 3 Konten», «· 1 Treffer»), `total()` over the tree.
 *   - OPENED and REVEAL (opt-in, owner 2026-12-09 — «Schliessen bringt dich genau dorthin zurück,
 *     wo du warst», after a save too): the groups the user had open before a reload (the page sends
 *     them back, `data-fetch-region-keep`, fetch.md) open again as they were; the ancestors of the
 *     REVEAL node open, so the row just saved (a new account, a moved group) is in view. Neither
 *     shows a node the filter or the search hides.
 *
 * The input is the tree as `id → parent id` (null = a root), in tree order; a parent missing from
 * the map makes its child a root. A cycle in the data is cut (a visited set), never looped.
 */
final class TreeSearch
{
    /** @var array<int|string, true> */
    private array $shown = [];

    /** @var array<int|string, true> */
    private array $open = [];

    /** @var array<int|string, int> */
    private array $counts = [];

    private int $total = 0;

    /**
     * @param array<int|string, int|string|null> $parents   id → parent id (null = a root), in tree order
     * @param array<int|string, bool>             $kept      id → passes the list's filter
     * @param array<int|string, bool>|null        $hits      id → the search hits it itself; null = no search
     * @param array<int|string, bool>             $countable id → counts in the totals
     * @param array<int|string, bool>             $opened    id → the user had the group open (kept open)
     * @param int|string|null                     $reveal    a node whose path opens (the row just saved)
     */
    public function __construct(
        array $parents,
        array $kept,
        public readonly ?array $hits,
        array $countable,
        array $opened = [],
        int|string|null $reveal = null,
    ) {
        $ancestors = [];
        foreach (array_keys($parents) as $id) {
            $ancestors[$id] = self::ancestorsOf($id, $parents);
        }

        foreach (array_keys($parents) as $id) {
            if (!($kept[$id] ?? false)) {
                continue;
            }
            if ($hits !== null && !($hits[$id] ?? false) && !self::anyHit($ancestors[$id], $hits)) {
                continue;
            }
            // $id is shown on its own merit — with its path.
            $this->shown[$id] = true;
            foreach ($ancestors[$id] as $ancestor) {
                $this->shown[$ancestor] = true;
                if ($hits !== null) {
                    $this->open[$ancestor] = true;
                }
            }
            if ($countable[$id] ?? false) {
                $this->total++;
                foreach ($ancestors[$id] as $ancestor) {
                    $this->counts[$ancestor] = ($this->counts[$ancestor] ?? 0) + 1;
                }
            }
        }
        foreach ($opened as $id => $on) {
            if ($on && array_key_exists($id, $parents)) {
                $this->open[$id] = true;
            }
        }
        if ($reveal !== null && array_key_exists($reveal, $parents)) {
            foreach ($ancestors[$reveal] as $ancestor) {
                $this->open[$ancestor] = true;
            }
        }
    }

    /** A search narrows the tree (a column search with a readable value). */
    public function isSearching(): bool
    {
        return $this->hits !== null;
    }

    public function shows(int|string $id): bool
    {
        return isset($this->shown[$id]);
    }

    /** Whether the group $id is open: the path to a hit (while searching), a group the user had open, the path to the revealed node. */
    public function opens(int|string $id): bool
    {
        return isset($this->open[$id]);
    }

    /** The countable shown nodes below $id (not $id itself). */
    public function count(int|string $id): int
    {
        return $this->counts[$id] ?? 0;
    }

    /** The countable shown nodes of the whole tree. */
    public function total(): int
    {
        return $this->total;
    }

    /** «Nr.» from the front (owner 2026-12-09): «220» finds 220, 2200, 2201 … — digits as typed. */
    public static function startsWith(string $value, string $needle): bool
    {
        return $needle !== '' && str_starts_with($value, $needle);
    }

    /**
     * «Bezeichnung» by word parts (owner 2026-12-09): every space-separated part of the needle
     * stands somewhere in the text, case-insensitive («ford lief» finds «Forderungen aus
     * Lieferungen und Leistungen»).
     */
    public static function containsWords(string $text, string $needle): bool
    {
        $parts = preg_split('/\s+/u', mb_strtolower(trim($needle))) ?: [];
        $parts = array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));
        if ($parts === []) {
            return false;
        }
        $haystack = mb_strtolower($text);
        foreach ($parts as $part) {
            if (!str_contains($haystack, $part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int|string, int|string|null> $parents
     * @return list<int|string> nearest first
     */
    private static function ancestorsOf(int|string $id, array $parents): array
    {
        $chain = [];
        $seen  = [$id => true];
        for ($p = $parents[$id] ?? null; $p !== null && array_key_exists($p, $parents) && !isset($seen[$p]); $p = $parents[$p] ?? null) {
            $seen[$p] = true;
            $chain[]  = $p;
        }

        return $chain;
    }

    /**
     * @param list<int|string> $ids
     * @param array<int|string, bool> $hits
     */
    private static function anyHit(array $ids, array $hits): bool
    {
        foreach ($ids as $id) {
            if ($hits[$id] ?? false) {
                return true;
            }
        }

        return false;
    }
}
