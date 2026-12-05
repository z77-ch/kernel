<?php
namespace Z77\Core\Services;

use Z77\Core\DI,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Core\Http\Response\RedirectResponse,
    Z77\Core\Http\Response\ResponseInterface
;

/**
 * Guard of a #[CapabilityPost] action (security.md «capability POST»): structural checks before
 * the action, first failure answers (`{"status":"error","reason":"…"}`, `Cache-Control: no-store`):
 *
 *   1. GET, HEAD or POST                                       → 405 `method`, `Allow: GET, HEAD, POST`
 *   2. exactly ONE path slug after the action, at least
 *      {@see MIN_TOKEN_LENGTH} characters                      → 404 `not_found`
 *   3. a POST body `application/x-www-form-urlencoded` or
 *      `multipart/form-data` (what a form and RFC 8058 send)   → 415 `content_type`
 *
 * No login check on purpose — Bootstrap refuses to boot the mark on an action whose required role
 * is not `guest` ({@see CapabilityPostAction}). No CSRF check: the only authority is the token in
 * the path, which a cross-site attacker does not have. Whether the token is VALID the guard cannot
 * know — the action resolves it again, on every request.
 *
 * {@see finish()} puts `Cache-Control: no-store` on a redirect answer (an HTML answer gets it on
 * every session-free branch from the Dispatcher).
 */
final class CapabilityPostGuard implements RequestGuardInterface
{
    /**
     * The shortest slug that can carry an unguessable token: 32 characters are 128 bits as hex,
     * 192 as base64url. A structural floor only — it turns a truncated or guessed path away before
     * the action, it proves nothing. The newsletter's tokens (`{recipientId}.{43 base64url}`) have
     * at least 45.
     */
    public const MIN_TOKEN_LENGTH = 32;

    public const ALLOW = 'GET, HEAD, POST';

    /** The bodies a form and an RFC 8058 one-click POST send — no JSON, no text/plain. */
    public const BODY_TYPES = ['application/x-www-form-urlencoded', 'multipart/form-data'];

    public function enforce(): ?ResponseInterface
    {
        $request = DI::getRequest();

        if (!in_array($request->getMethod(), ['get', 'head', 'post'], true)) {
            return $this->refuse('method', 405, ['Allow' => self::ALLOW]);
        }

        $slugs = $request->getSlugs();
        if (count($slugs) !== 1 || strlen((string) $slugs[0]) < self::MIN_TOKEN_LENGTH) {
            return $this->refuse('not_found', 404);
        }

        if ($request->isPost() && !in_array($request->getContentType(), self::BODY_TYPES, true)) {
            return $this->refuse('content_type', 415);
        }

        return null;
    }

    /** Called by the Dispatcher with the action's answer: a redirect is never stored either. */
    public function finish(ResponseInterface $response): ResponseInterface
    {
        if ($response instanceof RedirectResponse) {
            $response->noStore();
        }

        return $response;
    }

    /** @param array<string,string> $extra */
    private function refuse(string $reason, int $status, array $extra = []): JsonResponse
    {
        return new JsonResponse(
            ['status' => 'error', 'reason' => $reason],
            $status,
            ['Cache-Control' => 'no-store'] + $extra
        );
    }
}
