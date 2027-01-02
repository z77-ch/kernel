<?php

namespace Z77\Shared\Seo;

/** An uploaded file is no sitemap the stock can take ({@see StockImport}); `getCode()` says why. */
final class StockImportException extends \RuntimeException
{
    public const NO_ORIGIN  = 1;
    public const TOO_LARGE  = 2;
    public const DOCTYPE    = 3;
    public const NO_SITEMAP = 4;
    public const INDEX      = 5;
    public const TOO_MANY   = 6;
    public const EMPTY      = 7;

    public function __construct(int $code)
    {
        parent::__construct('The uploaded sitemap is refused, reason ' . $code, $code);
    }
}
