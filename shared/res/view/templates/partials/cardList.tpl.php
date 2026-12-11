<?php
/**
 * The CARD LIST (`Z77\Shared\Listing\CardList`, owner 2026-12-10, board «Inhalte-Karten»; Rule 9 —
 * a shared, opt-in building block): the entries of a screen as one card per group in the look of
 * the dashboard tiles. This partial is the whole FETCH REGION (`{definition id}-list`):
 *
 *   - the header ABOVE the cards, no card of its own (K9): «Zurücksetzen» (`partials/listReset`,
 *     only while a search is set), the title, the count — no «Spalten»;
 *   - the list's GET search form (`partials/listFind`) and ONE search pop-up per searching column
 *     (`partials/listFindPop`) — their magnifier buttons are hidden, every card's column head is a
 *     `<label for>` of them: one search over all cards (K7);
 *   - the grid (`.be-overview__tiles--cards`: the dashboard's rule, up to four columns by width,
 *     a card at least 22.75rem, one column on a phone; cards as high as their content, K1) of
 *     `partials/cardListCard`.
 *
 * No JavaScript of its own: ordering is core.js «rows» (`data-rows-post`), folding a checkbox
 * (`data-fetch-toggle`, CSS without the script), searching the list's popovers. A kernel partial,
 * namespace `Z77\Shared`; the classes are module-backend's (`_overview.scss`, `_card-list.scss`,
 * `_list.scss`).
 *
 * @var \Z77\Shared\Listing\ListDefinition $definition  the searches and extras (no sort offered, no paging)
 * @var \Z77\Shared\Listing\ListState $state
 * @var string $action    the list URL (search form, «Zurücksetzen»)
 * @var string $title     the list's title («Inhalte»)
 * @var int    $total     the rows shown over all cards
 * @var list<array{key: string, label: string, rows: list<mixed>, new?: array{href: string, label: string, short?: string}|null}> $cards
 * @var array{partial: string, namespace: string, as: string, vars?: array<string, mixed>} $row  how a row renders
 * @var string|null $moveUrl  the area's move endpoint; null = no ordering
 * @var string|null $empty    the notice when no card has a row — optional
 */
$moveUrl = $moveUrl ?? null;
$empty   = $empty ?? null;
$folded  = \Z77\Shared\Listing\CardList::folded($definition->id);
?>
<div class="be-list be-cards" data-fetch-region="<?= e($definition->region()) ?>">
    <div class="be-list__section-header be-cards__header">
        <?= $this->partial('partials/listReset', ['state' => $state, 'action' => $action], 'Z77\\Shared') ?>
        <h2 class="be-list__section-title"><?= e($title) ?></h2>
        <span class="be-list__section-badge" title="<?= e($title) ?>"><?= (int) $total ?></span>
    </div>

    <?= $this->partial('partials/listFind', ['definition' => $definition, 'state' => $state, 'action' => $action], 'Z77\\Shared') ?>
    <div class="be-cards__finds">
        <?php foreach ($definition->columns() as $column): ?>
        <?php if ($column->isSearchable()): $key = (string) $column->key; ?>
        <?= $this->partial('partials/listFindPop', ['id' => $definition->inputId($key), 'key' => $key, 'label' => $column->label, 'form' => $definition->id, 'value' => $state->value($key), 'invalid' => $state->isInvalid($key), 'inputMode' => $column->inputMode], 'Z77\\Shared') ?>
        <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <?php if ($empty !== null && $total === 0): ?>
    <p class="be-list__empty"><?= e($empty) ?></p>
    <?php endif; ?>
    <div class="be-overview__tiles be-overview__tiles--cards">
        <?php foreach ($cards as $card): ?>
        <?= $this->partial('partials/cardListCard', [
            'definition' => $definition,
            'state'      => $state,
            'card'       => $card,
            'row'        => $row,
            'moveUrl'    => $moveUrl,
            'folded'     => in_array($card['key'], $folded, true),
        ], 'Z77\\Shared') ?>
        <?php endforeach; ?>
    </div>
</div>
