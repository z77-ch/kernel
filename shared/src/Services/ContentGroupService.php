<?php

namespace Z77\Shared\Services;

use Z77\Core\DI;
use Z77\Shared\Entities\ContentGroup;

/**
 * The group of a content, per SLUG (owner 2026-12-09): one {@see ContentGroup} record per slug,
 * shared by every language, variant and version of it — the single place the group is kept, so
 * a save in any language sets it for all and a restore or publish never brings back an old one.
 *
 * Backend only (the list, the dialog, the delete). The values are not checked here: the dialog's
 * validator checks the key against the configured list before {@see self::set()} is called.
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
        foreach ($this->repository->findAll() as $record) {
            if ($record instanceof ContentGroup && $record->getSlug() !== '' && $record->getGroup() !== '') {
                $groups[$record->getSlug()] = $record->getGroup();
            }
        }

        return $groups;
    }

    /** The group key of one content — '' for none. */
    public function of(string $slug): string
    {
        return $this->find($slug)?->getGroup() ?? '';
    }

    /**
     * Sets the group of a content — for every language at once. '' removes the record (no group);
     * an unchanged value writes nothing.
     */
    public function set(string $slug, string $group): void
    {
        if ($slug === '') {
            return;
        }
        $record = $this->find($slug);
        if ($group === '') {
            if ($record !== null) {
                $this->em->remove($record);
            }
            return;
        }
        if ($record?->getGroup() === $group) {
            return;
        }
        $record ??= new ContentGroup();
        $record->setSlug($slug);
        $record->setGroup($group);
        $this->em->persist($record);
        $this->em->flush();
    }

    /** Drops the group of a content that has no document left (the last one was deleted). */
    public function forget(string $slug): void
    {
        $this->set($slug, '');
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
