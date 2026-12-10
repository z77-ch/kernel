<?php
/**
 * THE BLOCK EDITOR — the server-rendered markup `content/editor.js` (module-backend) works on:
 * one card per block, its form built from the type's field descriptors (ADR-011), ↑ / ↓ / × per
 * card, «+ Block hinzufügen», a collapsed «JSON-Vorschau», and the hidden input the script keeps
 * as the blocks' JSON. Cut out of the content editor (`Content/ContentController/edit.tpl.php`)
 * for a second block registry, the newsletter's mail blocks (ADR-062, owner 2026-12-04). It knows
 * block types, schemas and blocks — nothing of content documents, slugs or variants (Rule 9).
 *
 *   <?= $this->partial('partials/blockEditor', [
 *       'schemas' => $registry->schemas(),   // type => field descriptors
 *       'blocks'  => $blocks,                // the current blocks, in order
 *   ], 'Z77\\Shared') ?>
 *
 * Two modes. FREE (`rows` null): the blocks in order, each card movable and removable, the add
 * bar and one empty `<template data-ce-tpl>` per type for «add». FIXED (`rows`, a blueprint,
 * ADR-044): one card per slot, labelled with the slot, no add / move / remove; a row without
 * slot or without a known type is shown read-only and kept verbatim. The host filters the rows
 * (the page editor's slot mode passes only its one slot).
 *
 * The host loads the look and the script: `content/editor` CSS + JS (module-backend), and — when
 * `documents` is given — `documents/media-field` (module-dms). The hidden input posts the JSON
 * under `name`; every other control of the editor carries no `name`. The host's save validates
 * the posted blocks against the same schemas ({@see \Z77\Shared\Content\BlockSchemaValidator}) —
 * the editor's checks (list bounds, kinds) are the convenience, not the gate (Rule 7).
 *
 * The markup keeps the indentation of the form it was cut from: the content editor's output
 * stayed byte-identical (tests/content-editor-template.php).
 *
 * @var array<string, list<array<string,mixed>>> $schemas  type => field descriptors (ADR-011: key,
 *                                kind text|textarea|url|select|multiselect|date|bool|document|list,
 *                                label, options,
 *                                item, default, min, max, inline, links, accept, public, required).
 *                                A block whose type has none is kept verbatim (unknown)
 * @var array<string,string>|null $types    the add bar's choice, type => label, in that order
 *                                (default: every type of `schemas`, label = type); the label also
 *                                heads the type's cards
 * @var array<int,mixed>|null     $blocks   free mode: the current blocks (non-arrays are skipped)
 * @var list<array{slot: array{key: string, label: string}|null, block: array<string,mixed>}>|null $rows
 *                                fixed mode: the rows `Blueprint::arrange()` gives; null = free mode
 * @var string|null               $name     the hidden input's name (default `blocks`)
 * @var array<string,mixed>|null  $actions  the project's `action:` link targets by name, as
 *                                `ContentExtensions::actions()` gives them (the inline hint names
 *                                them); default none
 * @var \Z77\Shared\Content\DocumentReferences|null $documents  the asset store behind `document`
 *                                fields; null = a `document` field is a plain id input
 */

$types     = $types ?? array_combine(array_keys($schemas), array_keys($schemas));
$blocks    = $blocks ?? [];
$rows      = $rows ?? null;
$name      = (string)($name ?? 'blocks');
$actions   = $actions ?? [];
$documents = $documents ?? null;

// Which inline formatting a field allows (descriptor `inline` / `links`, ADR-044),
// as a short hint under the input. No `inline` → nothing to show: plain text.
$ceHint = function (array $f) use ($actions): string {
    $inline = is_array($f['inline'] ?? null) ? $f['inline'] : [];
    if ($inline === []) {
        return '';
    }
    $parts = [];
    if (in_array('bold', $inline, true))   { $parts[] = '**fett**'; }
    if (in_array('italic', $inline, true)) { $parts[] = '*kursiv*'; }
    if (in_array('link', $inline, true)) {
        $targets = (array)($f['links']['targets'] ?? ['page', 'media', 'external', 'mailto']);
        if (array_intersect($targets, ['page', 'media', 'external', 'mailto']) !== []) {
            $parts[] = '[Text](/seite)';
        }
        if (in_array('action', $targets, true)) {
            foreach (array_keys($actions) as $actionName) {
                $parts[] = '[Text](action:' . $actionName . ')';
            }
        }
    }
    if (in_array('break', $inline, true))  { $parts[] = 'Zeilenumbruch'; }
    return '<small class="ce-field__hint">Erlaubt: ' . e(implode(' · ', $parts)) . '</small>';
};

// A `document` field (a DMS document id, media-picker P2b) — THE media field of the asset store
// (`partials/mediaField`, module-dms): thumbnail, «Auswählen …» opens the picker window at the
// store's content root, «Entfernen». Its hidden input carries the editor's data-bf / data-bf-sub
// like any input (no `name`: only the blocks JSON is posted). Inside a row `<template>` the
// field's id is cloned with it; media-field.js gives a clone a fresh id at its click. Without a
// store (`contentDocuments` not declared) the field stays a plain id input below. The picker root
// is asked once, and only when a `document` field renders (the store may create its place then).
$ceDocRoot  = null;
$ceDocument = function (array $f, mixed $value, string $bfAttr) use ($documents, &$ceDocRoot): string {
    $ceDocRoot ??= $documents->pickerRoot();
    $key = (string)($f['key'] ?? '');
    return $this->partial('partials/mediaField', [
        'value'      => is_scalar($value) ? (string)$value : '',
        'label'      => (string)($f['label'] ?? $key),
        'root'       => $ceDocRoot,
        'accept'     => is_string($f['accept'] ?? null) ? $f['accept'] : '',
        'public'     => ($f['public'] ?? true) !== false,
        'required'   => !empty($f['required']),
        'inputAttrs' => [$bfAttr => $key, 'data-bk' => 'document'],
        'class'      => 'ce-media',
    ], 'Z77\\Module\\Dms');
};

// One scalar input (text | textarea | url | select | multiselect | date | bool | document).
// $bfAttr is the data-attribute the editor JS reads ('data-bf' for top-level, 'data-bf-sub'
// inside an object list row). Both are read the same way (editor.js `readValue()`): a bool as
// its checked state, a multiselect as a list, anything else as the input's string.
$ceInput = function (array $f, mixed $value, string $bfAttr) use ($ceHint, $ceDocument, $documents): string {
    $key   = (string)($f['key'] ?? '');
    $kind  = (string)($f['kind'] ?? 'text');
    $label = (string)($f['label'] ?? $key);
    $bf    = $bfAttr . '="' . e($key) . '" data-bk="' . e($kind) . '"';

    if ($kind === 'document' && $documents !== null) {
        return $ceDocument($f, $value, $bfAttr);
    }

    if ($kind === 'textarea') {
        return '<label class="ce-field"><span class="ce-field__label">' . e($label) . '</span>'
            . '<textarea ' . $bf . ' rows="3" spellcheck="false">' . e((string)$value) . '</textarea>' . $ceHint($f) . '</label>';
    }
    if ($kind === 'select') {
        $opts = '';
        foreach ((array)($f['options'] ?? []) as $optVal => $optLabel) {
            $sel = ((string)$optVal === (string)$value) ? ' selected' : '';
            $opts .= '<option value="' . e((string)$optVal) . '"' . $sel . '>' . e((string)$optLabel) . '</option>';
        }
        return '<label class="ce-field"><span class="ce-field__label">' . e($label) . '</span>'
            . '<select ' . $bf . '>' . $opts . '</select></label>';
    }
    if ($kind === 'multiselect') {
        // Many of the options → one `.be-choice` checkbox each (css-backend.md: the selection
        // control). The group carries data-bf / data-bk; editor.js posts the ticked values as a
        // list, in option order. The boxes carry no name and no data-bf of their own.
        $chosen = is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
        $boxes  = '';
        foreach ((array)($f['options'] ?? []) as $optVal => $optLabel) {
            $on     = in_array((string)$optVal, $chosen, true) ? ' checked' : '';
            $boxes .= '<label class="be-choice"><input type="checkbox" class="be-choice__input" value="' . e((string)$optVal) . '"' . $on . '>'
                . '<span class="be-choice__label">' . e((string)$optLabel) . '</span></label>';
        }
        return '<div class="ce-field" ' . $bf . ' role="group" aria-label="' . e($label) . '"><span class="ce-field__label">' . e($label) . '</span>'
            . '<div class="be-form__tag-grid">' . $boxes . '</div></div>';
    }
    if ($kind === 'date') {
        // The browser's date picker posts `Y-m-d` ('' when cleared); the server checks the day.
        return '<label class="ce-field"><span class="ce-field__label">' . e($label) . '</span>'
            . '<input type="date" ' . $bf . ' value="' . e(is_scalar($value) ? (string)$value : '') . '"></label>';
    }
    if ($kind === 'bool') {
        $checked = $value ? ' checked' : '';
        // On/off → the backend switch (css-backend.md: `.be-switch` is the only on/off form).
        return '<label class="be-switch"><input type="checkbox" class="be-switch__input" ' . $bf . $checked . '>'
            . '<span class="be-switch__track"><span class="be-switch__thumb"></span></span>'
            . '<span class="be-switch__label">' . e($label) . '</span></label>';
    }
    // text | url (and any unknown kind) → single-line input. Kind `url` is NOT
    // rendered as type="url": the browser accepts only absolute URLs there and
    // blocks the submit of a site-relative target (`/netzwerk`, `#anchor`) that
    // BlockSchemaValidator::safeUrl() allows. The server is the only check
    // (CE-URL-001); inputmode only brings up the URL keyboard.
    $urlAttr = $kind === 'url' ? ' inputmode="url" spellcheck="false"' : '';
    return '<label class="ce-field"><span class="ce-field__label">' . e($label) . '</span>'
        . '<input type="text"' . $urlAttr . ' ' . $bf . ' value="' . e((string)$value) . '" autocomplete="off">' . $ceHint($f) . '</label>';
};

// One scalar-list row (<input data-bv>, or <textarea data-bv> for `item: textarea`
// — paragraphs) — markup shared by existing rows + the row template the JS clones.
$ceScalarRow = function (string $value = '', string $itemKind = 'text'): string {
    $input = $itemKind === 'textarea'
        ? '<textarea data-bv rows="3" spellcheck="false">' . e($value) . '</textarea>'
        : '<input type="text" data-bv value="' . e($value) . '" autocomplete="off">';
    return '<div class="ce-row" data-ce-row>'
        . $input
        . '<button type="button" class="be-icon-btn be-icon-btn--danger" data-ce-row-remove title="Entfernen">&times;</button>'
        . '</div>';
};

// One object-list row (sub-fields via data-bf-sub). ↑ / ↓ move it among its siblings — the
// order of a gallery's images is the order on the page (media-picker P2b).
$ceObjectRow = function (array $itemSchema, array $values) use ($ceInput): string {
    $fields = '';
    foreach ($itemSchema as $sub) {
        $fields .= $ceInput($sub, $values[$sub['key']] ?? '', 'data-bf-sub');
    }
    return '<div class="ce-row ce-row--object" data-ce-row>'
        . '<div class="ce-row__fields">' . $fields . '</div>'
        . '<div class="ce-row__move">'
        . '<button type="button" class="be-icon-btn" data-ce-row-up title="Nach oben">&uarr;</button>'
        . '<button type="button" class="be-icon-btn" data-ce-row-down title="Nach unten">&darr;</button>'
        . '</div>'
        . '<button type="button" class="be-icon-btn be-icon-btn--danger" data-ce-row-remove title="Entfernen">&times;</button>'
        . '</div>';
};

// One block field (dispatches scalar vs list).
$ceField = function (array $f, array $values) use ($ceInput, $ceScalarRow, $ceObjectRow, $ceHint): string {
    $key  = (string)($f['key'] ?? '');
    $kind = (string)($f['kind'] ?? 'text');

    if ($kind !== 'list') {
        $default = $f['default'] ?? '';
        return $ceInput($f, $values[$key] ?? $default, 'data-bf');
    }

    $item     = $f['item'] ?? 'text';
    $isObject = is_array($item);
    $rowsData = is_array($values[$key] ?? null) ? $values[$key] : [];

    $rowsHtml = '';
    $tpl      = '';
    if ($isObject) {
        foreach ($rowsData as $row) {
            $rowsHtml .= $ceObjectRow($item, is_array($row) ? $row : []);
        }
        $tpl = $ceObjectRow($item, []);
    } else {
        foreach ($rowsData as $row) {
            $rowsHtml .= $ceScalarRow((string)$row, (string)$item);
        }
        $tpl = $ceScalarRow('', (string)$item);
    }

    // min/max (ADR-044): the JS hides "+" at max and "×" at min; the server checks too.
    $limits = '';
    if ((int)($f['min'] ?? 0) > 0) { $limits .= ' data-min="' . (int)$f['min'] . '"'; }
    if ((int)($f['max'] ?? 0) > 0) { $limits .= ' data-max="' . (int)$f['max'] . '"'; }

    return '<div class="ce-field ce-list" data-bf="' . e($key) . '" data-bk="list" data-litem="' . ($isObject ? 'object' : 'scalar') . '"' . $limits . '>'
        . '<span class="ce-field__label">' . e((string)($f['label'] ?? $key)) . '</span>'
        . $ceHint($f)
        . '<div class="ce-list__rows" data-ce-rows>' . $rowsHtml . '</div>'
        . '<template data-ce-row-tpl>' . $tpl . '</template>'
        . '<button type="button" class="be-btn be-btn--ghost be-btn--sm" data-ce-row-add>+ Eintrag</button>'
        . '</div>';
};

// A full block card (header tools + body fields). $values = the block's data.
// With $slot (fixed mode) the card is fixed: slot label, no move/remove tools.
$ceBlock = function (string $type, array $schema, array $values, ?array $slot = null) use ($ceField, $types): string {
    $body = '';
    foreach ($schema as $f) {
        $body .= $ceField($f, $values);
    }
    $key       = (string)($values['key'] ?? ($slot['key'] ?? ''));
    $keyAtt    = $key !== '' ? ' data-key="' . e($key) . '"' : '';
    $typeLabel = (string)($types[$type] ?? $type);

    if ($slot !== null) {
        return '<div class="ce-block ce-block--slot" data-ce-block data-type="' . e($type) . '"' . $keyAtt . '>'
            . '<header class="ce-block__head">'
            . '<span class="ce-block__slot">' . e($slot['label']) . '</span>'
            . '<span class="ce-block__type">' . e($typeLabel) . '</span>'
            . '</header>'
            . '<div class="ce-block__body">' . $body . '</div>'
            . '</div>';
    }

    return '<div class="ce-block" data-ce-block data-type="' . e($type) . '"' . $keyAtt . '>'
        . '<header class="ce-block__head">'
        . '<span class="ce-block__type">' . e($typeLabel) . '</span>'
        . '<div class="ce-block__tools">'
        . '<button type="button" class="be-icon-btn" data-ce-up title="Nach oben">&uarr;</button>'
        . '<button type="button" class="be-icon-btn" data-ce-down title="Nach unten">&darr;</button>'
        . '<button type="button" class="be-icon-btn be-icon-btn--danger" data-ce-remove title="Block entfernen">&times;</button>'
        . '</div></header>'
        . '<div class="ce-block__body">' . $body . '</div>'
        . '</div>';
};

// An unknown-type block (no schema): keep its data verbatim so editing other
// blocks never drops it. JS reads data-ce-raw instead of fields.
// In fixed mode ($orphan) it is a block outside the structure: shown read-only,
// kept on save from the STORED blocks (the host never takes it from the post).
$ceUnknownBlock = function (array $block, bool $orphan = false): string {
    $type  = (string)($block['type'] ?? '?');
    $json  = json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tools = $orphan ? '' : '<div class="ce-block__tools">'
        . '<button type="button" class="be-icon-btn be-icon-btn--danger" data-ce-remove title="Block entfernen">&times;</button>'
        . '</div>';
    return '<div class="ce-block ce-block--unknown" data-ce-block data-type="' . e($type) . '" data-ce-raw="' . e($json) . '">'
        . '<header class="ce-block__head">'
        . '<span class="ce-block__type">' . e($type) . ($orphan ? ' (nicht in der Struktur — bleibt erhalten)' : ' (unbekannt)') . '</span>'
        . $tools . '</header>'
        . '<div class="ce-block__body"><pre class="ce-block__raw">' . e((string)$json) . '</pre></div>'
        . '</div>';
};
?>
            <div class="ce<?= $rows !== null ? ' ce--locked' : '' ?>" data-ce-editor>
                <input type="hidden" name="<?= e($name) ?>" data-ce-json>

                <div class="ce__blocks" data-ce-blocks>
                    <?php if ($rows !== null):
                        foreach ($rows as $row):
                            $type = (string)($row['block']['type'] ?? '');
                            if ($row['slot'] !== null && isset($schemas[$type])):
                                echo $ceBlock($type, $schemas[$type], $row['block'], $row['slot']);
                            else:
                                echo $ceUnknownBlock($row['block'], true);
                            endif;
                        endforeach;
                    else:
                    foreach ($blocks as $block):
                        if (!is_array($block)) { continue; }
                        $type = (string)($block['type'] ?? '');
                        if ($type !== '' && isset($schemas[$type])):
                            echo $ceBlock($type, $schemas[$type], $block);
                        else:
                            echo $ceUnknownBlock($block);
                        endif;
                    endforeach;
                    endif; ?>
                </div>

                <?php if ($rows === null): ?>
                <p class="ce__empty" data-ce-empty<?= $blocks !== [] ? ' hidden' : '' ?>>
                    Noch keine Blöcke. Wähle einen Typ und füge ihn hinzu.
                </p>

                <div class="ce-add">
                    <select class="ce-add__type" data-ce-add-type aria-label="Block-Typ">
                        <?php foreach ($types as $t => $tLabel): ?>
                        <option value="<?= e((string)$t) ?>"><?= e((string)$tLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="be-btn be-btn--ghost" data-ce-add>+ Block hinzufügen</button>
                </div>
                <?php endif; ?>

                <details class="ce-preview">
                    <summary>JSON-Vorschau</summary>
                    <pre data-ce-preview></pre>
                </details>

                <?php if ($rows === null): ?>
                <!-- Empty per-type block templates the editor JS clones on "add". -->
                <div data-ce-templates hidden>
                    <?php foreach ($schemas as $type => $schema): ?>
                    <template data-ce-tpl="<?= e($type) ?>"><?= $ceBlock($type, $schema, []) ?></template>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
