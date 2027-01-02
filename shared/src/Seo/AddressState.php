<?php

namespace Z77\Shared\Seo;

/** What the check says about one address of the stock, its decision included. */
enum AddressState
{
    /** In the sitemap's set, no decision: nothing to do. */
    case Listed;
    /** Answers, but is no page for the sitemap: a hint. */
    case Served;
    /** No page any more and no decision. */
    case Missing;
    /** Redirected, but the target is no listed address any more. */
    case TargetMissing;
    /** Decided, and the page answers again: the decision is idle. */
    case Returned;
    case Redirected;
    /** Decided: stays a 404. */
    case Gone;
    /** Came into the stock after the last check. */
    case Unchecked;

    /** True when a person has to choose a target or «404». */
    public function needsDecision(): bool
    {
        return $this === self::Missing || $this === self::TargetMissing;
    }

    /** True for everything the tab «Abweichungen» can show. */
    public function isDeviation(): bool
    {
        return $this->needsDecision() || $this === self::Served || $this === self::Returned;
    }
}
