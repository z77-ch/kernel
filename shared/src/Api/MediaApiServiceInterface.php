<?php

namespace Z77\Shared\Api;

/**
 * A scoped API service that serves PICTURES the z77 App shows with `<img src="/api/v1/…">`
 * (ADR-057 addendum 2026-12-23). An image tag cannot send `X-Z77-App: 1`; the guard lets such a
 * device GET/HEAD pass as header-less only when the browser names it `same-origin`, and the
 * gateway answers it only when the resolved service implements this interface, servesMedia()
 * says yes for the path AND the result is {@see ApiResult::image()}. Anything else — another
 * service, another path, a JSON payload, an error — gets the 403 a header-less request got
 * before the exception existed.
 *
 * Everything else stays as for any device GET: the scope from scopeFor('get', …), the device's
 * rate limit, the log line, the principal. A request WITH the header reaches the same service
 * the usual way (it may answer JSON there).
 *
 * The answer must not depend on the request — it is asked before the service handles anything.
 */
interface MediaApiServiceInterface extends ScopedApiServiceInterface
{
    /**
     * @param list<string> $slugs path segments after the endpoint (`/api/v1/handover-photos/12` → `['12']`)
     * @return bool true = this path answers with a picture and may be read without `X-Z77-App`
     */
    public function servesMedia(array $slugs): bool;
}
