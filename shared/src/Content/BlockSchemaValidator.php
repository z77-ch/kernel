<?php

namespace Z77\Shared\Content;

use Z77\Shared\Security\LocalPath;

/**
 * Checks one block's values against its type's field schema (ADR-044):
 * `required`, `maxLength` (scalars), `min` / `max` (lists and multiselects, also
 * per object-list row field), the URL scheme of `kind: url` fields, a `select`
 * value and every `multiselect` value against the field's `options` (keys,
 * compared as strings), a `date` as a real calendar day `Y-m-d` (ADR-062
 * addendum 2026-12-04, point 3), and the SHAPE of
 * `kind: document` fields (a positive integer id — whether that document exists
 * and is public is the renderer's and the picker's business: `shared` knows
 * nothing of the DMS). With a {@see DocumentReferences} (the asset store's answer,
 * declared by its module) a CHANGED id is also asked whether it may stand there —
 * an id in `$storedIds` (already in the saved document) is not asked again. A host whose
 * documents belong to a place passes it as `$area`; the store gets it with the field.
 *
 * Returns messages, it does not throw: the caller (ContentValidator) reports them
 * as form errors. Messages are German — they are shown in the backend editor.
 * {@see faults()} says the same WITH the place (field, list row, sub-field): what
 * `partials/blockEditor` needs to show a refusal at the field.
 *
 * {@see normalize()} is the other half: the values of a checked row in the types
 * the schema stores them as (newsletter source parameters, ADR-062 addendum point 4).
 */
final class BlockSchemaValidator
{
    private const NOT_A_DOCUMENT = 'ist keine gültige Dokument-Nummer.';
    private const NOT_AN_OPTION  = 'ist keine gültige Auswahl.';

    /** @var array<int, true> */
    private array $known;

    /**
     * @param DocumentReferences|null $documents the store's check of a document id (null: shape only)
     * @param list<int>               $storedIds ids the stored document already references — not asked
     * @param array{slug: string, slot: string|null}|null $area the place of the checked block's
     *        documents, as {@see DocumentReferences::refusal()} takes it; null: none
     */
    public function __construct(
        private ?DocumentReferences $documents = null,
        array $storedIds = [],
        private ?array $area = null,
    ) {
        $this->known = array_fill_keys($storedIds, true);
    }

    /**
     * @param array<string, mixed>             $block   {type, key?, ...fields}
     * @param list<array<string, mixed>>        $schema  descriptors from BlockRenderer::schema()
     * @param string                            $context prefix for every message (e.g. the slot label)
     * @return list<string>
     */
    public function errors(array $block, array $schema, string $context = ''): array
    {
        $prefix = $context === '' ? '' : $context . ': ';

        return array_map(static fn(array $fault): string => $prefix . $fault['text'], $this->faults($block, $schema));
    }

    /**
     * The same check with the place of every fault: `field` = the descriptor's key, `row` = the
     * index of a list row and `sub` = the field in an object row (both only where they apply).
     * `message` stands AT the field («Darf nicht leer sein.»), `text` names it for a summary
     * («Titel» darf nicht leer sein.) — {@see errors()} is the list of the texts.
     *
     * @param array<string, mixed>      $block
     * @param list<array<string, mixed>> $schema
     * @return list<array{field: string, row?: int, sub?: string, message: string, text: string}>
     */
    public function faults(array $block, array $schema): array
    {
        $faults = [];
        foreach ($schema as $field) {
            $key   = (string)($field['key'] ?? '');
            $label = (string)($field['label'] ?? $key);
            if ($key === '') {
                continue;
            }
            $value = $block[$key] ?? null;
            $found = ($field['kind'] ?? 'text') === 'list'
                ? $this->listFaults($field, $value)
                : array_map(static fn(string $message): array => ['message' => $message], $this->fieldErrors($field, $value));
            foreach ($found as $fault) {
                $message  = $fault['message'];
                $faults[] = ['field' => $key] + [
                    'message' => mb_strtoupper(mb_substr($message, 0, 1)) . mb_substr($message, 1),
                    'text'    => '«' . $label . '» ' . ($fault['text'] ?? $message),
                ] + $fault;
            }
        }

        return $faults;
    }

    /**
     * Whether an EMPTY value of $field is refused — what the editor marks as required. The same
     * reading as the checks below: `required`, for a list or a multiselect also `min`; a `bool`
     * is never empty.
     */
    public static function isRequired(array $field): bool
    {
        return match ((string)($field['kind'] ?? 'text')) {
            'bool'                => false,
            'list', 'multiselect' => !empty($field['required']) || (int)($field['min'] ?? 0) > 0,
            default               => !empty($field['required']),
        };
    }

    /** @return list<string> */
    private function fieldErrors(array $field, mixed $value): array
    {
        $kind = (string)($field['kind'] ?? 'text');

        if ($kind === 'list') {
            return array_map(static fn(array $fault): string => $fault['text'] ?? $fault['message'], $this->listFaults($field, $value));
        }
        if ($kind === 'bool') {
            return [];
        }
        if ($kind === 'document') {
            return $this->documentErrors($field, $value);
        }
        if ($kind === 'select') {
            return self::selectErrors($field, $value);
        }
        if ($kind === 'multiselect') {
            return self::multiselectErrors($field, $value);
        }
        if ($kind === 'date') {
            return self::dateErrors($field, $value);
        }

        $text = is_scalar($value) ? trim((string)$value) : '';
        $out  = [];

        if (!empty($field['required']) && $text === '') {
            $out[] = 'darf nicht leer sein.';
        }
        $max = (int)($field['maxLength'] ?? 0);
        if ($max > 0 && mb_strlen($text) > $max) {
            $out[] = 'ist zu lang (höchstens ' . $max . ' Zeichen).';
        }
        if ($kind === 'url' && $text !== '' && !$this->safeUrl($text)) {
            $out[] = 'ist keine erlaubte Adresse (/…, #…, http(s)://, mailto:).';
        }

        return $out;
    }

    /**
     * A fault of the list itself has no `row`; one of a row carries it, and a `text` that names it.
     *
     * @return list<array{message: string, text?: string, row?: int, sub?: string}>
     */
    private function listFaults(array $field, mixed $value): array
    {
        $rows  = is_array($value) ? array_values($value) : [];
        $count = count($rows);
        $out   = [];

        $min = (int)($field['min'] ?? 0);
        $max = (int)($field['max'] ?? 0);
        if (!empty($field['required']) && $min < 1) {
            $min = 1;
        }
        if ($count < $min) {
            $out[] = ['message' => 'braucht mindestens ' . $min . ' Einträge.'];
        }
        if ($max > 0 && $count > $max) {
            $out[] = ['message' => 'erlaubt höchstens ' . $max . ' Einträge.'];
        }
        $inRow = static fn(int $i, string $message): array
            => ['row' => $i, 'message' => $message, 'text' => 'Eintrag ' . ($i + 1) . ' ' . $message];

        $item = $field['item'] ?? 'text';
        if (is_array($item)) {
            foreach ($rows as $i => $row) {
                $row = is_array($row) ? $row : [];
                foreach ($item as $sub) {
                    $subKey = (string)($sub['key'] ?? '');
                    foreach ($this->fieldErrors($sub, $row[$subKey] ?? null) as $message) {
                        $out[] = ['row' => $i, 'sub' => $subKey, 'message' => $message,
                            'text' => 'Eintrag ' . ($i + 1) . ', «' . (string)($sub['label'] ?? $subKey) . '» ' . $message];
                    }
                }
            }
        } elseif ($item === 'document') {
            foreach ($rows as $i => $row) {
                $id = self::documentId($row);
                if ($id === null) {
                    $out[] = $inRow($i, self::NOT_A_DOCUMENT);
                } elseif (($refusal = $this->refusal($id, $field)) !== null) {
                    $out[] = $inRow($i, $refusal);
                }
            }
        } else {
            $maxLength = (int)($field['maxLength'] ?? 0);
            foreach ($rows as $i => $row) {
                if ($maxLength > 0 && mb_strlen(trim((string)$row)) > $maxLength) {
                    $out[] = $inRow($i, 'ist zu lang (höchstens ' . $maxLength . ' Zeichen).');
                }
            }
        }

        return $out;
    }

    /**
     * `select`: empty (`''`, no value) unless `required`; else one of the `options` keys.
     *
     * @return list<string>
     */
    private static function selectErrors(array $field, mixed $value): array
    {
        if ($value === null || $value === '') {
            return !empty($field['required']) ? ['darf nicht leer sein.'] : [];
        }

        return self::isOption($field, $value) ? [] : [self::NOT_AN_OPTION];
    }

    /**
     * `multiselect`: a list of `options` keys, each at most once; `required` = at least
     * one, `min` / `max` bound the count like a list's.
     *
     * @return list<string>
     */
    private static function multiselectErrors(array $field, mixed $value): array
    {
        $value ??= [];
        if (!is_array($value) || !array_is_list($value)) {
            return [self::NOT_AN_OPTION];
        }

        $count = count($value);
        $min   = (int)($field['min'] ?? 0);
        $max   = (int)($field['max'] ?? 0);
        $out   = [];
        if ($count === 0 && !empty($field['required'])) {
            $out[] = 'darf nicht leer sein.';
        } elseif ($count < $min) {
            $out[] = 'braucht mindestens ' . $min . ' Einträge.';
        }
        if ($max > 0 && $count > $max) {
            $out[] = 'erlaubt höchstens ' . $max . ' Einträge.';
        }
        foreach ($value as $one) {
            if (!self::isOption($field, $one)) {
                $out[] = 'enthält eine ungültige Auswahl.';

                return $out;
            }
        }
        if (count(array_unique(array_map('strval', $value))) !== $count) {
            $out[] = 'enthält eine Auswahl doppelt.';
        }

        return $out;
    }

    /**
     * `date`: empty unless `required`; else exactly `Y-m-d` and a day the calendar has.
     *
     * @return list<string>
     */
    private static function dateErrors(array $field, mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return !empty($field['required']) ? ['darf nicht leer sein.'] : [];
        }
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return ['ist kein gültiges Datum (JJJJ-MM-TT).'];
        }

        return [];
    }

    /** A value is an option when it is a key of `options` — string or int, compared as a string. */
    private static function isOption(array $field, mixed $value): bool
    {
        $options = is_array($field['options'] ?? null) ? $field['options'] : [];

        return (is_string($value) || is_int($value)) && array_key_exists((string)$value, $options);
    }

    /**
     * The values of $data in the types the schema stores them as (ADR-062 addendum 2026-12-04,
     * point 4 — a newsletter source receives its parameters this way):
     *
     *   text / textarea / url / select / date (and any other kind) → string, `''` when empty
     *   bool → bool · document → int|null ({@see documentId()}) · multiselect → list<string>
     *   list → list: object rows normalised against `item`, scalar items as strings
     *          (`item: document` → ids); a row of the wrong shape is dropped
     *
     * A key missing in $data (or `null`) gets the field's `default`, normalised the same way,
     * else the kind's empty value. Returns the schema's keys only, in schema order. It converts,
     * it does not judge — {@see errors()} first; an option outside `options` passes through.
     *
     * @param list<array<string, mixed>> $schema field descriptors
     * @param array<string, mixed>       $data   the stored row
     * @return array<string, mixed>
     */
    public static function normalize(array $schema, array $data): array
    {
        $out = [];
        foreach ($schema as $field) {
            $key = (string)($field['key'] ?? '');
            if ($key !== '') {
                $out[$key] = self::normalizeValue($field, $data[$key] ?? ($field['default'] ?? null));
            }
        }

        return $out;
    }

    private static function normalizeValue(array $field, mixed $value): mixed
    {
        switch ((string)($field['kind'] ?? 'text')) {
            case 'bool':
                return is_bool($value) ? $value : is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'document':
                return self::documentId($value);
            case 'multiselect':
                return is_array($value) ? array_map('strval', array_values(array_filter($value, 'is_scalar'))) : [];
            case 'list':
                if (!is_array($value)) {
                    return [];
                }
                $item = $field['item'] ?? 'text';
                $rows = [];
                foreach ($value as $row) {
                    if (is_array($item)) {
                        if (is_array($row)) {
                            $rows[] = self::normalize($item, $row);
                        }
                    } elseif ($item === 'document') {
                        if (($id = self::documentId($row)) !== null) {
                            $rows[] = $id;
                        }
                    } elseif (is_scalar($row)) {
                        $rows[] = (string)$row;
                    }
                }

                return $rows;
            default:
                return is_scalar($value) ? (string)$value : '';
        }
    }

    /**
     * The ONE reading of a `document` field value: a positive integer id, stored as
     * an int or as its plain digit string (the block editor serialises every input
     * as a string). Anything else — `0`, a sign, a fraction, blanks, letters, a
     * leading zero, an array — is no id. A renderer resolving the id reads the
     * value through this too, so validator and render agree on what an id is.
     */
    public static function documentId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1) {
            return (int)$value;
        }

        return null;
    }

    /**
     * Shape only: empty is allowed unless `required`; a value must be an id
     * ({@see documentId()}).
     *
     * @return list<string>
     */
    private function documentErrors(array $field, mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return !empty($field['required']) ? ['darf nicht leer sein.'] : [];
        }

        $id = self::documentId($value);
        if ($id === null) {
            return [self::NOT_A_DOCUMENT];
        }
        $refusal = $this->refusal($id, $field);

        return $refusal === null ? [] : [$refusal];
    }

    /** The store's answer for a CHANGED id; a stored one, or no store, is not asked. */
    private function refusal(int $id, array $field): ?string
    {
        if ($this->documents === null || isset($this->known[$id])) {
            return null;
        }
        unset($field['area']); // the save names it, a descriptor cannot

        return $this->documents->refusal($id, $this->area === null ? $field : ['area' => $this->area] + $field);
    }

    /**
     * Every document id the `document` fields of $blocks name (top level, object-list rows and
     * scalar `item: document` lists) — what a save passes as `$storedIds` from the STORED blocks.
     *
     * @param list<array<string, mixed>>                 $blocks
     * @param array<string, list<array<string, mixed>>>  $schemas type ⇒ field descriptors
     * @return list<int>
     */
    public static function documentIds(array $blocks, array $schemas): array
    {
        $ids  = [];
        $walk = static function (array $fields, array $values) use (&$walk, &$ids): void {
            foreach ($fields as $field) {
                $key   = (string)($field['key'] ?? '');
                $kind  = (string)($field['kind'] ?? 'text');
                $value = $values[$key] ?? null;
                if ($kind === 'document' && ($id = self::documentId($value)) !== null) {
                    $ids[] = $id;
                } elseif ($kind === 'list' && is_array($value)) {
                    $item = $field['item'] ?? 'text';
                    foreach ($value as $row) {
                        if (is_array($item) && is_array($row)) {
                            $walk($item, $row);
                        } elseif ($item === 'document' && ($id = self::documentId($row)) !== null) {
                            $ids[] = $id;
                        }
                    }
                }
            }
        };
        foreach ($blocks as $block) {
            if (is_array($block) && isset($schemas[(string)($block['type'] ?? '')])) {
                $walk($schemas[(string)$block['type']], $block);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * $blocks with every `bool` field — top level and inside object-list rows — as a real bool
     * (the reading of {@see normalize()}: a bool stays, a scalar goes through
     * FILTER_VALIDATE_BOOLEAN, anything else is false). What a content save stores: the editor
     * posts true / false, but the server does not take a client's type on trust (Rule 7; FW-13,
     * a list row's switch once arrived as "on"). Only the bools change — every other key and
     * value, a key the post left out and a block without a schema stay as they are.
     *
     * @param list<mixed>                               $blocks
     * @param array<string, list<array<string, mixed>>> $schemas type ⇒ field descriptors
     * @return list<mixed>
     */
    public static function normalizeBools(array $blocks, array $schemas): array
    {
        $walk = static function (array $fields, array $values) use (&$walk): array {
            foreach ($fields as $field) {
                $key  = (string)($field['key'] ?? '');
                $kind = (string)($field['kind'] ?? 'text');
                if ($key === '' || !array_key_exists($key, $values)) {
                    continue;
                }
                if ($kind === 'bool') {
                    $values[$key] = self::normalizeValue($field, $values[$key]);
                } elseif ($kind === 'list' && is_array($field['item'] ?? null) && is_array($values[$key])) {
                    foreach ($values[$key] as $i => $row) {
                        if (is_array($row)) {
                            $values[$key][$i] = $walk($field['item'], $row);
                        }
                    }
                }
            }

            return $values;
        };
        foreach ($blocks as $i => $block) {
            if (is_array($block) && is_string($block['type'] ?? null) && isset($schemas[$block['type']])) {
                $blocks[$i] = $walk($schemas[$block['type']], $block);
            }
        }

        return $blocks;
    }

    /** Same gate as a link target: a LocalPath site path (CONTENT-LOCALPATH-001), an anchor, http(s), mailto. */
    private function safeUrl(string $url): bool
    {
        if ($url[0] === '/') {
            return LocalPath::isLocal($url);
        }
        if ($url[0] === '#') {
            return true;
        }
        $lower = strtolower($url);
        return str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://')
            || str_starts_with($lower, 'mailto:');
    }
}
