<?php

namespace Z77\Shared\Services;

use Z77\Core\DI;
use Z77\Shared\Entities\ContentGroup;
use Z77\Shared\Listing\ManualOrder;

/**
 * The group of a content and its place in the group's card, per SLUG (owner 2026-12-09, order
 * 2026-12-10): one {@see ContentGroup} record per slug, shared by every language, variant and
 * version of it — the single place both are kept, so a save in any language sets them for all and
 * a restore or publish never brings back an old one.
 *
 * Backend only (the cards, the dialog, the move, the delete). The values are not checked here:
 * the dialog's validator checks the key against the configured list before {@see set()} is
 * called; the controller checks a move (same group, both contents exist) before {@see reorder()}.
 */
final class ContentGroupService
{
    /**
     * @param object $repository the ContentGroup repository (findAll / findOneBy)
     * @param object $em the unified entity manager (persist / flush / remove) — both typed
     *        loosely so the service can be exercised without DI
     */
    public function __construct(
        private object $repository,
        private object $em
    ) {}

    public static function create(): self
    {
        $em = DI::getUnifiedEntityManager();

        return new self($em->getRepository(ContentGroup::class), $em);
    }

    /**
     * Every group, for the list: slug → group key (a slug without a group is not in it).
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $groups = [];
        foreach ($this->records() as $slug => $record) {
            if ($record->getGroup() !== '') {
                $groups[$slug] = $record->getGroup();
            }
        }

        return $groups;
    }

    /**
     * Every place: slug → position (0 = none yet) — the order inside a card. A slug without a
     * record is not in it (it has no position).
     *
     * @return array<string, int>
     */
    public function positions(): array
    {
        $positions = [];
        foreach ($this->records() as $slug => $record) {
            $positions[$slug] = $record->getPosition();
        }

        return $positions;
    }

    /** The group key of one content — '' for none. */
    public function of(string $slug): string
    {
        return $this->find($slug)?->getGroup() ?? '';
    }

    /**
     * Sets the group of an existing content — for every language at once (the dialog's save).
     * An unchanged value writes nothing. A changed one puts the content at the END of its new
     * group's card (owner 2026-12-10, K15) — '' («ohne Gruppe») too: the record stays, with group
     * '' and the next position of the contents without a group.
     */
    public function set(string $slug, string $group): void
    {
        if ($slug === '') {
            return;
        }
        $record = $this->find($slug);
        if (($record?->getGroup() ?? '') === $group) {
            return;
        }
        $this->placeAtEnd($slug, $group, $record);
    }

    /**
     * A NEW document was saved (a new content, or a new language of an existing one — the dialog
     * cannot tell them apart in advance): a slug without a record gets one at the END of $group's
     * card ('' = «ohne Gruppe»); a slug with one keeps it, unless $group names another group —
     * then {@see set()} moves it there (a new language's «ohne Gruppe» leaves the group as is).
     */
    public function add(string $slug, string $group): void
    {
        if ($slug === '') {
            return;
        }
        $record = $this->find($slug);
        if ($record === null) {
            $this->placeAtEnd($slug, $group, null);
        } elseif ($group !== '') {
            $this->set($slug, $group);
        }
    }

    /**
     * Writes the order of ONE card (the move, owner 2026-12-10): $ordered are the slugs of the
     * card in their new order; each gets its position 1…n. A slug without a record gets one with
     * $group (a content of «Ohne Gruppe» or one whose group is no longer configured keeps its
     * stored key — only the position is written). Only changed records are written.
     *
     * @param list<string> $ordered
     */
    public function reorder(string $group, array $ordered): void
    {
        $records = $this->records();
        $changed = false;
        foreach (ManualOrder::dense($ordered) as $slug => $position) {
            $record = $records[$slug] ?? null;
            if ($record !== null && $record->getPosition() === $position) {
                continue;
            }
            if ($record === null) {
                $record = new ContentGroup();
                $record->setSlug($slug);
                $record->setGroup($group);
            }
            $record->setPosition($position);
            $this->em->persist($record);
            $changed = true;
        }
        if ($changed) {
            $this->em->flush();
        }
    }

    /** Drops the group and place of a content that has no document left (the last one was deleted). */
    public function forget(string $slug): void
    {
        $record = $this->find($slug);
        if ($record !== null) {
            $this->em->remove($record);
        }
    }

    /** The record at the end of $group's card: the next position after every record of that group. */
    private function placeAtEnd(string $slug, string $group, ?ContentGroup $record): void
    {
        $positions = [];
        foreach ($this->records() as $other => $each) {
            if ($other !== $slug && $each->getGroup() === $group) {
                $positions[] = $each->getPosition();
            }
        }
        $record ??= new ContentGroup();
        $record->setSlug($slug);
        $record->setGroup($group);
        $record->setPosition(ManualOrder::end($positions));
        $this->em->persist($record);
        $this->em->flush();
    }

    /** @return array<string, ContentGroup> slug → record */
    private function records(): array
    {
        $records = [];
        foreach ($this->repository->findAll() as $record) {
            if ($record instanceof ContentGroup && $record->getSlug() !== '') {
                $records[$record->getSlug()] = $record;
            }
        }

        return $records;
    }

    private function find(string $slug): ?ContentGroup
    {
        if ($slug === '') {
            return null;
        }
        $record = $this->repository->findOneBy(['slug' => $slug]);

        return $record instanceof ContentGroup ? $record : null;
    }
}
