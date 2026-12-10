<?php

namespace Z77\Shared\Listing;

/**
 * A MANUAL order of entries — the user's own sequence instead of a sort (first user: the cards of
 * Webseiten › Inhalte, owner 2026-12-10, board «Inhalte-Karten»; listing.md LIST-DRAGSORT-001).
 * Pure functions over string keys and integer positions; the area stores the positions where its
 * entries live and checks a move (the entry exists, the target lies in the same group, the user
 * may edit) before it calls {@see move()}.
 *
 * The positions: 0 (or no entry in the map) = none yet. Entries without one stand FIRST, in the
 * order the caller hands them (its fallback — the order before positions existed, e.g. by title);
 * entries with one follow by position. So a list that never had positions keeps its old order,
 * and a new entry placed at {@see end()} stands at the end. The first move of a group writes every
 * member densely ({@see dense()}), after which the fallback no longer matters.
 *
 * A move names its target by NEIGHBOUR — «before X» / «after X» — never by index: the screen may
 * hide entries (a status filter), and an index counted over the shown rows would land elsewhere in
 * the full order. «Before the shown neighbour» lands in the same place in both.
 */
final class ManualOrder
{
    public const BEFORE = 'before';
    public const AFTER  = 'after';

    /**
     * $items in their manual order: without a position first (in the given order), then by
     * position ascending (ties in the given order).
     *
     * @template T
     * @param list<T> $items in the fallback order
     * @param \Closure(T): string $keyOf
     * @param array<string, int> $positions key → position
     * @return list<T>
     */
    public static function sort(array $items, \Closure $keyOf, array $positions): array
    {
        $indexed = [];
        foreach (array_values($items) as $i => $item) {
            $indexed[] = [max(0, (int) ($positions[$keyOf($item)] ?? 0)), $i, $item];
        }
        usort($indexed, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn(array $row) => $row[2], $indexed);
    }

    /**
     * $ordered with $key taken out and put directly before or after $target. Null — nothing to
     * do or not allowed — when $place is neither, $key or $target is not in $ordered, or both
     * name the same entry.
     *
     * @param list<string> $ordered
     * @return list<string>|null
     */
    public static function move(array $ordered, string $key, string $target, string $place): ?array
    {
        if (!in_array($place, [self::BEFORE, self::AFTER], true) || $key === $target
            || !in_array($key, $ordered, true) || !in_array($target, $ordered, true)) {
            return null;
        }
        $rest = array_values(array_filter($ordered, static fn(string $k): bool => $k !== $key));
        $at   = (int) array_search($target, $rest, true) + ($place === self::AFTER ? 1 : 0);
        array_splice($rest, $at, 0, [$key]);

        return $rest;
    }

    /**
     * The shown neighbours of $key: [the one above, the one below] — null at the top / bottom
     * (and both null when $key is not shown). «Nach oben» = before the one above, «Nach unten» =
     * after the one below.
     *
     * @param list<string> $shown
     * @return array{0: ?string, 1: ?string}
     */
    public static function neighbours(array $shown, string $key): array
    {
        $shown = array_values($shown);
        $i     = array_search($key, $shown, true);
        if ($i === false) {
            return [null, null];
        }

        return [$shown[$i - 1] ?? null, $shown[$i + 1] ?? null];
    }

    /**
     * Every key with its position 1…n in the given order.
     *
     * @param list<string> $ordered
     * @return array<string, int>
     */
    public static function dense(array $ordered): array
    {
        $positions = [];
        foreach (array_values(array_unique($ordered)) as $i => $key) {
            $positions[$key] = $i + 1;
        }

        return $positions;
    }

    /**
     * The position after every given one — where a new entry of the group goes (its end).
     *
     * @param list<int> $positions
     */
    public static function end(array $positions): int
    {
        return max([0, ...array_map('intval', $positions)]) + 1;
    }
}
