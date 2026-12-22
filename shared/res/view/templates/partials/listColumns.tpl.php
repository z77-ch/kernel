<?php
/**
 * The column chooser «Spalten» of a standard list (listing.md; backend-screen.md §4 table rule 7;
 * list-columns-bauplan, owner 2026-12-08: «man wählt was man sehen möchte»). In the list's header
 * `be-list__section-header`, at its left, before «Zurücksetzen» (`partials/listReset`): a quiet
 * button that opens a pop-up — the HTML `popover` (top layer, closed by Esc or a click outside, as
 * the column search `partials/listFindPop`). In it a plain page-mode form POST to the shared
 * endpoint {@see \Z77\Shared\Listing\ColumnChoice::ENDPOINT} (`#[Csrf]`), answered 303 back to this
 * list in its current state — no JavaScript (Rule 7), the server stores and renders the choice.
 *
 *   - the title, then the action row (ADR-049): «Übernehmen»; «Standard wiederherstellen» only while
 *     a choice is stored (it removes it);
 *   - one checkbox per DATA column of the DECLARED list, in column order: a choosable one ticked
 *     while shown (`show[]`), a fixed one ticked and disabled (it is not sent) — the user sees every
 *     column; the leading cells are not listed, they always stay: the slots and a titled leading
 *     cell such as the «Aktiv» switch (table rule 5b) — a titled column with neither an id nor
 *     `fixed` (an opted-in list gives every DATA column one of the two, listing.md);
 *   - `offered[]` names every choosable id of this view, so the endpoint keeps the hidden ids of
 *     another view of the same list; `optional[]` the offered columns OFF BY DEFAULT
 *     (`Column::$offByDefault` — a tick stores them as shown); `sorted` the column the list is
 *     sorted by — hidden now, the sort ends with it;
 *   - the muted last line only while NO choice is stored and the list drops columns by width;
 *     everything else is in the help (`Backend/Guide/lists.help`, «Spalten wählen»).
 *
 * While columns are hidden — by the choice, or columns off by default without one — the button
 * reads «Spalten (9 von 11)», so a list with optional columns tells that it has more. Renders NOTHING for a
 * list with fewer than three choosable columns (table rule 7's exception). The form is a sibling of
 * the list's search form, never inside another form. A kernel partial, namespace `Z77\Shared`; the
 * classes are module-backend's `_list.scss` (`.be-list__columns`).
 *
 * @var \Z77\Shared\Listing\ListDefinition $definition  the definition the list is rendered with (`ColumnChoice::apply()`)
 * @var \Z77\Shared\Listing\ListState $state
 * @var string $action                the list URL — «Übernehmen» returns there
 * @var array<string, string> $keep   more query keys the list's links carry — optional
 */

use Z77\Shared\Listing\Column;
use Z77\Shared\Listing\ColumnChoice;

// The DATA columns: titled, and named for the chooser (an id) or fixed — a titled leading cell
// («Aktiv», table rule 5b) has neither and is no column the chooser lists or counts.
$titled    = array_values(array_filter($definition->declared(), static fn(Column $c) => !$c->isSlot() && ($c->id !== null || $c->fixed)));
$choosable = array_values(array_filter($titled, static fn(Column $c) => $c->isChoosable()));
if (count($choosable) < 3) {
    return;
}
$keep   = $keep ?? [];
$chosen = $definition->isChosen();
$shown  = count(array_filter($titled, static fn(Column $c) => $c->id === null || $definition->shows($c->id)));
$drops  = array_filter($definition->declared(), static fn(Column $c) => $c->priority !== null) !== [];
$sorted = '';
foreach ($choosable as $column) {
    if ($column->sort !== null && $column->sort === $state->sort) {
        $sorted = (string) $column->id;
    }
}
$query  = trim(http_build_query($keep) . '&' . $state->query(['page' => $state->page]), '&');
$return = $action . ($query !== '' ? '?' . $query : '');
$pop    = $definition->id . '-columns';
?>
<div class="be-list__columns">
    <button type="button" class="be-list__columns-button" popovertarget="<?= e($pop) ?>" title="Spalten wählen"><?= $shown < count($titled) ? 'Spalten (' . $shown . ' von ' . count($titled) . ')' : 'Spalten' ?> <span class="be-caret" aria-hidden="true"></span></button>
    <div class="be-list__columns-pop" id="<?= e($pop) ?>" popover role="dialog" aria-labelledby="<?= e($pop) ?>-title">
        <form method="post" action="<?= e(ColumnChoice::ENDPOINT) ?>">
            <?= $this->partial('partials/csrfField', [], 'Z77\Shared') ?>
            <input type="hidden" name="list" value="<?= e($definition->id) ?>">
            <input type="hidden" name="return" value="<?= e($return) ?>">
            <?php if ($sorted !== ''): ?>
            <input type="hidden" name="sorted" value="<?= e($sorted) ?>">
            <?php endif; ?>
            <?php foreach ($choosable as $column): ?>
            <input type="hidden" name="offered[]" value="<?= e((string) $column->id) ?>">
            <?php if ($column->offByDefault): ?>
            <input type="hidden" name="optional[]" value="<?= e((string) $column->id) ?>">
            <?php endif; ?>
            <?php endforeach; ?>
            <p class="be-list__columns-title" id="<?= e($pop) ?>-title">Spalten</p>
            <div class="be-list__columns-actions">
                <button type="submit" class="be-btn be-btn--primary">Übernehmen</button>
                <?php if ($chosen): ?>
                <button type="submit" class="be-btn be-btn--quiet" name="reset" value="1">Standard wiederherstellen</button>
                <?php endif; ?>
            </div>
            <ul class="be-list__columns-list">
                <?php foreach ($titled as $column): ?>
                <li>
                    <?php if ($column->isChoosable()): ?>
                    <label class="be-choice"><input type="checkbox" class="be-choice__input" name="show[]" value="<?= e((string) $column->id) ?>"<?= $definition->shows((string) $column->id) ? ' checked' : '' ?>><span class="be-choice__label"><?= e($column->label) ?></span></label>
                    <?php else: ?>
                    <label class="be-choice" title="Immer sichtbar"><input type="checkbox" class="be-choice__input" checked disabled><span class="be-choice__label"><?= e($column->label) ?></span></label>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if (!$chosen && $drops): ?>
            <p class="be-list__columns-note">Ohne eigene Auswahl blendet ein schmales Fenster Spalten aus.</p>
            <?php endif; ?>
        </form>
    </div>
</div>
