<?php

namespace Z77\Core\Libraries\Seo;

/** The picture of a page's link preview, ready to print; {@see PagePreview} answers it. */
final class PreviewImage
{
    /**
     * @param string $url    absolute
     * @param int    $width  of the served file; 0 = unknown, its tag is left out
     * @param int    $height likewise
     * @param string $alt    in the request language; '' = its tag is left out
     */
    public function __construct(
        public readonly string $url,
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly string $alt = '',
    ) {
    }
}
