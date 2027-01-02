<?php

namespace Z77\Core\Libraries\Seo;

/**
 * The store behind the preview pictures of the SEO metadata, as the kernel sees it
 * (META-PREVIEW-IMAGE-001). The kernel keeps a document id in {@see \Z77\Shared\Entities\MetaData} and knows
 * nothing of the store; the module that owns the documents (module-dms) declares ONE implementation in its
 * config:
 *
 *   'seoPreviewImages' => \Z77\Module\Dms\Seo\PreviewImages::class,
 *
 * found by {@see PagePreview::store()}. Without one the metadata has no picture field and every page shows
 * the picture of the module config `site`. Built with no constructor argument.
 */
interface PreviewImages
{
    /**
     * Read path, asked on a public page and on no person's behalf: the picture a stored id names, or null
     * when a link preview may not show it (no such document, not delivered publicly, not a computed preview
     * picture). `url` is site-relative (`/media/…`) or absolute, `width` and `height` are the served file's.
     *
     * @param string $language the language of `alt`; a picture without a text in it answers '', never another
     *                         language's
     * @return array{url: string, width: int, height: int, alt: string}|null
     */
    public function image(int $documentId, string $language): ?array;

    /** The save's check of a CHANGED id: why it may not stand in the metadata, a German sentence, or null. */
    public function refusal(int $documentId): ?string;
}
