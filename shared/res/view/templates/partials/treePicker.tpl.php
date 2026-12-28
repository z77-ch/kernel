<?php
/**
 * Tree picker — a FILTER over a long tree, as a FIELD in the toolbar (first user: the product
 * group of the article list, owner 2026-10-18; css-backend.md «buttons, tabs, switch»). Generic:
 * it knows nodes, not product groups (Rule 9). The choice is a LINK per node, built by the
 * caller (`$href`) — the address carries the filter, the server validates it, the script never
 * decides anything (Rule 7).
 *
 * The field: a muted label, the chosen node's path shortened («Handelswaren › … › SD-Cards»,
 * the full path as `title`), a caret; «×» (a link to `$href(null)`) clears the filter.
 *
 * Inside a fetch region (the article picker's window, 2026-10-19) every choice reloads only that
 * region: «×» and the fallback list's links carry `data-fetch-region-link` (inert outside a
 * region), core.js marks the popover's links the same way. core.js enhances a picker in fetched
 * content through `wire()` (a window, a popup, a swapped region).
 *
 * Without JavaScript the field is the `<summary>` of a `<details>` whose panel lists every node
 * as an indented link («all» first) — it works as it is. core.js «tree picker» enhances it: it
 * reads the JSON data island `script[data-tree-picker-data]` (never HTML strings) and replaces
 * the list by a popover with a search over all levels and ONE level at a time.
 *
 * FORM FIELD (opt-in, `$name` given; first user: «Verweis» of a navigation entry, owner
 * 2026-12-18): the same field and popover, but a choice SETS a value instead of following a link.
 * The value lives in a plain `<select name="$name">` — every choosable node as an option (its
 * full path), «$allLabel» as the empty value — which is the whole control without JavaScript.
 * core.js hides that select, shows the field (rendered `hidden`) and writes the chosen id into
 * the select (a `change` event follows, so a script that listens to the select keeps working);
 * the form posts the select as before and the server validates the id as before (Rule 7). The
 * visible label belongs to the form (its `<label>` or section) — `$label` names the select and
 * the popover for a screen reader only.
 *
 * A node with `pick: false` only GROUPS (a menu without an address, an area): it stands in the
 * path, opens with «›» and is found by the search, but it is not choosable — no link, no option.
 *
 * Further field options (added 2026-12-18 for the article window's «Warengruppe» and the group
 * window's «Übergeordnete Gruppe», which post `0` for «none» and have a `<label for>` and field
 * errors): `$emptyValue` is the value of the «$allLabel» option; `$required` = the empty value is
 * no choice (the server refuses it) — it stays the select's placeholder, but the popover has no
 * «all» row and there is no «×»; `$selectId` puts the id on the select, so the form's
 * `<label for>` and «n Fehler» reach the field (core.js sends their click to the field);
 * `$invalid` marks the select `aria-invalid` (the field draws the error border); `$selectAttrs` are
 * further attributes of the select — the `form` of a field that stands outside its form, a
 * `data-help-key` (2026-12-20, the newsletter's «Gruppe»). The field itself carries the id
 * `{$id}-field`, so a fetch region that follows the select gives the focus back to it.
 *
 * A kernel partial, namespace `Z77\Shared`; the classes are module-backend's `_tree-picker.scss`.
 *
 * @var string $id         DOM id of the picker (unique on the page)
 * @var string $label      the field's label, e.g. «Warengruppe»
 * @var string $allLabel   the entry for «no filter», e.g. «Alle Warengruppen» (field: «no value»)
 * @var list<array{id: int|string, parent: int|string|null, name: string, count?: int, note?: string, pick?: bool, attrs?: array<string, string>}> $nodes
 *                         every node in TREE ORDER (a parent before its children); `count` = what
 *                         the node holds incl. its sub-nodes; `note` = a muted suffix («inaktiv»);
 *                         `pick` = false for a node that only groups (default true); `attrs` =
 *                         field only: further `data-*` attributes of the node's `<option>`, name →
 *                         value (opt-in, 2026-12-28: the Drive's upload target names each folder's
 *                         image type — `data-upload-image`, UPLOAD-IMAGE-001); other names are dropped
 * @var int|string|null $value  the chosen node's id, null = no filter / no value
 * @var callable(int|string|null): string $href  the link of a node (null = no filter) — filter only
 * @var string|null $name      the form field's name — makes the picker a FORM FIELD (no `$href`)
 * @var string $emptyValue     field: the value of «no value» (default '')
 * @var bool $required         field: «no value» is no choice — no «all» row, no «×» (default false)
 * @var string|null $selectId  field: the select's id, for a `<label for>` (default none)
 * @var bool $invalid          field: the select carries `aria-invalid="true"` (default false)
 * @var array<string, string> $selectAttrs  field: further attributes of the select, name → value (default none)
 * @var int|null $allCount     what «all» holds — optional
 * @var array<string, string> $labels  optional overrides of the popover's texts (see $text below)
 */
$name  = isset($name) && $name !== '' ? (string) $name : null;
if (!isset($id, $nodes) || ($name === null && (!isset($href) || $nodes === []))) { return; }
$label    = $label ?? 'Auswahl';
$allLabel = $allLabel ?? 'Alle';
$value    = $value ?? null;
$emptyValue = (string) ($emptyValue ?? '');
$required   = (bool) ($required ?? false);
$selectId   = isset($selectId) && $selectId !== '' ? (string) $selectId : null;
$invalid    = (bool) ($invalid ?? false);
$selectAttr = '';
foreach ($selectAttrs ?? [] as $attr => $attrValue) {
    $selectAttr .= ' ' . e((string) $attr) . '="' . e((string) $attrValue) . '"';
}
$text     = array_merge([
    'search' => 'Suchen …',
    'top'    => 'Alle',
    'allIn'  => 'Alle in «%s»',
    'open'   => 'Untergruppen öffnen',
    'hits'   => '%d Treffer in allen Stufen',
    'max'    => 'die ersten %d Treffer in allen Stufen',
    'none'   => 'Nichts gefunden.',
    'level'  => '%d Einträge',
    'foot'   => '',
    'clear'  => 'Filter aufheben',
], $labels ?? []);

$byId = [];
foreach ($nodes as $node) {
    $byId[(string) $node['id']] = $node;
}
// Names from the root down to $key (a guard against a broken parent chain).
$chain = static function (string $key) use ($byId): array {
    $names = [];
    for ($node = $byId[$key] ?? null, $guard = 64; $node !== null && $guard-- > 0; $node = $node['parent'] === null ? null : ($byId[(string) $node['parent']] ?? null)) {
        array_unshift($names, (string) $node['name']);
    }
    return $names;
};
$canPick = static fn(array $node): bool => ($node['pick'] ?? true) !== false;
// Per-node option attributes (field only): `data-*` names alone, every value escaped.
$optionAttr = static function (array $node): string {
    $html = '';
    foreach ($node['attrs'] ?? [] as $attr => $attrValue) {
        if (preg_match('/\Adata-[a-z0-9-]+\z/', (string) $attr) === 1) {
            $html .= ' ' . $attr . '="' . e((string) $attrValue) . '"';
        }
    }
    return $html;
};
$current = $value !== null && isset($byId[(string) $value]) && $canPick($byId[(string) $value]) ? (string) $value : null;
$path    = $current !== null ? $chain($current) : [];
$up      = match (true) {
    count($path) > 2  => $path[0] . ' › … › ',
    count($path) === 2 => $path[0] . ' › ',
    default           => '',
};

$island = [
    'value' => $current !== null ? $byId[$current]['id'] : null,
    'all'   => $name === null
        ? ['label' => $allLabel, 'href' => $href(null), 'count' => $allCount ?? null]
        : array_filter(['label' => $allLabel, 'value' => $emptyValue !== '' ? $emptyValue : null, 'pick' => $required ? false : null], static fn($v) => $v !== null),
    'nodes' => array_map(static fn(array $n): array => array_filter([
        'id'     => $n['id'],
        'parent' => $n['parent'],
        'name'   => (string) $n['name'],
        'count'  => isset($n['count']) ? (int) $n['count'] : null,
        'note'   => (string) ($n['note'] ?? ''),
        'href'   => $name === null && $canPick($n) ? $href($n['id']) : null,
        'pick'   => $canPick($n) ? null : false,
    ], static fn($v, $k) => $k === 'parent' || ($v !== null && $v !== ''), ARRAY_FILTER_USE_BOTH), $nodes),
    'text'  => $text,
];
$valueHtml = static function () use ($current, $allLabel, $up, $path): string {
    if ($current === null) { return e($allLabel); }
    return ($up !== '' ? '<span class="be-tree-picker__up">' . e($up) . '</span>' : '') . e(end($path));
};
?>
<?php if ($name !== null): ?>
<div class="be-tree-picker be-tree-picker--field" id="<?= e($id) ?>" data-tree-picker data-tree-picker-field>
    <details class="be-tree-picker__details" hidden>
        <summary class="be-tree-picker__field"<?= $path !== [] ? ' title="' . e(implode(' › ', $path)) . '"' : '' ?> id="<?= e($id) ?>-field">
            <span class="be-tree-picker__value"><?= raw($valueHtml()) ?></span>
            <span class="be-caret" aria-hidden="true"></span>
        </summary>
        <div class="be-tree-picker__panel be-tree-picker__fallback" aria-label="<?= e($label) ?>" data-tree-picker-fallback></div>
    </details>
    <?php if (!$required): ?>
    <button type="button" class="be-tree-picker__clear" data-tree-picker-clear title="<?= e($text['clear']) ?>" aria-label="<?= e($label . ': ' . $text['clear']) ?>" hidden>×</button>
    <?php endif; ?>
    <select class="be-tree-picker__select" name="<?= e($name) ?>"<?= $selectId !== null ? ' id="' . e($selectId) . '"' : '' ?> aria-label="<?= e($label) ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?><?= raw($selectAttr) ?> data-tree-picker-select>
        <option value="<?= e($emptyValue) ?>"<?= $current === null ? ' selected' : '' ?>><?= e($allLabel) ?></option>
        <?php foreach ($nodes as $node): if (!$canPick($node)) { continue; } $key = (string) $node['id']; ?>
        <option value="<?= e($key) ?>"<?= $key === $current ? ' selected' : '' ?><?= raw($optionAttr($node)) ?>><?= e(implode(' › ', $chain($key))) ?><?= ($node['note'] ?? '') !== '' ? ' (' . e($node['note']) . ')' : '' ?></option>
        <?php endforeach; ?>
    </select>
    <script type="application/json" data-tree-picker-data><?= json_encode($island, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
</div>
<?php return; endif; ?>
<div class="be-tree-picker" id="<?= e($id) ?>" data-tree-picker>
    <details class="be-tree-picker__details">
        <summary class="be-tree-picker__field"<?= $path !== [] ? ' title="' . e(implode(' › ', $path)) . '"' : '' ?>>
            <span class="be-tree-picker__label"><?= e($label) ?></span>
            <span class="be-tree-picker__value"><?= raw($valueHtml()) ?></span>
            <span class="be-caret" aria-hidden="true"></span>
        </summary>
        <nav class="be-tree-picker__panel be-tree-picker__fallback" aria-label="<?= e($label) ?>" data-tree-picker-fallback>
            <a class="be-tree-picker__link" href="<?= e($href(null)) ?>" data-fetch-region-link<?= $current === null ? ' aria-current="true"' : '' ?>><?= e($allLabel) ?></a>
            <?php foreach ($nodes as $node): $key = (string) $node['id']; $depth = count($chain($key)) - 1; if (!$canPick($node)): ?>
            <span class="be-tree-picker__link" aria-disabled="true" style="--be-tree-picker-depth: <?= $depth ?>" title="<?= e(implode(' › ', $chain($key))) ?>"><?= e((string) $node['name']) ?></span>
            <?php continue; endif; ?>
            <a class="be-tree-picker__link" href="<?= e($href($node['id'])) ?>" data-fetch-region-link style="--be-tree-picker-depth: <?= $depth ?>"<?= $key === $current ? ' aria-current="true"' : '' ?> title="<?= e(implode(' › ', $chain($key))) ?>"><?= e((string) $node['name']) ?><?php if (($node['note'] ?? '') !== ''): ?> <span class="be-tree-picker__note">(<?= e($node['note']) ?>)</span><?php endif; ?><?php if (isset($node['count'])): ?> <span class="be-tree-picker__count"><?= (int) $node['count'] ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
    </details>
    <?php if ($current !== null): ?>
    <a class="be-tree-picker__clear" href="<?= e($href(null)) ?>" data-fetch-region-link title="<?= e($text['clear']) ?>" aria-label="<?= e($label . ': ' . $text['clear']) ?>">×</a>
    <?php endif; ?>
    <script type="application/json" data-tree-picker-data><?= json_encode($island, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
</div>
