<?php

namespace Z77\Shared\Seo;

/** One address of a sitemap, computed ({@see CurrentAddresses}) or read from the published snapshot. */
final class ListedAddress
{
    /** @param array<string, string> $alternates language => address of the same page, this one included */
    public function __construct(
        public readonly string $address,
        public readonly string $language,
        public readonly string $source,
        public readonly ?\DateTimeImmutable $lastModified,
        public readonly array $alternates,
    ) {
    }

    /** @return array{address: string, language: string, source: string, lastmod: ?string, alternates: array<string, string>} */
    public function toArray(): array
    {
        return [
            'address'    => $this->address,
            'language'   => $this->language,
            'source'     => $this->source,
            'lastmod'    => $this->lastModified?->format(DATE_ATOM),
            'alternates' => $this->alternates,
        ];
    }

    /** @param array{address: string, language: string, source: string, lastmod: ?string, alternates: array<string, string>} $row */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['address'],
            $row['language'],
            $row['source'],
            $row['lastmod'] === null ? null : new \DateTimeImmutable($row['lastmod']),
            $row['alternates'],
        );
    }
}
