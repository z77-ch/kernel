<?php
namespace Z77\Core\Services;

use Z77\Core\DI,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Core\Http\Response\ResponseInterface
;

/**
 * Guard of a #[Stateless] action (STATELESS-GET-001): it lets reads through and nothing else.
 *
 * The login check is not here on purpose — Bootstrap refuses to boot a stateless action whose
 * required role is not `guest` ({@see StatelessAction::requireGuest()}), so there is no role left
 * to check. A write needs a CSRF check, which needs a session; the stateless write is the
 * cross-origin door, never this branch.
 */
final class StatelessGuard implements RequestGuardInterface
{
    public function enforce(): ?ResponseInterface
    {
        if (DI::getRequest()->isReadMethod()) {
            return null;
        }

        return new JsonResponse(
            ['status' => 'error', 'reason' => 'method'],
            405,
            ['Allow' => 'GET, HEAD', 'Cache-Control' => 'no-store']
        );
    }
}
