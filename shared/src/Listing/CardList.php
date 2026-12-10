<?php

namespace Z77\Shared\Listing;

use Z77\Core\DI;

/**
 * The CARD LIST — a shared, opt-in building block (Rule 9; owner 2026-12-10, board
 * «Inhalte-Karten» K17; listing.md): the entries of a screen as ONE CARD PER GROUP in the look of
 * the dashboard tiles, each card a small standard-list table, the order inside a card the user's
 * own ({@see ManualOrder}). A named exception to the table rule (backend-screen.md §4) — first
 * user Webseiten › Inhalte (content.md).
 *
 * The pieces:
 *   - the kernel partials `partials/cardList` (the region: header, search form, card grid),
 *     `partials/cardListCard` (one card — also the answer of a move) and `partials/cardGrip`
 *     (the ⠿ leading cell of a row); the area renders only its rows;
 *   - the area's {@see ListDefinition} for the column searches and the extras (a status filter)
 *     — searched like a list: ONE search over all cards from a card's column head, cards without
 *     hits fold to «0»; no sort by column, no «Spalten», no paging;
 *   - the area's move endpoint (POST `{key, to, place}` — «put key before / after to»), which
 *     checks the move and answers with the card again ({@see target()});
 *   - folding per card, remembered per user ({@see folded()}; `UserPreferences` `card_folds`,
 *     written by {@see FOLD_ENDPOINT}).
 *
 * Moving: a grip ⠿ (core.js «rows» with `data-rows-post`: drag inside the card, Alt+↑ / Alt+↓) and
 * the row's ⋮ «Nach oben» / «Nach unten». No grip during a search (the gaps would falsify the
 * order) and on a phone; no move into another card.
 */
final class CardList
{
    /** The shared endpoint a card's fold toggle posts to (module-backend's SystemController). */
    public const FOLD_ENDPOINT = '/backend/system/system/fold-card';

    /** The card key of the entries without a group (no group key can contain «~»). */
    public const NO_GROUP = '~';

    /** The shape of a card key: a group key (`[A-Za-z0-9_-]`) or {@see NO_GROUP}. */
    public const CARD_KEY = '/^(?:[A-Za-z0-9_-]{1,40}|~)$/';

    /**
     * The card keys the signed-in backend user keeps folded in list $listId — [] without a user
     * service (a harness) or without a choice.
     *
     * @return list<string>
     */
    public static function folded(string $listId): array
    {
        if (!DI::getInstance()->has('CurrentUserService')) {
            return [];
        }

        return DI::getCurrentUserService()->getPreferences()->foldedCards($listId);
    }

    /** The fold toggle's address: the list and the card ride in the query, the state in the body. */
    public static function foldUrl(string $listId, string $card): string
    {
        return self::FOLD_ENDPOINT . '?' . http_build_query(['list' => $listId, 'card' => $card]);
    }

    /** The DOM address of one card — what a move answers with `replace-html`. */
    public static function target(string $listId, string $card): string
    {
        return '[data-card="' . $listId . ':' . $card . '"]';
    }

    /**
     * The `style` of a card's table: the definition's three track lists, the grip's track before
     * the first two when the card can be ordered — the phone stage (`-xs`) has no grip.
     */
    public static function style(ListDefinition $definition, bool $grip): string
    {
        [$all, $sm, $xs] = $definition->tracks();
        $lead = $grip ? '1.5rem ' : '';

        return "--be-list-cols: {$lead}{$all}; --be-list-cols-sm: {$lead}{$sm}; --be-list-cols-xs: {$xs}";
    }
}
