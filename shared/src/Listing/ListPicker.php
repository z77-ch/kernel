<?php

namespace Z77\Shared\Listing;

use Z77\Shared\Paging\Paging;

/**
 * What a SELECTION WINDOW shows (listing.md «The picker», owner 2026-12-19): one page of a standard
 * list to take ONE entry from — its state, its paging, its rows and, where the window has one, the
 * quick search. Read once per request by the module's pick action ({@see read()}) and rendered by
 * `partials/listPicker`. Users: debtor's «Kunde wählen», article's «Artikel wählen»,
 * creditor's «Kreditor wählen».
 *
 * The module keeps what is its own: the columns (a `ListDefinition` whose first column is the slot
 * «Übernehmen»), the search object, the judgement of the posted value (never trust the row that
 * was shown) and the answer to a choice.
 *
 * The QUICK SEARCH is ONE text over several columns, typed and answered by keyboard (core.js «pick
 * list»). It is no column, so it is no part of `ListState`: it travels as {@see QUICK} beside the
 * state — in every link of the list ({@see url()}) and as a field of the list's own GET form, so it
 * and the column searches narrow together.
 */
final class ListPicker
{
    /** The address key of the quick search. */
    public const QUICK = 'q';

    /** The longest quick search kept — what is kept is what is searched. */
    public const QUICK_LENGTH = 100;

    /**
     * @param list<mixed> $rows  the rows of the page, as the module's repository gives them
     * @param string|null $quick the quick search as typed ('' = none), null = the window has no such field
     */
    private function __construct(
        public readonly ListState $state,
        public readonly Paging $paging,
        public readonly array $rows,
        public readonly ?string $quick,
    ) {}

    /**
     * One page of the list as the request asks for it: the state, the search built from it, the
     * count, the page clamped to it, its rows.
     *
     * @param object $request the Request (or a double with `getGetParameter()`)
     * @param \Closure(ListState, string): object $search the repository's search object from the state and the quick search
     * @param \Closure(object): int $count
     * @param \Closure(object, int, int): list<mixed> $rows  search, offset, limit
     * @param bool $quick the window has a quick search field
     */
    public static function read(ListDefinition $definition, object $request, \Closure $search, \Closure $count, \Closure $rows, bool $quick = false): self
    {
        $state  = $definition->readRequest($request);
        $text   = $quick ? self::quickText($request->getGetParameter(self::QUICK)) : '';
        $wanted = $search($state, $text);
        $paging = $state->paging($count($wanted));

        return new self($state, $paging, $paging->total === 0 ? [] : $rows($wanted, $paging->offset(), $paging->pageSize), $quick ? $text : null);
    }

    /** The quick search of an address: trimmed, at most {@see QUICK_LENGTH} characters. */
    public static function quickText(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, self::QUICK_LENGTH) : '';
    }

    /** A column search or the quick search narrows the list — an empty page then means «nothing found». */
    public function isSearched(): bool
    {
        return $this->state->isActive() || (string) $this->quick !== '';
    }

    /** «Zurücksetzen» has something to undo: a search of either kind, or another sort. */
    public function isChanged(): bool
    {
        return $this->state->isChanged() || (string) $this->quick !== '';
    }

    /**
     * What every link of the list carries beside its state: the window's own keys and the quick search.
     *
     * @param array<string, string> $keep
     * @return array<string, string>
     */
    public function keep(array $keep): array
    {
        return (string) $this->quick === '' ? $keep : $keep + [self::QUICK => (string) $this->quick];
    }

    /**
     * The address of the list in this state with $changes ({@see ListState::query()}).
     *
     * @param array<string, string> $keep
     * @param array<string, string|int|bool|null> $changes
     */
    public function url(string $action, array $keep, array $changes = []): string
    {
        $query = trim(http_build_query($this->keep($keep)) . '&' . $this->state->query($changes), '&');

        return $query === '' ? $action : $action . '?' . $query;
    }
}
