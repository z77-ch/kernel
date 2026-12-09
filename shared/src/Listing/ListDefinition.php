<?php

namespace Z77\Shared\Listing;

use Z77\Core\Http\RequestMode;

/**
 * A standard backend list, declared once (listing.md, owner 2026-10-08):
 * its columns, the default sort, the page size, and the EXTRA keys the
 * address carries beside the columns (a view, a scope flag). From it the
 * list reads its state out of the query ({@see read()}), computes its grid
 * tracks per drop stage ({@see tracks()}) and names its form, its inputs
 * and its fetch region — so a template renders the head and the search
 * form with the kernel's partials (`partials/listHead`, `partials/listFind`)
 * and writes only its rows.
 *
 * The reserved keys `sort`, `dir` and `page` are the list's own; a column
 * key is `f_…`; an extra is anything else, with its allowed values — the
 * first is the default (`'view' => ['open', 'overdue', 'all']`, a flag
 * `'all' => ['', '1']`) — or, for a value no list can enumerate (an id that
 * narrows the list to one run, a batch), a PATTERN: a regular expression the
 * value must match, the default '' = not narrowed (`'batch' =>
 * '/^[0-9a-f]{32}$/'`, owner 2026-10-23). Anything else is the default.
 *
 * The user's column choice («Spalten», table rule 7) is a reduced COPY
 * ({@see withHidden()}, built by `ColumnChoice::apply()`): every method below
 * answers for the columns it still shows, {@see declared()} for all of them.
 * A column declared `offByDefault` is left out of the DEFAULT set already: the
 * definition as constructed hides it, a choice shows it only when it names it.
 */
final class ListDefinition
{
    public const RESERVED = ['sort', 'dir', 'page'];

    /** Longest search value kept — what is kept is what is searched. */
    public const VALUE_LENGTH = 80;

    /** @var list<Column> */
    private array $columns;

    /** @var array<string, Column> search key → column */
    private array $byKey = [];

    /** @var array<string, bool> sort key → descending first */
    private array $sorts = [];

    /** @var array<string, list<string>|string> extra key → allowed values (the first is the default) or a pattern (default '') */
    private array $extras;

    /** @var list<Column> every declared column — what the chooser lists ({@see declared()}) */
    private array $declared;

    /** @var array<string, true> the choosable column ids this copy leaves out ({@see withHidden()}) */
    private array $hidden = [];

    /** The user's column choice is applied — even one that hides nothing ({@see isChosen()}). */
    private bool $chosen = false;

    /** @var array<string, bool> every declared sort key → its first direction (descending) — a copy keeps the default sort's */
    private array $declaredSorts = [];

    /**
     * @param string $id       the list's name — the id of its search form, the prefix of its inputs (`{id}-{key}`), its fetch region (`{id}-list`)
     * @param list<Column> $columns
     * @param array<string, list<string>|string> $extras allowed values, or a regex for a free value
     */
    public function __construct(
        public readonly string $id,
        array $columns,
        public readonly string $defaultSort,
        public readonly int $pageSize,
        array $extras = [],
    ) {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $id)) {
            throw new \InvalidArgumentException("A list id is kebab-case — '{$id}' is not");
        }
        if ($pageSize < 1) {
            throw new \InvalidArgumentException('A page holds at least one row');
        }
        $this->columns = array_values($columns);
        $ids = [];
        foreach ($this->columns as $column) {
            if (!$column instanceof Column) {
                throw new \InvalidArgumentException('A list is made of Column objects');
            }
            if ($column->id !== null) {
                if (isset($ids[$column->id])) {
                    throw new \InvalidArgumentException("Column id '{$column->id}' is declared twice");
                }
                $ids[$column->id] = true;
            }
            if ($column->key !== null) {
                if (isset($this->byKey[$column->key])) {
                    throw new \InvalidArgumentException("Search field '{$column->key}' is declared twice");
                }
                $this->byKey[$column->key] = $column;
            }
            if ($column->sort !== null) {
                if (isset($this->sorts[$column->sort])) {
                    throw new \InvalidArgumentException("Sort '{$column->sort}' is declared twice");
                }
                $this->sorts[$column->sort] = $column->descendingFirst;
            }
        }
        if (!isset($this->sorts[$defaultSort])) {
            throw new \InvalidArgumentException("The default sort '{$defaultSort}' is no column's sort");
        }
        foreach ($extras as $key => $allowed) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]*$/', $key) || in_array($key, self::RESERVED, true) || str_starts_with($key, 'f_')) {
                throw new \InvalidArgumentException("'{$key}' cannot be an extra key — reserved or shaped like a search field");
            }
            if (is_string($allowed)) {
                if (@preg_match($allowed, '') === false || preg_match($allowed, '') === 1) {
                    throw new \InvalidArgumentException("Extra '{$key}' names a pattern that is a valid regex and does not match '' (the default)");
                }
                continue;
            }
            if (!is_array($allowed) || $allowed === [] || array_filter($allowed, static fn($v) => !is_string($v)) !== []) {
                throw new \InvalidArgumentException("Extra '{$key}' names its allowed values, the first being the default");
            }
        }
        // A column id names a field of the address when the chooser hides the column
        // (ColumnChoice::returnPath() drops it) — it must never be an extra's key or a reserved one,
        // or hiding the column would drop the list's filter or its page (list-columns-bauplan C2).
        foreach (array_keys($ids) as $id) {
            if (isset($extras[$id]) || in_array($id, self::RESERVED, true)) {
                throw new \InvalidArgumentException("Column id '{$id}' is an extra's or a reserved key of list '{$this->id}'");
            }
        }
        $this->extras        = $extras;
        $this->declared      = $this->columns;
        $this->declaredSorts = $this->sorts;
        // The default set leaves out the columns declared off by default (Column::$offByDefault).
        $off = [];
        foreach ($this->declared as $column) {
            if ($column->offByDefault) {
                $off[(string) $column->id] = true;
            }
        }
        if ($off !== []) {
            $this->hide($off);
        }
    }

    /** @return list<Column> the columns this list renders — without the ones the user's choice hides */
    public function columns(): array
    {
        return $this->columns;
    }

    /** @return list<Column> every declared column, hidden or not — the column chooser lists them */
    public function declared(): array
    {
        return $this->declared;
    }

    /**
     * A copy without the CHOOSABLE columns named in $ids (the user's column choice, listing.md,
     * table rule 7): `columns()`, `searchKeys()`, `sorts()`, `tracks()` and `read()` follow, so a
     * hidden column's head, search, sort and track are gone together and its search value and
     * sort are not read. An id the list does not know (a removed or renamed column) and the id of
     * a fixed column (a hand-made POST) are ignored. The DEFAULT sort stays valid even when its
     * column is hidden — the list keeps its order. The copy is {@see isChosen()} even when $ids
     * hides nothing: a stored choice switches the early drop stages off (list-columns-bauplan §3).
     *
     * A column declared `offByDefault` stays hidden unless $shown names it (and $ids does not) —
     * the user's ticks of such columns are stored as shown, not as hidden ($shown names nothing
     * else: an id of a column in the default set is ignored there).
     *
     * @param list<string> $ids   the hidden ids of the stored choice
     * @param list<string> $shown the ids of columns off by default the choice shows
     */
    public function withHidden(array $ids, array $shown = []): self
    {
        $hidden = [];
        foreach ($this->declared as $column) {
            if (!$column->isChoosable()) {
                continue;
            }
            if (in_array($column->id, $ids, true) || ($column->offByDefault && !in_array($column->id, $shown, true))) {
                $hidden[(string) $column->id] = true;
            }
        }
        $copy         = clone $this;
        $copy->chosen = true;
        $copy->hide($hidden);

        return $copy;
    }

    /**
     * Leaves out the columns named in $hidden: `columns()`, `byKey`, `sorts` follow the declared
     * columns that stay; the DEFAULT sort is kept even when its column is gone (the constructor
     * guarantees it is declared, every copy keeps it).
     *
     * @param array<string, true> $hidden
     */
    private function hide(array $hidden): void
    {
        $this->hidden  = $hidden;
        $this->columns = array_values(array_filter($this->declared, static fn(Column $c) => $c->id === null || !isset($hidden[$c->id])));
        $this->byKey   = [];
        $this->sorts   = [];
        foreach ($this->columns as $column) {
            if ($column->key !== null) {
                $this->byKey[$column->key] = $column;
            }
            if ($column->sort !== null) {
                $this->sorts[$column->sort] = $column->descendingFirst;
            }
        }
        if (!isset($this->sorts[$this->defaultSort])) {
            $this->sorts[$this->defaultSort] = $this->declaredSorts[$this->defaultSort];
        }
    }

    /**
     * Whether the cell of column $id is rendered — false only for a column the user's choice
     * hides, or one off by default that no choice shows. An id the list does not declare answers
     * true: a typo in a row template shows a cell too many (visible at once), never hides one.
     */
    public function shows(string $id): bool
    {
        return !isset($this->hidden[$id]);
    }

    /** The user's column choice is applied (a stored choice, even one hiding nothing). */
    public function isChosen(): bool
    {
        return $this->chosen;
    }

    public function column(string $key): Column
    {
        return $this->byKey[$key] ?? throw new \InvalidArgumentException("No search field '{$key}' on list '{$this->id}'");
    }

    /** @return list<string> the search field keys, in column order */
    public function searchKeys(): array
    {
        return array_keys($this->byKey);
    }

    /** @return list<string> */
    public function sorts(): array
    {
        return array_keys($this->sorts);
    }

    public function descendingFirst(string $sort): bool
    {
        return $this->sorts[$sort] ?? false;
    }

    /** @return array<string, list<string>|string> */
    public function extras(): array
    {
        return $this->extras;
    }

    public function extraDefault(string $key): string
    {
        if (!isset($this->extras[$key])) {
            throw new \InvalidArgumentException("No extra '{$key}' on list '{$this->id}'");
        }

        return is_string($this->extras[$key]) ? '' : $this->extras[$key][0];
    }

    /** Whether $value is one $key accepts — an allowed value, or a match of its pattern. */
    public function acceptsExtra(string $key, mixed $value): bool
    {
        $allowed = $this->extras[$key] ?? null;
        if (!is_string($value) || $allowed === null) {
            return false;
        }

        return is_string($allowed) ? ($value === '' || preg_match($allowed, $value) === 1) : in_array($value, $allowed, true);
    }

    /** @return list<string> every key the address may carry — what a controller reads */
    public function queryKeys(): array
    {
        return array_merge($this->searchKeys(), array_keys($this->extras), self::RESERVED);
    }

    public function inputId(string $key): string
    {
        return $this->id . '-' . $key;
    }

    public function region(): string
    {
        return $this->id . '-list';
    }

    /**
     * The grid tracks per drop stage (css-backend.md LIST-DROP-STAGES-001):
     * every column; without priority 3; without 3 and 2.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function tracks(): array
    {
        $at = fn(array $dropped): string => implode(' ', array_map(
            static fn(Column $c) => $c->width,
            array_filter($this->columns, static fn(Column $c) => !in_array($c->priority, $dropped, true))
        ));

        return [$at([]), $at(['3']), $at(['3', '2'])];
    }

    /** The `style` of `.be-list__table` — the three track lists as custom properties. */
    public function style(): string
    {
        [$all, $sm, $xs] = $this->tracks();

        return "--be-list-cols: {$all}; --be-list-cols-sm: {$sm}; --be-list-cols-xs: {$xs}";
    }

    /**
     * The state out of the query (`$_GET` shaped): an unknown sort falls
     * back to the default, an unknown direction to the sort's first, the
     * page to 1, an extra outside its values (or its pattern) to its default; every search
     * value trimmed, cut to {@see VALUE_LENGTH} and parsed by its column.
     *
     * @param array<string, mixed> $query
     */
    public function read(array $query): ListState
    {
        $sort = is_string($query['sort'] ?? null) && isset($this->sorts[$query['sort']]) ? $query['sort'] : $this->defaultSort;
        $dir  = $query['dir'] ?? null;
        $descending = $dir === 'asc' ? false : ($dir === 'desc' ? true : $this->sorts[$sort]);
        $page = max(1, (int) ($query['page'] ?? 1));

        $values = $parsed = $invalid = [];
        foreach ($this->byKey as $key => $column) {
            $value = is_string($query[$key] ?? null) ? trim($query[$key]) : '';
            if ($value === '') {
                continue;
            }
            $value        = mb_substr($value, 0, self::VALUE_LENGTH);
            $values[$key] = $value;
            $result       = $column->parser === null ? $value : ($column->parser)($value);
            if ($result === null) {
                $invalid[$key] = true;
            } else {
                $parsed[$key] = $result;
            }
        }
        $extras = [];
        foreach (array_keys($this->extras) as $key) {
            $value        = $query[$key] ?? null;
            $extras[$key] = $this->acceptsExtra($key, $value) ? $value : $this->extraDefault($key);
        }

        return new ListState($this, $sort, $descending, $page, $values, $parsed, $invalid, $extras);
    }

    /**
     * The state out of a request — every key of {@see queryKeys()} through
     * `getGetParameter()` (Rule 4: HTTP input through `Request` only).
     */
    public function readRequest(object $request): ListState
    {
        $query = [];
        foreach ($this->queryKeys() as $key) {
            $query[$key] = $request->getGetParameter($key);
        }

        return $this->read($query);
    }

    /**
     * Whether the list is asked for ALONE — a fetch of its region (sort,
     * page, search — core.js «fetch regions»): the action then leaves the
     * page's other slots (a toolbar) out.
     */
    public static function isFetch(object $request): bool
    {
        return method_exists($request, 'getMode') && $request->getMode() === RequestMode::Fetch;
    }
}
