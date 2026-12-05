<?php

namespace Z77\Shared\Attributes;

/**
 * Runs an anonymous READ without a session (STATELESS-GET-001, security.md «stateless reads»):
 * no `session_start()`, no `Set-Cookie`, no session file, no page cache.
 *
 * On a METHOD it marks that action; on a CLASS every action of the controller, and the
 * «action not found» answer of that controller too. Checked by Bootstrap after the route lock
 * ({@see \Z77\Core\Services\StatelessAction}) and enforced by {@see \Z77\Core\Services\StatelessGuard}:
 * GET / HEAD only, and the action's required role MUST be `guest` — a protected action marked
 * stateless is a config error and throws, it would skip the login check.
 *
 * Every response helper works; `html()` and `fetch()` build a session-free context (empty CSRF
 * token, no flashes / messages, no help, no front-end overlay). An action that reaches for a
 * session service itself fails fast — those services are not registered.
 *
 * A class marked `#[Stateless]` may hold a `#[CrossOriginPost]` method (the door's branch) or a
 * `#[CapabilityPost]` method (its own branch, which also takes a POST). On the SAME method
 * `#[Stateless]` excludes `#[Csrf]`, `#[CrossOriginPost]`, `#[CapabilityPost]` and an `#[HttpMethod]`
 * that allows a write.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_CLASS)]
final class Stateless
{
}
