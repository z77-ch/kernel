<?php

namespace Z77\Shared\Upload;

/**
 * What an image TARGET asks of a picture, told to the upload component BEFORE sending
 * (UPLOAD-IMAGE-001, owner 2026-12-28 — the image tool's «2000 px, verlangt 3300 px»).
 *
 *   - `width` / `height`  the target's largest size in px (one or both). A picture smaller in
 *                         either direction gets a WARNING in its row and is still sent.
 *   - `opaque`            the target format carries no alpha (JPEG). A PNG or WebP with a
 *                         transparent pixel is NOT sent, unless a switch in the form marked
 *                         `data-upload-image-adjust` is on (the person picks the format per image).
 *   - `skip`              extensions the hint is not asked of: the target takes such a file as it is
 *                         (a GIF beside an image type), a warning would be wrong.
 *
 * The browser's reading is a courtesy, not the decision: the endpoint re-reads the picture
 * (`z77/imaging` `Probe`) and sets its own mark or refuses — a client without the script, or a
 * crafted request, arrives there unwarned.
 *
 * ONE format for the attribute, wherever it stands: on the form (`UploadPolicy::$image`, a fixed
 * target) or on a selected `<option data-upload-image="…">` of a target select inside the form
 * (a target the person chooses — that option wins). Both are written with {@see attribute()}.
 */
final class ImageHint
{
    public function __construct(
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly bool $opaque = false,
        /** @var list<string> lower case, without the dot */
        public readonly array $skip = [],
    ) {
        if (($width !== null && $width < 1) || ($height !== null && $height < 1)) {
            throw new \InvalidArgumentException('ImageHint: a size must be at least 1 px.');
        }
        if ($width === null && $height === null && !$opaque) {
            throw new \InvalidArgumentException('ImageHint needs a width, a height or opaque.');
        }
    }

    /** The JSON the client reads (`data-upload-image`) — absent keys are not asked for. */
    public function attribute(): string
    {
        return (string) json_encode(array_filter([
            'width'  => $this->width,
            'height' => $this->height,
            'opaque' => $this->opaque ? true : null,
            'skip'   => $this->skip !== [] ? $this->skip : null,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
