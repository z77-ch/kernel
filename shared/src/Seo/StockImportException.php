<?php

namespace Z77\Shared\Seo;

/** An uploaded file is no sitemap the stock can take ({@see StockImport}); `getCode()` says why. */
final class StockImportException extends \RuntimeException
{
    public const TOO_LARGE     = 1;
    public const DOCTYPE       = 2;
    public const NO_SITEMAP    = 3;
    public const INDEX         = 4;
    public const TOO_MANY      = 5;
    public const EMPTY         = 6;
    public const SEVERAL_HOSTS = 7;

    /** @param string $hosts the first two of {@see SEVERAL_HOSTS}, a stranger's text */
    public function __construct(int $code, public readonly string $hosts = '')
    {
        parent::__construct('The uploaded sitemap is refused, reason ' . $code, $code);
    }
}
