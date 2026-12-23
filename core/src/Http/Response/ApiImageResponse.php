<?php

namespace Z77\Core\Http\Response;

/**
 * The API gateway's picture answer (ADR-057 addendum 2026-12-23) — created ONLY by
 * {@see ApiResponder}, which decides status and headers; this class only puts them on the wire
 * and streams the bytes.
 *
 * Why not {@see FileResponse}: it decides the 304 inside send() (the gateway logs the status
 * before), offers neither `omitBody()` nor `getStatus()`, answers `Range`, and its
 * {@see DeliveryPolicy} sends the plain `sandbox` CSP without `Cross-Origin-Resource-Policy`.
 * The API answer is narrower: four raster types only ({@see \Z77\Shared\Api\ApiResult::IMAGE_TYPES}),
 * the whole file, the responder's fixed header set.
 *
 * 304 and HEAD carry the headers and no body. At most `$length` bytes are sent — the
 * `Content-Length` the responder announced, even if the file grew in between.
 */
final class ApiImageResponse implements ResponseInterface
{
    private const CHUNK = 8192;

    private bool $omitBody = false;

    /** @param array<string,string> $headers the complete header set, from ApiResponder */
    public function __construct(
        private readonly string $path,
        private readonly int $length,
        private readonly int $status,
        private readonly array $headers,
    ) {
    }

    /** HEAD: same status and headers as GET, no body. */
    public function omitBody(): self
    {
        $this->omitBody = true;
        return $this;
    }

    /** For the API request log — the status the response will send. */
    public function getStatus(): int
    {
        return $this->status;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->status !== 200 || $this->omitBody) {
            return;
        }

        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('ApiImageResponse: the picture cannot be opened.');
        }
        $remaining = $this->length;
        while ($remaining > 0 && !feof($handle)) {
            $buffer = fread($handle, min(self::CHUNK, $remaining));
            if ($buffer === false || $buffer === '') {
                break;
            }
            echo $buffer;
            $remaining -= strlen($buffer);
        }
        fclose($handle);
    }
}
