<?php
/**
 * The closing «Total» row of a GROUP in a positions table (owner decision 2026-12-22, core.js «line
 * sums», css-backend.md «rows, autosize, line sums»): «Total {Titel}» and the group's sum in the
 * amount column, after the group's last line — the order window's and debtor's invoice editor's
 * positions (Rule 9). A display row: no field, no number, never posted; core.js «rows» does not
 * count it (it is no `[data-row]`).
 *
 * The server renders one per group with lines (the sum as typed when the screen was drawn) and ONE
 * empty copy inside `<template data-sum-group-template>`: core.js «line sums» removes every
 * `[data-sum-group-total]` on each change and inserts clones of the template after each group's
 * last line, the title and the sum set by textContent (Rule 7 — no markup from data). A group
 * without lines gets none.
 *
 * The cells follow the positions' grid: `lead` empty cells (handle, Pos., Art … up to the Text
 * column), the label from the Text column to the one before the amount, the amount, the empty last
 * cell — the amount is the second last track in both tables.
 *
 *   <?= $this->partial('partials/rowTotal', ['title' => 'Montage', 'amount' => "1'234.50", 'lead' => 4], 'Z77\\Shared') ?>
 *
 * @var string $title   the group's title (the first line of its text); '' in the template
 * @var string $amount  the sum, formatted («1'234.50»); '' in the template
 * @var int    $lead    the empty cells before the Text column (default 3: handle, Pos., Art)
 */
$lead = max(1, (int) ($lead ?? 3));
?>
<div class="be-list__item" data-sum-group-total>
    <div class="be-list__row be-rows__row--total">
        <?= str_repeat('<span class="be-list__cell"></span>', $lead) ?>
        <span class="be-list__cell be-rows__total" style="grid-column: <?= $lead + 1 ?> / -3">Total <span data-sum-group-title><?= e((string) ($title ?? '')) ?></span></span>
        <span class="be-list__cell be-list__cell--num be-list__cell--amount" data-sum-group-amount><?= e((string) ($amount ?? '')) ?></span>
        <span class="be-list__cell"></span>
    </div>
</div>
