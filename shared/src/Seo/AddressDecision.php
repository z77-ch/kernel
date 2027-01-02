<?php

namespace Z77\Shared\Seo;

/** One decision about one address: a redirect to `$target`, or «404» when there is none. */
final class AddressDecision
{
    public function __construct(
        public readonly ?string $target,
        public readonly string $decidedBy,
        public readonly \DateTimeImmutable $decidedAt,
    ) {
    }

    /** Null for a stored row that is none: it costs only its own address the decision. */
    public static function fromRow(mixed $row): ?self
    {
        if (!is_array($row) || !array_key_exists('target', $row) || !(is_string($row['target']) || $row['target'] === null)
            || !is_string($row['decided_by'] ?? null) || !is_string($row['decided_at'] ?? null)) {
            return null;
        }
        $at = date_create_immutable($row['decided_at']);

        return $at === false ? null : new self($row['target'], $row['decided_by'], $at);
    }

    /** @return array{target: ?string, decided_by: string, decided_at: string} */
    public function toArray(): array
    {
        return ['target' => $this->target, 'decided_by' => $this->decidedBy, 'decided_at' => $this->decidedAt->format(DATE_ATOM)];
    }
}
