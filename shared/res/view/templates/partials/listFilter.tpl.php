<?php
/**
 * A FILTER of a standard list in the toolbar (backend-screen.md §4 table rule 6, owner 2026-12-08;
 * ui-patterns K1): one single select over a list EXTRA — «Aktive ▾», «Rolle ▾». Generic: it knows
 * a list's state, not contacts or roles (Rule 9) — any list that declares the extra uses it.
 *
 * Built on the shared tree picker (`partials/treePicker`) with a FLAT node list, so every filter
 * of the toolbar looks alike — a long tree («Gruppe ▾») IS a tree picker. Every option is a LINK
 * to the list built with `ListState::query()`: the address carries the filter, the definition
 * validates it ({@see \Z77\Shared\Listing\ListDefinition::read()}), the other state (column
 * search, sort) travels along and the page starts at 1 again. No form field of the list's search
 * form (`partials/listFind` already posts the extras as hidden fields), no script of its own.
 *
 * The extra's DEFAULT is the picker's «all» entry and the field's value at rest; «×» leads back to
 * it — for the active-state filter that is «Aktive» (table rule 6: it starts there), for a role
 * filter «Alle». The other options follow in the given order.
 *
 * A TREE of options («Gruppe ▾» of the contact list, ui-patterns K4): `$parents` names each
 * option's parent option — the picker then shows the levels (indent, path, one level at a time).
 * The options stay in TREE ORDER (a parent before its children); what a chosen node includes (its
 * sub-nodes) is the list's own rule, not the filter's.
 *
 * The toolbar stands outside the list's fetch region: the links are built when the PAGE loads, so
 * a filter chosen after a column search that only reloaded the region drops that search (the
 * article list's group picker behaves the same — listing.md).
 *
 * A kernel partial, namespace `Z77\Shared`; the look is module-backend's `_tree-picker.scss`.
 *
 * @var \Z77\Shared\Listing\ListState $state
 * @var string $key                     the extra the filter sets (declared by the list definition)
 * @var string $label                   the field's muted label, e.g. «Status», «Rolle»
 * @var array<string, string> $options  value → label; MUST hold the extra's default
 * @var string $action                  the list URL the links point at
 * @var string|null $id                 DOM id — optional, default `{list id}-{key}-filter`
 * @var array<string, string|null> $parents  optional: value → its parent's value (null = a root) — a tree
 */
if (!isset($state, $key, $options, $action) || $options === []) { return; }
$default = $state->definition->extraDefault($key);
$current = $state->extra($key);
$byValue = [];
foreach ($options as $value => $text) {
    $byValue[(string) $value] = (string) $text;   // PHP turns a numeric-string key into an int
}
$parents = $parents ?? [];
if (!isset($byValue[$default])) {
    throw new \InvalidArgumentException("The filter '{$key}' needs an option for its default '{$default}'");
}
$nodes = [];
foreach ($byValue as $value => $text) {
    if ($value !== $default) {
        $parent  = $parents[$value] ?? null;
        $nodes[] = ['id' => $value, 'parent' => $parent === null ? null : (string) $parent, 'name' => $text];
    }
}
if ($nodes === []) { return; }
?>
<?= $this->partial('partials/treePicker', [
    'id'       => $id ?? ($state->definition->id . '-' . $key . '-filter'),
    'label'    => $label ?? '',
    'allLabel' => $byValue[$default],
    'nodes'    => $nodes,
    'value'    => $current === $default ? null : $current,
    'href'     => static fn(int|string|null $value): string => rtrim($action . '?' . $state->query([$key => $value === null ? $default : (string) $value]), '?'),
    'labels'   => ['level' => '%d weitere', 'clear' => 'Zurück auf «' . $byValue[$default] . '»'],
], 'Z77\Shared') ?>
