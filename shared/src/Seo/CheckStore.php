<?php

namespace Z77\Shared\Seo;

use Z77\Persistence\File\Storage\FileStorage;

/**
 * The last check of THIS release, `var/state/seo/check.json`. «Missing» is a statement about one
 * release's code, so it is never shared with another release door ({@see SitemapStore}). No history.
 */
final class CheckStore
{
    private const PATH = 'seo/check.json';

    private FileStorage $storage;

    public function __construct()
    {
        $this->storage = new FileStorage('var/state');
    }

    /** Null when this release was never checked. An unreadable file is none too, and is logged. */
    public function load(): ?CheckResult
    {
        try {
            $data = $this->storage->load(self::PATH);

            return $data === [] ? null : new CheckResult(
                new \DateTimeImmutable($data['checked_at']),
                $data['checked_by'],
                $data['stock'],
                $data['missing_targets'],
                $data['listed'],
                $data['held_back'],
            );
        } catch (\Throwable $e) {
            error_log('CheckStore: the check result is unreadable, treated as none: ' . $e->getMessage());

            return null;
        }
    }

    public function save(CheckResult $result): void
    {
        $this->storage->save(self::PATH, [
            'checked_at'      => $result->checkedAt->format(DATE_ATOM),
            'checked_by'      => $result->checkedBy,
            'listed'          => $result->listed,
            'held_back'       => $result->heldBack,
            'missing_targets' => $result->missingTargets,
            'stock'           => $result->stock,
        ]);
    }
}
