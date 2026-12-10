<?php
namespace Z77\Shared\ValueObjects;

use Z77\Shared\Listing\CardList;
use Z77\Shared\Listing\Column;

final class UserPreferences
{
    /**
     * The backend palette of a user who has not picked one: Schwarz-Weiss since 2026-11-26
     * (owner, design-lab handoff step 1; Salbei before, ADR-051 addendum 2026-10-17). A stored
     * palette is kept — note that `toArray()` always writes the palette, so a user who saved any
     * preference carries the default of that day as a stored choice.
     */
    public const DEFAULT_PALETTE = 'schwarzweiss';

    /**
     * The backend font slider's range (FONT-SCALE-LINEAR-001): 85–115 % in 5 % steps, default
     * 100 % in the middle (owner 2026-11-26). The slider multiplies the 16px root once, so 1.15 =
     * every font 15 % larger. A stored value below 0.85 (the 80–120 % range of the same day)
     * clamps to 0.85 on read — no migration.
     */
    public const FONT_SCALE_MIN = 0.85;
    public const FONT_SCALE_MAX = 1.15;

    private string $palette   = self::DEFAULT_PALETTE;
    private bool   $darkMode  = false;
    private float  $fontScale = 1.0;

    /** @var array<string, bool> partial-label overlay per view area (absent = off) */
    private array $partialLabels = [];

    /**
     * @var array<string, bool> page editor switch per view area (absent = off,
     * ADR-045 §4 addendum): markers and pencils on the page only when on
     */
    private array $contentEdit = [];

    /**
     * The column chooser «Spalten» (listing.md, table rule 7): list id → the column ids the user
     * HIDES — deviation-only (Rule 2): no key = no choice (the default set, the drop stages), `[]` =
     * a choice that shows everything. Hidden, not shown, is stored, so a column added later
     * appears for everybody. Inert strings — the list's definition judges them on read
     * (`ListDefinition::withHidden()`).
     *
     * @var array<string, list<string>>
     */
    private array $listColumns = [];

    /**
     * The other half of a column choice: list id → the ids of columns declared OFF BY DEFAULT
     * (`Column::$offByDefault`) the user SHOWS — the deviation of such a column is «shown», so it is
     * stored as shown; hidden-only storage would show a new optional column to every user who chose
     * anything before it existed. Only beside a choice in {@see $listColumns} (no key there = no
     * choice, and nothing here); an empty set is not stored.
     *
     * @var array<string, list<string>>
     */
    private array $listColumnsShown = [];

    /**
     * The card list's folding (`Z77\Shared\Listing\CardList`, owner 2026-12-10, board
     * «Inhalte-Karten» K11): list id → the card keys the user keeps FOLDED — deviation-only (an
     * open card is no entry; a list without a folded card is no key). Inert strings of a checked
     * shape; a card key no longer rendered is simply never asked for.
     *
     * @var array<string, list<string>>
     */
    private array $cardFolds = [];

    /** At most this many lists carry a choice — a further one is refused, nothing is evicted. */
    public const LIST_COLUMNS_MAX_LISTS = 100;

    /** At most this many hidden column ids per list. */
    public const LIST_COLUMNS_MAX_IDS = 40;

    private const LIST_ID   = '/^[a-z][a-z0-9-]{0,63}$/';

    public function __construct(array $data = [])
    {
        $this->palette   = $data['palette']    ?? self::DEFAULT_PALETTE;
        $this->darkMode  = (bool) ($data['dark_mode']  ?? false);
        $this->fontScale = self::clampFontScale((float) ($data['font_scale'] ?? 1.0));

        foreach ((array) ($data['partial_labels'] ?? []) as $viewArea => $on) {
            $this->partialLabels[(string) $viewArea] = (bool) $on;
        }
        foreach ((array) ($data['content_edit'] ?? []) as $viewArea => $on) {
            $this->contentEdit[(string) $viewArea] = (bool) $on;
        }
        // Read leniently: a stored entry of the wrong shape is skipped, never an error on a page.
        foreach ((array) ($data['list_columns'] ?? []) as $listId => $ids) {
            if (count($this->listColumns) >= self::LIST_COLUMNS_MAX_LISTS) {
                break;
            }
            if (is_string($listId) && preg_match(self::LIST_ID, $listId) && is_array($ids)) {
                $this->listColumns[$listId] = array_slice(self::columnIds($ids), 0, self::LIST_COLUMNS_MAX_IDS);
            }
        }
        foreach ((array) ($data['card_folds'] ?? []) as $listId => $cards) {
            if (count($this->cardFolds) >= self::LIST_COLUMNS_MAX_LISTS) {
                break;
            }
            if (is_string($listId) && preg_match(self::LIST_ID, $listId) && is_array($cards)) {
                $keys = array_slice(self::cardKeys($cards), 0, self::LIST_COLUMNS_MAX_IDS);
                if ($keys !== []) {
                    $this->cardFolds[$listId] = $keys;
                }
            }
        }
        foreach ((array) ($data['list_columns_shown'] ?? []) as $listId => $ids) {
            if (is_string($listId) && isset($this->listColumns[$listId]) && is_array($ids)) {
                $shown = array_slice(self::columnIds($ids), 0, self::LIST_COLUMNS_MAX_IDS);
                if ($shown !== []) {
                    $this->listColumnsShown[$listId] = $shown;
                }
            }
        }
    }

    public function getPalette(): string  { return $this->palette; }
    public function isDarkMode(): bool    { return $this->darkMode; }
    public function getFontScale(): float { return $this->fontScale; }

    public function isPartialLabelsEnabled(string $viewArea): bool
    {
        return $this->partialLabels[$viewArea] ?? false;
    }

    public function isContentEditEnabled(string $viewArea): bool
    {
        return $this->contentEdit[$viewArea] ?? false;
    }

    /** @return list<string>|null the column ids hidden in list $listId; null = no choice */
    public function hiddenListColumns(string $listId): ?array
    {
        return $this->listColumns[$listId] ?? null;
    }

    /** @return list<string> the ids of columns off by default the choice of list $listId shows ([] = none, or no choice) */
    public function shownListColumns(string $listId): array
    {
        return $this->listColumnsShown[$listId] ?? [];
    }

    /** @return list<string> the card keys folded in card list $listId ([] = every card open) */
    public function foldedCards(string $listId): array
    {
        return $this->cardFolds[$listId] ?? [];
    }

    /**
     * Folds or opens card $card of card list $listId. Refuses a list id that is not kebab-case, a
     * card key off `CardList::CARD_KEY`, more than {@see LIST_COLUMNS_MAX_IDS} folded cards in a
     * list and a list beyond {@see LIST_COLUMNS_MAX_LISTS} (\InvalidArgumentException) — nothing
     * is changed then. Opening the last folded card of a list removes the list's key.
     */
    public function setCardFolded(string $listId, string $card, bool $folded): void
    {
        if (!preg_match(self::LIST_ID, $listId)) {
            throw new \InvalidArgumentException("A list id is kebab-case — '{$listId}' is not");
        }
        if (!preg_match(CardList::CARD_KEY, $card)) {
            throw new \InvalidArgumentException('A card key is a group key or «~»');
        }
        $keys = array_values(array_filter($this->cardFolds[$listId] ?? [], static fn(string $k): bool => $k !== $card));
        if ($folded) {
            $keys[] = $card;
        }
        if (count($keys) > self::LIST_COLUMNS_MAX_IDS) {
            throw new \InvalidArgumentException('At most ' . self::LIST_COLUMNS_MAX_IDS . ' folded cards per list');
        }
        if ($keys !== [] && !isset($this->cardFolds[$listId]) && count($this->cardFolds) >= self::LIST_COLUMNS_MAX_LISTS) {
            throw new \InvalidArgumentException('At most ' . self::LIST_COLUMNS_MAX_LISTS . ' lists with folded cards');
        }
        if ($keys === []) {
            unset($this->cardFolds[$listId]);
        } else {
            $this->cardFolds[$listId] = $keys;
        }
    }

    public function setPalette(string $palette): void  { $this->palette   = $palette; }
    public function setDarkMode(bool $dark): void      { $this->darkMode  = $dark; }
    public function setFontScale(float $scale): void   { $this->fontScale = self::clampFontScale($scale); }

    /**
     * Into the slider's range, rounded to its 5 % step. Applied on read as well as on write: the
     * value is rendered into `style="--be-font-scale: …"` of every backend page, so a stored value
     * outside the range (or from the old 1.0–1.4 range) never reaches the page.
     */
    private static function clampFontScale(float $scale): float
    {
        if (!is_finite($scale)) {
            return 1.0;
        }
        $scale = max(self::FONT_SCALE_MIN, min(self::FONT_SCALE_MAX, $scale));
        return round($scale * 20) / 20;
    }

    public function setPartialLabelsEnabled(string $viewArea, bool $on): void
    {
        if ($on) {
            $this->partialLabels[$viewArea] = true;
        } else {
            // Deviation-only storage: off = key absent, not `false`.
            unset($this->partialLabels[$viewArea]);
        }
    }

    public function setContentEditEnabled(string $viewArea, bool $on): void
    {
        if ($on) {
            $this->contentEdit[$viewArea] = true;
        } else {
            // Deviation-only storage, like partial labels.
            unset($this->contentEdit[$viewArea]);
        }
    }

    /**
     * Stores the user's column choice of list $listId: the ids it hides (`[]` = everything shown),
     * or null = no choice («Standard wiederherstellen» — the shown set goes with it); $shown the ids
     * of columns off by default it shows. Refuses a list id that is not kebab-case, a column id off
     * its shape, more than {@see LIST_COLUMNS_MAX_IDS} ids in either set and a list beyond
     * {@see LIST_COLUMNS_MAX_LISTS} (\InvalidArgumentException) — nothing is changed then.
     *
     * @param list<string>|null $ids
     * @param list<string>      $shown
     */
    public function setHiddenListColumns(string $listId, ?array $ids, array $shown = []): void
    {
        if (!preg_match(self::LIST_ID, $listId)) {
            throw new \InvalidArgumentException("A list id is kebab-case — '{$listId}' is not");
        }
        if ($ids === null) {
            unset($this->listColumns[$listId], $this->listColumnsShown[$listId]);
            return;
        }
        foreach ([...$ids, ...$shown] as $id) {
            if (!is_string($id) || !preg_match(Column::ID, $id)) {
                throw new \InvalidArgumentException('A column id is [a-z][a-z0-9_], at most 40 characters');
            }
        }
        $clean      = self::columnIds($ids);
        $cleanShown = self::columnIds($shown);
        if (count($clean) > self::LIST_COLUMNS_MAX_IDS || count($cleanShown) > self::LIST_COLUMNS_MAX_IDS) {
            throw new \InvalidArgumentException('At most ' . self::LIST_COLUMNS_MAX_IDS . ' hidden (or shown) columns per list');
        }
        if (!isset($this->listColumns[$listId]) && count($this->listColumns) >= self::LIST_COLUMNS_MAX_LISTS) {
            throw new \InvalidArgumentException('At most ' . self::LIST_COLUMNS_MAX_LISTS . ' lists with a column choice');
        }
        $this->listColumns[$listId] = $clean;
        if ($cleanShown === []) {
            unset($this->listColumnsShown[$listId]);
        } else {
            $this->listColumnsShown[$listId] = $cleanShown;
        }
    }

    /**
     * @param array<mixed> $ids
     * @return list<string> the ids of the right shape, each once, in their order
     */
    private static function columnIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn($id) => is_string($id) && preg_match(Column::ID, $id) === 1)));
    }

    /**
     * @param array<mixed> $cards
     * @return list<string> the card keys of the right shape, each once, in their order
     */
    private static function cardKeys(array $cards): array
    {
        return array_values(array_unique(array_filter($cards, static fn($k) => is_string($k) && preg_match(CardList::CARD_KEY, $k) === 1)));
    }

    public function toArray(): array
    {
        $data = [
            'palette'    => $this->palette,
            'dark_mode'  => $this->darkMode,
            'font_scale' => $this->fontScale,
        ];
        if ($this->partialLabels !== []) {
            $data['partial_labels'] = $this->partialLabels;
        }
        if ($this->contentEdit !== []) {
            $data['content_edit'] = $this->contentEdit;
        }
        // Written whenever a choice exists — or the next appearance save would drop every choice.
        if ($this->listColumns !== []) {
            $data['list_columns'] = $this->listColumns;
        }
        if ($this->listColumnsShown !== []) {
            $data['list_columns_shown'] = $this->listColumnsShown;
        }
        if ($this->cardFolds !== []) {
            $data['card_folds'] = $this->cardFolds;
        }
        return $data;
    }
}
