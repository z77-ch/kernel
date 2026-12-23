<?php

namespace Z77\Shared\Api;

/**
 * What an {@see ApiServiceInterface} returns — payload or a typed error.
 * The api module's responder maps it onto the wire (status codes, headers,
 * the frozen error body shape — api-envelope-v1); a service never does.
 *
 * Error `code` values are frozen envelope surface (`unknown_dataset`,
 * `snapshot_pending`, `internal`, …) — the envelope doc owns the list.
 *
 * One result is not JSON: {@see image()}, a picture on disk (ADR-057 addendum
 * 2026-12-23) — GET/HEAD only.
 */
final class ApiResult
{
    /**
     * The only types {@see image()} accepts: raster pictures a browser shows and never runs.
     * SVG is deliberately absent — it is a document with script of its own (DMS-ACTIVE-001).
     */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    private function __construct(
        public readonly array $data,
        public readonly ?string $etag,
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $errorMessage,
        public readonly ?int $retryAfter,
        /** @var array<string,string> service headers, passed through on 200 and 304 */
        public readonly array $headers = [],
        /** @var array<string,string> field → message of a refused request ({@see invalidFields()}) */
        public readonly array $fields = [],
        /** absolute path of the picture of an {@see image()} result, null for every other result */
        public readonly ?string $file = null,
        /** its type, one of {@see IMAGE_TYPES}; '' for every other result */
        public readonly string $mime = '',
    ) {
    }

    /**
     * Success. Pass the payload's content hash as $etag (propbase: the
     * curatedHash) and conditional GET works without the service comparing
     * anything — the responder answers 304 when the client is current.
     *
     * $headers are the service's own wire headers (`X-Axo3-Retry-After`,
     * `X-Axo3-Revalidate-After`, …): the responder passes them through on
     * 200 AND on 304 — a hint that only rides on a body would be blind
     * exactly when the client is current. The framework does not interpret
     * them; `Cache-Control` and `ETag` stay the responder's and win on a
     * name clash. Errors carry no service headers (the envelope owns those).
     *
     * @param array<string,string> $headers
     */
    public static function payload(array $data, ?string $etag = null, array $headers = []): self
    {
        return new self($data, $etag, 200, '', '', null, $headers);
    }

    /**
     * Accepted (202, envelope v1 addition 2026-11-12, ADR-058): the request was taken and will
     * have its effect elsewhere — `devices/login` answers it for EVERY address alike, whether a
     * code went out or not. No ETag (nothing to revalidate); $headers as in {@see payload()}.
     *
     * @param array<string,string> $headers
     */
    public static function accepted(array $data, array $headers = []): self
    {
        return new self($data, null, 202, '', '', null, $headers);
    }

    /**
     * Failure. $retryAfter (seconds) only where the envelope defines it
     * (429 throttled, 503 snapshot_pending).
     */
    public static function error(string $code, int $status, string $message, ?int $retryAfter = null, array $fields = []): self
    {
        return new self([], null, $status, $code, $message, $retryAfter, [], $fields);
    }

    /**
     * The request was well-formed but its VALUES were refused (422 `invalid_fields`, envelope
     * v1 addition 2026-11-12): $fields maps each refused field to a message for the person who
     * typed it — German in this framework, since the client shows it under the field. The
     * responder adds them to the error body as `error.fields`; `message` stays the summary.
     *
     * @param array<string,string> $fields field → message, at least one
     */
    public static function invalidFields(array $fields, string $message = 'Some fields were refused.'): self
    {
        if ($fields === []) {
            throw new \InvalidArgumentException('invalidFields() needs at least one field.');
        }
        return self::error('invalid_fields', 422, $message, null, array_map('strval', $fields));
    }

    /**
     * A picture on disk as the answer (ADR-057 addendum 2026-12-23): the responder streams it
     * with its type, `nosniff`, `inline`, `Cross-Origin-Resource-Policy: same-origin` and a
     * sandbox CSP — the one result the gateway may give a device read without `X-Z77-App`
     * (an `<img>` of the app, {@see MediaApiServiceInterface}). GET/HEAD only: the gateway
     * refuses it as the answer to a POST.
     *
     * $etag: the service's own tag (a content hash it already holds); without one the
     * picture's sha256 is taken — exact, and the file is read anyway to be sent. A matching
     * `If-None-Match` is answered 304 by the responder, as for a payload.
     *
     * A programming error, not a wire answer, throws a \LogicException: a type outside
     * {@see IMAGE_TYPES} (exact, lower case, no parameters — SVG included) or a path that is
     * not a readable file. A missing picture is the SERVICE's to check first and answer with
     * an error result (404).
     */
    public static function image(string $path, string $mime, ?string $etag = null): self
    {
        if (!in_array($mime, self::IMAGE_TYPES, true)) {
            throw new \LogicException("ApiResult::image(): '{$mime}' is not an allowed picture type (" . implode(', ', self::IMAGE_TYPES) . ').');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new \LogicException('ApiResult::image(): not a readable file — check its existence in the service and answer an error.');
        }
        $etag ??= hash_file('sha256', $path) ?: throw new \LogicException('ApiResult::image(): the file could not be read.');

        return new self([], $etag, 200, '', '', null, [], [], $path, $mime);
    }

    public function isError(): bool
    {
        return $this->errorCode !== '';
    }

    /** An {@see image()} result — bytes on disk, not a JSON payload. */
    public function isFile(): bool
    {
        return $this->file !== null;
    }
}
