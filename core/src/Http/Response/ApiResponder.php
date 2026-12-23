<?php

namespace Z77\Core\Http\Response;

use Z77\Shared\Api\ApiRequest,
    Z77\Shared\Api\ApiResult
;

/**
 * Maps an {@see ApiResult} onto the wire per api-envelope-v1: the ONE place
 * that knows the API's status codes, headers, and error body shape.
 *
 *   payload + client's If-None-Match names the ETag ({@see Etag}) → 304, empty body
 *   payload                                           → 200, ETag when set
 *   error                                             → status + frozen error
 *                                                       body, Retry-After when set,
 *                                                       `error.fields` on a 422
 *
 * A payload's own headers ({@see ApiResult::$headers}) ride on 200 and 304
 * alike — the service says what it means, the responder only carries it.
 * `Cache-Control` and `ETag` are set AFTER them, so a service can never
 * override the two the envelope owns.
 *
 * Every JSON response carries `Cache-Control: no-store` — per-tenant payloads
 * behind one URL must never be cached by an intermediary.
 *
 * A picture ({@see ApiResult::image()}, ADR-057 addendum 2026-12-23) goes out as
 * {@see ApiImageResponse} with {@see IMAGE_HEADERS}, its exact type, `Content-Length`
 * and the ETag; `private, no-cache` instead of `no-store`: the phone's browser may keep
 * it and revalidates every time (304 on a matching `If-None-Match`), no shared cache
 * may. A 304 sends neither type, length nor disposition (no body to describe).
 */
final class ApiResponder
{
    /**
     * Every picture answer, 200 and 304: no sniffing, shown not downloaded, readable only by
     * this origin (a foreign page cannot even embed it), and a document without any right
     * should a browser render it on its own.
     */
    public const IMAGE_HEADERS = [
        'X-Content-Type-Options'       => 'nosniff',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'Content-Security-Policy'      => "default-src 'none'; sandbox",
        'Cache-Control'                => 'private, no-cache',
    ];

    public static function respond(ApiRequest $request, ApiResult $result): JsonResponse|ApiImageResponse
    {
        if ($result->isFile()) {
            return self::image($request, $result);
        }

        if ($result->isError()) {
            $headers = ['Cache-Control' => 'no-store'];
            if ($result->retryAfter !== null) {
                $headers['Retry-After'] = (string) $result->retryAfter;
            }
            $error = ['code' => $result->errorCode, 'message' => $result->errorMessage];
            // Envelope v1 addition (2026-11-12): only a 422 `invalid_fields` carries them,
            // every other error body keeps its two keys.
            if ($result->fields !== []) {
                $error['fields'] = $result->fields;
            }
            return new JsonResponse(['error' => $error], $result->status, $headers);
        }

        $headers = $result->headers;
        $headers['Cache-Control'] = 'no-store';
        if ($result->etag !== null) {
            $headers['ETag'] = Etag::header($result->etag);

            if (Etag::matches($request->ifNoneMatch, $result->etag)) {
                return new JsonResponse([], 304, $headers);
            }
        }

        // 200, or 202 for an accepted request (ApiResult::accepted()).
        return new JsonResponse($result->data, $result->status, $headers);
    }

    private static function image(ApiRequest $request, ApiResult $result): ApiImageResponse
    {
        $path    = (string) $result->file;
        $headers = self::IMAGE_HEADERS;
        // image() always sets a tag (the service's or the file's sha256).
        $headers['ETag'] = Etag::header((string) $result->etag);

        if (Etag::matches($request->ifNoneMatch, (string) $result->etag)) {
            return new ApiImageResponse($path, 0, 304, $headers);
        }

        clearstatcache(true, $path);
        $length = (int) filesize($path);
        $headers = [
            'Content-Type'        => $result->mime,
            'Content-Length'      => (string) $length,
            'Content-Disposition' => 'inline',
        ] + $headers;

        return new ApiImageResponse($path, $length, 200, $headers);
    }
}
