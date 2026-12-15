<?php
/**
 * The head of a standard list (listing.md) — one cell per column of the
 * definition, in order:
 *
 *   - a searching column is a `.be-list__find`: the title sorts (a link
 *     reloading the region) when the column has a sort; its search pop-up
 *     (`partials/listFindPop`, the HTML popover — no JavaScript), whose field
 *     belongs to the list's GET form (`partials/listFind`), opens by a click on a
 *     CELL — the head shows no magnifier (owner 2026-12-15). Only the sorted
 *     column shows an arrow; the default sort is one, so a list always has it;
 *   - a plain column is a title, a sort link when it sorts;
 *   - a slot is an empty cell with an `aria-label`;
 *   - a selection slot (`Column::checkAll()`) is the checkbox «alle» for the rows
 *     of its form — rendered `hidden`, core.js («check all») reveals it, so a page
 *     without the script shows no dead control. Opt-in `$checkAll` (owner 2026-12-09,
 *     the newsletter's live list): `post` — a SAVING selection (rows that store
 *     themselves, `data-fetch-toggle`): the box POSTs `{value}` ONCE to that url, the
 *     server changes the whole set and answers with the list again (`data-check-all-post`);
 *     `more` — [ticked, not ticked] selectable rows of the set on OTHER pages, so the box
 *     says all / none / some for the whole set (`data-check-all-more`); `disabled` and
 *     `title` — the box waits (the reason as its title).
 *
 * A row cell that should open its column's search is a `<label for="…">`
 * of the search button — `$definition->inputId($key)`. A kernel partial, namespace
 * `Z77\Shared`; the classes are module-backend's `_list.scss`.
 *
 * @var \Z77\Shared\Listing\ListDefinition $definition
 * @var \Z77\Shared\Listing\ListState $state
 * @var string $action                the list URL the sort links point at
 * @var array<string, string> $keep   more query keys every link carries — optional
 * @var array{post?: string, more?: array{0: int, 1: int}, disabled?: bool, title?: string} $checkAll
 *                                   the selection head's opt-ins (above) — optional
 * @var bool $sortable               false = no title sorts — a HIERARCHY keeps its tree order and only
 *                                   searches (backend-screen.md §4, «hierarchies search like a list»,
 *                                   owner 2026-12-09); optional, default true
 * @var list<string> $shownFinds     search keys whose head SHOWS the magnifier — only for a column whose
 *                                   cells cannot open its search (the customer picker's «Name»); optional
 */
$keep     = $keep ?? [];
$checkAll = $checkAll ?? [];
$sortable = $sortable ?? true;
$shownFinds = $shownFinds ?? [];
$links    = static fn(string $query): string => $action . '?' . ltrim(http_build_query($keep) . '&' . $query, '&');
?>
<div class="be-list__head">
    <?php foreach ($definition->columns() as $column): ?>
    <?php $priority = $column->priority !== null ? ' data-priority="' . e($column->priority) . '"' : ''; ?>
    <?php if ($column->checkForm !== null): ?>
    <span class="be-list__col"<?= $priority ?>><label class="be-choice" title="<?= e((string) ($checkAll['title'] ?? 'Alle auswählen')) ?>" hidden><input type="checkbox" class="be-choice__input" data-check-all="<?= e($column->checkForm) ?>"<?= isset($checkAll['post']) ? ' data-check-all-post="' . e((string) $checkAll['post']) . '"' : '' ?><?= isset($checkAll['more']) ? ' data-check-all-more="' . (int) $checkAll['more'][0] . ' ' . (int) $checkAll['more'][1] . '"' : '' ?> aria-label="Alle auswählen"<?= !empty($checkAll['disabled']) ? ' disabled' : '' ?>></label></span>
    <?php elseif ($column->isSlot()): ?>
    <span class="be-list__col" aria-label="<?= e((string) $column->ariaLabel) ?>"<?= $priority ?>></span>
    <?php elseif ($column->isSearchable()): ?>
    <?php $key = (string) $column->key; $id = $definition->inputId($key); ?>
    <span class="be-list__col be-list__find<?= $column->numeric ? ' be-list__col--num' : '' ?><?= $state->value($key) !== '' ? ' be-list__find--active' : '' ?><?= $state->isInvalid($key) ? ' be-list__find--invalid' : '' ?><?= in_array($key, $shownFinds, true) ? ' be-list__find--shown' : '' ?>"<?= $priority ?>>
        <?php if ($sortable && $column->isSortable()): ?>
        <a class="be-list__sort" data-fetch-region-link href="<?= e($links($state->sortQuery((string) $column->sort))) ?>"<?= ($d = $state->sortDirection((string) $column->sort)) !== null ? ' data-sort="' . $d . '"' : ' data-sort' ?>><?= e($column->label) ?></a>
        <?php else: ?>
        <span class="be-list__find-label"><?= e($column->label) ?></span>
        <?php endif; ?>
        <?= $this->partial('partials/listFindPop', ['id' => $id, 'key' => $key, 'label' => $column->label, 'form' => $definition->id, 'value' => $state->value($key), 'invalid' => $state->isInvalid($key), 'inputMode' => $column->inputMode], 'Z77\Shared') ?>
    </span>
    <?php elseif ($sortable && $column->isSortable()): ?>
    <span class="be-list__col<?= $column->numeric ? ' be-list__col--num' : '' ?>"<?= $priority ?>><a class="be-list__sort" data-fetch-region-link href="<?= e($links($state->sortQuery((string) $column->sort))) ?>"<?= ($d = $state->sortDirection((string) $column->sort)) !== null ? ' data-sort="' . $d . '"' : ' data-sort' ?>><?= e($column->label) ?></a></span>
    <?php else: ?>
    <span class="be-list__col<?= $column->numeric ? ' be-list__col--num' : '' ?>"<?= $priority ?>><?= e($column->label) ?></span>
    <?php endif; ?>
    <?php endforeach; ?>
</div>
