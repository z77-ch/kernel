<?php

namespace Z77\Shared\Seo;

/**
 * What the last check of THIS release found (SEO-AREA-001 §6.4). It holds facts about the pages only;
 * the decisions are read beside it ({@see stateOf()}), so a decision shows at once and not after the
 * next check.
 */
final class CheckResult
{
    public const LISTED  = 'listed';
    public const SERVED  = 'served';
    public const MISSING = 'missing';

    /**
     * @param array<string, string> $stock   address => LISTED | SERVED | MISSING, every address of the stock
     * @param list<string>          $missingTargets targets of decisions that are not listed
     * @param int                   $listed  how many addresses the release lists
     * @param bool                  $heldBack the daily run did not publish, because more than half the pages were gone
     */
    public function __construct(
        public readonly \DateTimeImmutable $checkedAt,
        public readonly string $checkedBy,
        public readonly array $stock,
        public readonly array $missingTargets,
        public readonly int $listed,
        public readonly bool $heldBack,
    ) {
    }

    public function stateOf(string $address, AddressDecisions $decisions): AddressState
    {
        $found    = $this->stock[$address] ?? null;
        $decision = $decisions->of($address);
        if ($decision === null) {
            return match ($found) {
                self::LISTED  => AddressState::Listed,
                self::SERVED  => AddressState::Served,
                self::MISSING => AddressState::Missing,
                default       => AddressState::Unchecked,
            };
        }
        if ($found === self::LISTED || $found === self::SERVED) {
            return AddressState::Returned;
        }
        if ($decision->target === null) {
            return AddressState::Gone;
        }
        // A target chosen after the check was judged when it was saved.
        $isAlive = fn(string $target): bool => !in_array($target, $this->missingTargets, true);

        return $decisions->finalTarget($address, $isAlive) === null ? AddressState::TargetMissing : AddressState::Redirected;
    }

    /** @return list<string> the addresses that need a decision, sorted */
    public function toDecide(AddressDecisions $decisions): array
    {
        return array_values(array_filter(
            array_keys($this->stock),
            fn(string $address): bool => $this->stateOf($address, $decisions)->needsDecision()
        ));
    }
}
