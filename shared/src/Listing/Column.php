<?php

namespace Z77\Shared\Listing;

/**
 * One column of a standard backend list (listing.md, owner 2026-10-08:
 * «ein Standard, der den gleichen Code dafür verwenden kann»): its title,
 * its grid track, whether it SORTS (a sort key the repository maps to an
 * ORDER BY) and whether it SEARCHES (a field name in the address, parsed
 * strictly — an unreadable value marks the field invalid and does not
 * narrow the list, so a typo never looks like «nothing found»).
 *
 * Four shapes:
 *
 *   - {@see search()} — a column that searches (a click on its cells): the title sorts when it
 *     has a sort key, the field `f_…` belongs to the list's GET form;
 *   - {@see plain()}  — a title only, sorting optional, no search;
 *   - {@see slot()}   — a cell without a title (the state icon, a checkbox,
 *     a row action), an `aria-label` for the reader;
 *   - {@see checkAll()} — the slot of a SELECTION: its head is the checkbox
 *     «alle» that ticks every row checkbox of the named form at once (core.js
 *     «check all», owner 2026-11-16 — the Kreditorenjournal; the DMS has its
 *     own buttons). Display only: the server judges every ticked row again.
 *
 * `priority` is the drop stage of `.be-list__table--drop` (css-backend.md
 * LIST-DROP-STAGES-001): '3' leaves first on a narrow screen, '2' next,
 * null stays. The list computes its three track lists from the columns
 * ({@see ListDefinition::tracks()}), so a stage can never drift from them.
 *
 * `numeric` right-aligns the column (head `.be-list__col--num`, the template's cells
 * `.be-list__cell--num`) — ONLY for a figure one calculates with: an amount, a quantity, a
 * count, a rate. A number that names something («Nr.», «Re-Nr.», «Kd-Nr.», a position) stays
 * left like an account or article number (LIST-ALIGN-001, owner 2026-12-22).
 *
 * `id` names the column for the column chooser «Spalten» (listing.md, table rule 7,
 * list-columns-bauplan): a search column's id is its key (`f_date`), a plain column may
 * be given one (`id: 'settled'` — never `f_…`, that is a search key's shape); a slot has
 * none. `fixed` keeps a titled column always shown (the column that identifies the row —
 * the name, the number of a document). A column is CHOOSABLE when it has an id, is no slot
 * and is not fixed ({@see isChoosable()}); the user's choice stores the ids it hides.
 *
 * `offByDefault` (owner 2026-12-09, the first users the contact list's «Gruppen» and the
 * «Kd-Nr.» a role module contributes) makes a choosable column part of the list but NOT of its
 * default set: without a stored choice it is hidden, «Spalten» offers it unticked, and a user who
 * ticks it has it stored as SHOWN (`UserPreferences` `list_columns_shown`) — the hidden-only
 * storage would otherwise show it to every user who chose anything before it existed.
 */
final class Column
{
    private const KEY = '/^f_[a-z][a-z0-9_]*$/';

    /** The shape of a column id — what the chooser's endpoint accepts and stores. */
    public const ID = '/^[a-z][a-z0-9_]{0,39}$/';

    private function __construct(
        public readonly ?string $key,
        public readonly string $label,
        public readonly ?string $sort,
        public readonly string $width,
        public readonly bool $numeric,
        public readonly ?string $priority,
        public readonly ?\Closure $parser,
        public readonly ?string $inputMode,
        public readonly bool $descendingFirst,
        public readonly ?string $ariaLabel,
        public readonly ?string $checkForm = null,
        public readonly ?string $id = null,
        public readonly bool $fixed = false,
        public readonly bool $offByDefault = false,
    ) {
        if ($key !== null && !preg_match(self::KEY, $key)) {
            throw new \InvalidArgumentException("A search field is named f_<name> — '{$key}' is not");
        }
        if ($id !== null && !preg_match(self::ID, $id)) {
            throw new \InvalidArgumentException("A column id is [a-z][a-z0-9_], at most 40 characters — '{$id}' is not");
        }
        if ($priority !== null && !in_array($priority, ['2', '3'], true)) {
            throw new \InvalidArgumentException("A drop priority is '2' or '3' — '{$priority}' is not");
        }
        if (trim($width) === '') {
            throw new \InvalidArgumentException('A column needs a grid track');
        }
        if ($offByDefault && ($id === null || $fixed)) {
            throw new \InvalidArgumentException("A column off by default must be choosable — an id, not fixed ('{$label}' is not)");
        }
    }

    /**
     * A column that searches — and sorts when $sort is given. $parser reads
     * the typed value ({@see Parsers}); null keeps the text as typed. The
     * sort's FIRST direction: descending for numbers, dates and amounts
     * (newest / largest first), ascending for names. Its chooser id is its key;
     * `fixed: true` keeps it always shown, `offByDefault: true` leaves it out of the default set.
     */
    public static function search(string $key, string $label, string $width, ?string $sort = null, ?\Closure $parser = null, bool $numeric = false, ?string $priority = null, bool $descendingFirst = false, ?string $inputMode = null, bool $fixed = false, bool $offByDefault = false): self
    {
        return new self($key, $label, $sort, $width, $numeric, $priority, $parser, $inputMode, $descendingFirst, null, null, $key, $fixed, $offByDefault);
    }

    /**
     * A column with a title, sorting optional, no search. `id` makes it known to the
     * column chooser (not `f_…` — that is a search key's shape); `fixed: true` keeps it
     * always shown, `offByDefault: true` leaves it out of the default set.
     */
    public static function plain(string $label, string $width, ?string $sort = null, bool $numeric = false, ?string $priority = null, bool $descendingFirst = false, ?string $id = null, bool $fixed = false, bool $offByDefault = false): self
    {
        if ($id !== null && str_starts_with($id, 'f_')) {
            throw new \InvalidArgumentException("A plain column's id is not shaped like a search field — '{$id}' is");
        }

        return new self(null, $label, $sort, $width, $numeric, $priority, null, null, $descendingFirst, null, null, $id, $fixed, $offByDefault);
    }

    /** A cell without a title — the state icon, a checkbox, a row action. */
    public static function slot(string $ariaLabel, string $width = '2rem', ?string $priority = null): self
    {
        return new self(null, '', null, $width, false, $priority, null, null, false, $ariaLabel);
    }

    /**
     * The checkbox column of a selection: the head carries «alle» for the rows whose checkboxes
     * belong to the form $form (`form="$form"`); the rows render their own checkbox.
     */
    public static function checkAll(string $form, string $ariaLabel = 'Auswahl', string $width = '2rem'): self
    {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $form)) {
            throw new \InvalidArgumentException("A selection form id is kebab-case — '{$form}' is not");
        }

        return new self(null, '', null, $width, false, null, null, null, false, $ariaLabel, $form);
    }

    public function isSearchable(): bool
    {
        return $this->key !== null;
    }

    public function isSortable(): bool
    {
        return $this->sort !== null;
    }

    public function isSlot(): bool
    {
        return $this->ariaLabel !== null;
    }

    /** The user may hide it in «Spalten»: it has an id, is no slot and is not fixed. */
    public function isChoosable(): bool
    {
        return $this->id !== null && !$this->isSlot() && !$this->fixed;
    }
}
