<?php

namespace Z77\Shared\Listing;

/**
 * The columns and the search of the tab «Verbuchte Journale» — ONE list in three journals: the
 * Faktura-Journal, the Kreditorenjournal and the Belegjournal each keep a protocol row per «Journal
 * verbuchen» (who, when, how many, the gross total; the Faktura-Journal also the number range).
 * Every column searches and sorts in the database (owner 2026-12-20, «every list follows the
 * standard»); the rows come from `Z77\Persistence\Doctrine\Repository\PostedJournalPages`.
 *
 * It lives in the kernel because the three modules share no other one: module-debtor only SUGGESTS
 * module-financial. Each module keeps its own `postedDefinition()` — the list id, the leading cells
 * and the view extra.
 *
 * Plain data, already parsed: the repository binds the values and maps the sort key in a fixed match.
 */
final class PostedJournalSearch
{
    public const SORTS = ['posted', 'by', 'count', 'numbers', 'total'];

    public function __construct(
        public readonly ?string $from = null,    // `Y-m-d`, inclusive — the day of the posting
        public readonly ?string $to = null,      // `Y-m-d`, inclusive
        public readonly ?string $by = null,      // part of the name of who posted
        public readonly ?int $count = null,      // exactly that many documents
        public readonly ?int $number = null,     // a document number inside the journal's range
        public readonly ?string $total = null,   // the exact gross total, a decimal string
        public readonly string $sort = 'posted',
        public readonly bool $descending = true,
    ) {
        if (!in_array($sort, self::SORTS, true)) {
            throw new \InvalidArgumentException("Unknown posted-journal sort '{$sort}'");
        }
    }

    /**
     * The data columns. «Verbucht» identifies the protocol — FIXED; the others are choosable
     * («Spalten», table rule 7), their ids are their search keys.
     *
     * @param string $countLabel what the journal counts: «Dokumente», «Rechnungen», «Belege»
     * @param bool   $numbers    the column «Nummern» — only a journal whose protocol keeps the range
     * @return list<Column>
     */
    public static function columns(string $currency, string $countLabel, string $countWidth, bool $numbers = false): array
    {
        return [
            Column::search('f_posted', 'Verbucht', '9rem', 'posted', Parsers::dateRange(), descendingFirst: true, fixed: true),
            Column::search('f_by', 'Von', 'minmax(8rem, 1fr)', 'by', Parsers::text()),
            Column::search('f_count', $countLabel, $countWidth, 'count', Parsers::integer(9), numeric: true, descendingFirst: true, inputMode: 'numeric'),
            ...($numbers ? [Column::search('f_numbers', 'Nummern', 'minmax(9rem, 1fr)', 'numbers', Parsers::integer(9), priority: '2', descendingFirst: true, inputMode: 'numeric')] : []),
            Column::search('f_total', 'Total', '8rem', 'total', Parsers::amount($currency), numeric: true, descendingFirst: true, inputMode: 'decimal'),
        ];
    }

    /** What the repository is asked for. */
    public static function from(ListState $state): self
    {
        $posted = $state->parsed('f_posted');

        return new self(
            $posted[0] ?? null,
            $posted[1] ?? null,
            $state->parsed('f_by'),
            $state->parsed('f_count'),
            $state->parsed('f_numbers'),
            $state->parsed('f_total'),
            $state->sort,
            $state->descending,
        );
    }
}
