<?php
/**
 * ONE card of a card list (`partials/cardList`, `Z77\Shared\Listing\CardList`) — rendered by the
 * list and, alone, as the answer of a move (`replace-html` on `data-card="{list}:{key}"`).
 *
 *   - the HEAD is the dashboard tile's band (`.be-tile__head`, `.be-tile__title`): the group's
 *     label with the count (K1 — «Seiten 5»), the «+» of `.be-tile__new` when the card offers one
 *     (K10 — the group preset; never in «Ohne Gruppe»), the fold arrow (K11);
 *   - FOLDING: a checkbox before the head (checked = open, visually hidden, focusable) and its
 *     `<label>` — the arrow; CSS hides the body when it is off, so it works without the script.
 *     `data-fetch-toggle` stores the state per user (`CardList::FOLD_ENDPOINT`) — at rest only: a
 *     search opens the cards with hits for its duration and stores nothing (K11). A card without
 *     rows (an empty group, a card without hits) is its head with «0», no arrow, no body (K7, K12);
 *   - the BODY is a small standard-list table: the column head (a searching column is a
 *     `<label for>` of the list's hidden magnifier — one search over all cards, K7; no sort, K8),
 *     then the rows — the area's partial (`$row`), handed `sortable`, `definition`, `state`;
 *   - ORDERING while `$moveUrl` is set and no search runs (K5): the table is a core.js «rows»
 *     container with `data-rows-post` — a row dragged by its grip (or Alt+↑ / Alt+↓) posts
 *     `{key, to, place}` there; the grip's track leads the table, the head has an empty cell for
 *     it. No grip during a search and on a phone (`_card-list.scss`) — and then no empty slot.
 *     The table takes NOT the list's drop stages (`be-list__table--drop`, 40rem / 28rem) but the
 *     card table's own phone stage (`_card-list.scss`, owner 2026-12-11: four cards side by side).
 *
 * @var \Z77\Shared\Listing\ListDefinition $definition
 * @var \Z77\Shared\Listing\ListState $state
 * @var array{key: string, label: string, rows: list<mixed>, new?: array{href: string, label: string, short?: string}|null} $card  `short`: the
 *      word beside the «+» on a wide screen (else the label)
 * @var array{partial: string, namespace: string, as: string, vars?: array<string, mixed>} $row
 * @var string|null $moveUrl
 * @var bool $folded   the user keeps this card folded
 */
use Z77\Shared\Listing\CardList;

$moveUrl   = $moveUrl ?? null;
$listId    = $definition->id;
$key       = $card['key'];
$rows      = $card['rows'];
$count     = count($rows);
$searching = $state->isActive();
$sortable  = $moveUrl !== null && !$searching && $count > 0;
$open      = $searching ? true : !($folded ?? false);
$foldId    = $listId . '-fold-' . $key;
$bodyId    = $listId . '-body-' . $key;
$new       = $card['new'] ?? null;
?>
<section class="be-tile be-tile--list" data-card="<?= e($listId . ':' . $key) ?>" aria-label="<?= e($card['label']) ?>">
    <?php if ($count > 0): ?>
    <input type="checkbox" class="be-tile__fold-input" id="<?= e($foldId) ?>" aria-controls="<?= e($bodyId) ?>" aria-label="<?= e('«' . $card['label'] . '» aufgeklappt') ?>"<?= $open ? ' checked' : '' ?><?php if (!$searching): ?> data-fetch-toggle="<?= e(CardList::foldUrl($listId, $key)) ?>"<?php endif; ?>>
    <?php endif; ?>
    <header class="be-tile__head">
        <h2 class="be-tile__title"><?= e($card['label']) ?> <span class="be-tile__count"><?= $count ?></span></h2>
        <?php if ($new !== null): ?>
        <button type="button" class="be-tile__new" data-fetch-get="<?= e($new['href']) ?>" title="<?= e($new['label']) ?>" aria-label="<?= e($new['label']) ?>">
            <svg class="be-icon" width="14" height="14" aria-hidden="true"><use href="#icon-plus"/></svg><span><?= e($new['short'] ?? $new['label']) ?></span>
        </button>
        <?php endif; ?>
        <?php if ($count > 0): ?>
        <label class="be-tile__fold" for="<?= e($foldId) ?>" title="Einklappen / Aufklappen"><svg class="be-icon" width="16" height="16" aria-hidden="true"><use href="#icon-chevron-down"/></svg></label>
        <?php endif; ?>
    </header>
    <?php if ($count > 0): ?>
    <div class="be-tile__body" id="<?= e($bodyId) ?>">
        <div class="be-list__frame">
            <div class="be-list__table be-cards__table<?= $sortable ? ' be-cards__table--grip' : '' ?>" style="<?= e(CardList::style($definition, $sortable)) ?>"<?php if ($sortable): ?> data-rows="<?= e($listId) ?>" data-rows-post="<?= e($moveUrl) ?>"<?php endif; ?>>
                <div class="be-list__head">
                    <?php if ($sortable): ?><span class="be-list__col be-cards__grip-cell" aria-label="Verschieben"></span><?php endif; ?>
                    <?php foreach ($definition->columns() as $column): ?>
                    <?php $priority = $column->priority !== null ? ' data-priority="' . e($column->priority) . '"' : ''; ?>
                    <?php if ($column->isSlot()): ?>
                    <span class="be-list__col" aria-label="<?= e((string) $column->ariaLabel) ?>"<?= $priority ?>></span>
                    <?php elseif ($column->isSearchable()): $fkey = (string) $column->key; $value = $state->value($fkey); ?>
                    <label class="be-list__col be-list__find<?= $value !== '' ? ' be-list__find--active' : '' ?><?= $state->isInvalid($fkey) ? ' be-list__find--invalid' : '' ?>" for="<?= e($definition->inputId($fkey)) ?>" title="<?= e($column->label) ?> suchen"<?= $priority ?>>
                        <span class="be-list__find-label"><?= e($column->label) ?></span>
                        <?php if ($value !== ''): ?><span class="be-list__find-value"><?= e($value) ?></span><?php endif; ?>
                        <span class="be-list__find-icon" aria-hidden="true"><svg class="be-icon" width="12" height="12"><use href="#icon-search"/></svg></span>
                    </label>
                    <?php else: ?>
                    <span class="be-list__col<?= $column->numeric ? ' be-list__col--num' : '' ?>"<?= $priority ?>><?= e($column->label) ?></span>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php foreach ($rows as $item): ?>
                <?= $this->partial($row['partial'], [$row['as'] => $item, 'sortable' => $sortable, 'definition' => $definition, 'state' => $state] + ($row['vars'] ?? []), $row['namespace']) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</section>
