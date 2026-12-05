<?php

namespace Z77\Shared\Attributes;

/**
 * Runs ONE action whose only authority is an unguessable token in its own path — a «capability
 * POST» (security.md, rule «capability POST»; first user: the newsletter's unsubscribe POST and its
 * RFC 8058 one-click) — on the session-free branch of `#[Stateless]`, and lets it take a POST.
 *
 * Checked by Bootstrap after the route lock ({@see \Z77\Core\Services\CapabilityPostAction}) and
 * guarded by {@see \Z77\Core\Services\CapabilityPostGuard}; the kernel, not the action:
 *
 *   - no session services, no AccessGuard, no auth bridge, no `session_start()`, no `Set-Cookie`;
 *   - the request's cookies are dropped before the action runs (`Request::enterCapabilityPost()`):
 *     no cookie authority can be read, a device cookie included;
 *   - GET, HEAD and POST only (else 405, `Allow: GET, HEAD, POST`); exactly ONE path slug after the
 *     action of at least {@see \Z77\Core\Services\CapabilityPostGuard::MIN_TOKEN_LENGTH} characters
 *     (else 404); a POST body `application/x-www-form-urlencoded` or `multipart/form-data` (else 415).
 *
 * The kernel cannot tell a valid token from a long string: the action MUST resolve the token from
 * its path itself, on every request, and decide on that alone. Replay protection is the action's.
 *
 * METHOD only — on a class it throws. On the same method it excludes `#[Csrf]`, `#[CrossOriginPost]`,
 * `#[Stateless]`, `#[Fetch]`, `#[Page]` and `#[HttpMethod]` (the attribute itself defines the
 * methods, and the branch serves both modes); the action's required role MUST be `guest`.
 * Inside a controller marked `#[Stateless]` the marked method takes this branch.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class CapabilityPost
{
}
