<?php
/**
 * A SELECTION WINDOW (listing.md «The picker», backend-screen.md §4 «A picker», owner 2026-12-19): a
 * STANDARD LIST to take ONE entry from — the one markup of every window «… wählen».
 *
 * THE RULE: a click into the list ALWAYS opens the search of that column — every cell of a searching
 * column is a `<label for>` of it, the name included. An entry is taken ONLY with the icon
 * «Übernehmen» in the leading cell: one submit button per row. No other trigger, no magnifier.
 * Where the choice only OPENS the next step (a GET that writes nothing), the caller leaves out
 * `field` and every row names an `href`: the same icon is a link, loaded into this window, and
 * there is no POST form.
 *
 * Top to bottom: the action row (ADR-049) only when there is something in it — «+ Neu …» (`new`), and
 * «Zurück» on the page without the script; no «Schliessen», the window's × closes. Then ONE fetch
 * region: the toolbar (`toolbar`: a filter whose links reload the region · `quick`: the one field over
 * several columns), the header («Zurücksetzen», title, count), the head, the rows, the pager. The rows
 * belong to ONE POST form (`{list id}-choose`) that sends `{field}={value}` and everything in
 * `keep`; the module judges the value again and answers with commands.
 *
 * Keyboard: the icon is a button; the search of a column is the (unseen) button in its head. With
 * `quick` the focus starts in that field: typing searches, ↑ / ↓ move the active row, Enter takes it,
 * Esc closes (core.js «pick list»). Quick search and column searches are one form and narrow together.
 *
 * A kernel partial, namespace `Z77\Shared`; the classes are module-backend's (`_list.scss`,
 * `_pick-list.scss`).
 *
 * @var \Z77\Shared\Listing\ListPicker $picker
 * @var \Z77\Shared\Listing\ListDefinition $definition  its FIRST column is the slot «Übernehmen»
 * @var string $action                 the pick action's URL — GET the list, POST the choice
 * @var array<string, string> $keep    what every link, the search and the choice carry (`_origin`, `back`, `target` …)
 * @var array{mask: string, title: string, width: string, dismiss?: bool}|null $window
 *                                     null = a page (no script); `dismiss`: a click outside closes it too
 * @var string $title                  the list's title («Kunden»)
 * @var string $unit                   what the count counts («Kunden»)
 * @var string $empty                  the line of an empty list
 * @var string|null $field             the POST name of the choice («contact»); left out = the choice is a link
 * @var \Closure(mixed): array{value?: string, href?: string, label: string, cells: list<array{0: string, 1?: string}>} $row
 *      a row of the picker → what is posted (`value`) or, without `field`, where the icon leads (`href`),
 *      what it is called («‹label› übernehmen») and one cell per data column in order: its HTML
 *      (ALREADY ESCAPED) and further classes
 * @var string|null $note              a muted remark after the title — optional
 * @var array{label: string, href: string}|null $new  «+ Neu …», loaded into this window — optional
 * @var string|null $back              where the page without the script leads back to — optional
 * @var string|null $toolbar           HTML of the window's filter, its links `data-fetch-region-link` — optional
 * @var array{label: string, placeholder: string}|null $quick  the quick search field — only with `ListPicker::read(quick: true)`
 */
use Z77\Shared\Listing\ListPicker;

$state   = $picker->state;
$window  = $window ?? null;
$new     = $new ?? null;
$back    = $back ?? null;
$toolbar = trim($toolbar ?? '');
$quick   = $picker->quick === null ? null : ($quick ?? null);
$note    = $note ?? null;
$field   = $field ?? null;
$columns = $definition->columns();
$lead    = array_shift($columns);
if ($lead === null || !$lead->isSlot()) {
    throw new \InvalidArgumentException("The first column of the picker '{$definition->id}' must be the slot «Übernehmen»");
}
$keepAll = $picker->keep($keep);
$choose  = $definition->id . '-choose';
$bar     = $toolbar !== '' || $quick !== null;
$winAttr = $window === null ? '' : ' data-window="' . e($window['mask']) . '" data-window-title="' . e($window['title']) . '" data-window-width="' . e($window['width']) . '"' . (!empty($window['dismiss']) ? ' data-window-dismiss' : '');
$actions = trim($this->partial('partials/modalActions', [
    'submit'     => '',
    'extra'      => $new === null ? '' : '<a class="be-btn be-btn--ghost" href="' . e($new['href']) . '"' . ($window !== null ? ' data-window-link' : '') . '>' . e($new['label']) . '</a>',
    'cancel'     => $window === null && $back !== null ? 'Zurück' : '',
    'cancelHref' => $window === null ? (string) $back : '',
], 'Z77\Shared'));
?>
<div class="be-list<?= $bar ? ' be-pick' : '' ?>"<?= $winAttr ?><?= $quick !== null ? ' data-pick-list' : '' ?>>
    <?php if ($actions !== ''): ?>
    <div class="be-list__section"><?= $actions ?></div>
    <?php endif; ?>
    <div class="be-list__section" data-fetch-region="<?= e($definition->region()) ?>">
        <?php if ($bar): ?>
        <div class="be-pick__bar">
            <?= $toolbar ?>
            <?php if ($quick !== null): ?>
            <div class="be-pick__find">
                <input class="be-input be-input--sm" type="search" id="<?= e($definition->id) ?>-q" name="<?= ListPicker::QUICK ?>" form="<?= e($definition->id) ?>" value="<?= e((string) $picker->quick) ?>" maxlength="<?= ListPicker::QUICK_LENGTH ?>"
                       placeholder="<?= e($quick['placeholder']) ?>" aria-label="<?= e($quick['label']) ?>" autocomplete="off" spellcheck="false" autofocus data-pick-search>
                <button type="submit" class="be-btn be-btn--ghost be-btn--sm" form="<?= e($definition->id) ?>">Suchen</button>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="be-list__section-header">
            <?= $this->partial('partials/listReset', ['state' => $state, 'action' => $action, 'keep' => $keep, 'changed' => $picker->isChanged()], 'Z77\Shared') ?>
            <h2 class="be-list__section-title"><?= e($title) ?><?= $note !== null ? ' <small>· ' . e($note) . '</small>' : '' ?></h2>
            <span class="be-list__section-badge" title="<?= e($unit) ?>"><?= $picker->paging->total ?></span>
        </div>
        <?= $this->partial('partials/listFind', ['definition' => $definition, 'state' => $state, 'action' => $action, 'keep' => $keep], 'Z77\Shared') ?>
        <?php if ($field !== null): ?>
        <form method="post" action="<?= e($action) ?>" id="<?= e($choose) ?>">
            <?= $this->partial('partials/csrfField', [], 'Z77\Shared') ?>
            <?php foreach ($keep as $name => $value): ?>
            <input type="hidden" name="<?= e($name) ?>" value="<?= e($value) ?>">
            <?php endforeach; ?>
        </form>
        <?php endif; ?>
        <div class="be-list__frame">
            <div class="be-list__table be-list__table--drop" style="<?= e($definition->style()) ?>">
                <?= $this->partial('partials/listHead', ['definition' => $definition, 'state' => $state, 'action' => $action, 'keep' => $keepAll], 'Z77\Shared') ?>
                <?php foreach (array_values($picker->rows) as $n => $entry):
                    $item = $row($entry);
                    if (count($item['cells']) !== count($columns)) {
                        throw new \InvalidArgumentException("A row of the picker '{$definition->id}' has one cell per data column");
                    }
                    if (!isset($item[$field === null ? 'href' : 'value'])) {
                        throw new \InvalidArgumentException("A row of the picker '{$definition->id}' names its " . ($field === null ? "'href' (no 'field': the choice is a link)" : "'value'"));
                    }
                    $take = $field === null
                        ? 'a href="' . e($item['href']) . '"' . ($window !== null ? ' data-window-link' : '')
                        : 'button type="submit" form="' . e($choose) . '" name="' . e($field) . '" value="' . e($item['value']) . '"'; ?>
                <div class="be-list__item">
                    <div class="be-list__row">
                        <span class="be-list__cell"><<?= $take ?> class="be-icon-btn" title="Übernehmen" aria-label="<?= e('«' . $item['label'] . '» übernehmen') ?>"<?= $quick !== null ? ' data-pick-item' . ($n === 0 ? ' data-pick-active' : '') : '' ?>><svg class="be-icon" width="14" height="14" aria-hidden="true"><use href="#icon-check"/></svg></<?= $field === null ? 'a' : 'button' ?>></span>
                        <?php foreach ($columns as $i => $column):
                            $tag = $column->isSearchable() ? 'label' : 'span'; ?>
                        <<?= $tag ?> class="be-list__cell<?= $column->numeric ? ' be-list__cell--num' : '' ?><?= ($item['cells'][$i][1] ?? '') !== '' ? ' ' . e($item['cells'][$i][1]) : '' ?>"<?= $column->isSearchable() ? ' for="' . e($definition->inputId((string) $column->key)) . '"' : '' ?><?= $column->priority !== null ? ' data-priority="' . e($column->priority) . '"' : '' ?>><?= $item['cells'][$i][0] ?></<?= $tag ?>>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ($picker->rows === []): ?>
        <p class="be-list__empty"><?= e($empty) ?></p>
        <?php endif; ?>
        <?= $this->partial('partials/pager', [
            'paging'      => $picker->paging,
            'unit'        => $unit,
            'pageLink'    => static fn(int $page): string => $picker->url($action, $keep, ['page' => $page]),
            'regionLinks' => true,
        ], 'Z77\Shared') ?>
    </div>
</div>
