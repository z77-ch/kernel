<?php

namespace Z77\Shared\Entities;

use Z77\Shared\Attributes\Clean;
use Z77\Shared\Attributes\Entity;
use Z77\Shared\Traits\ArrayMappable;

/**
 * The group a CONTENT is ordered under in the backend list (Webseiten › Inhalte, owner
 * 2026-12-09, board «Inhalte» variant B) — one record per slug, the same for every language
 * and every variant of that slug: data/content_groups/<slug>.json.
 *
 * Deliberately NOT a field of {@see Content} (owner 2026-12-09): a content document exists per
 * language, variant and version, so a group stored there would be a copy per document that can
 * drift apart (Rule 2), and restoring or publishing an older state would bring back its old
 * group. The group is no part of a version's content — it lives once per slug, here, and no
 * restore, publish or variant copy touches it.
 *
 * `group` is the KEY of one entry of the configured list `backendConfig['contentGroups']`
 * (key → label; a project overrides the list); '' = «ohne Gruppe».
 *
 * `position` is the content's place inside its group's card (owner 2026-12-10, board
 * «Inhalte-Karten» K13): ONE order per website, not per language — kept here, next to the
 * group, for the same reason the group is (a field on every language document would be a copy
 * per file). 0 = no position yet: such contents stand FIRST in their card, by title (the order
 * before 2026-12-10 — files written before carry no `position` and read as 0); a content with a
 * position follows by position. A new content and a content whose group changed get the next
 * position of their group (the END of its card, K15); the first move in a card writes every
 * member's position densely (1…n). A record may therefore exist with group '' (a content placed
 * in «Ohne Gruppe»); no record = no group, no position.
 *
 * Ordering only — the frontend never reads it (no invalidatesCache). Read and written through
 * {@see \Z77\Shared\Services\ContentGroupService}.
 */
#[Entity('file', 'content_groups', perRecord: true, keyBy: ['slug'])]
class ContentGroup
{
    use ArrayMappable;

    public function __construct(array $data = [])
    {
        if ($data) {
            $this->mapFromArray($data);
        }
    }

    /** The content's slug — the record's key (and file name). */
    #[Clean('slug')]
    private string $slug = '';

    /** The group key from `backendConfig['contentGroups']`. */
    #[Clean('ident')]
    private string $group = '';

    /** The place inside the group's card (1…n); 0 = none yet (sorted by title, first). */
    #[Clean('int')]
    private int $position = 0;

    public function getSlug(): string   { return $this->slug; }
    public function getGroup(): string  { return $this->group; }
    public function getPosition(): int  { return $this->position; }

    public function setSlug(string $slug): void        { $this->slug = $slug; }
    public function setGroup(string $group): void      { $this->group = $group; }
    public function setPosition(int $position): void   { $this->position = max(0, $position); }
}
