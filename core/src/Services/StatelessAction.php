<?php
namespace Z77\Core\Services;

use Z77\Core\Config\AuthRole,
    Z77\Core\Controller\ControllerHandler,
    Z77\Shared\Attributes\CapabilityPost,
    Z77\Shared\Attributes\CrossOriginPost,
    Z77\Shared\Attributes\Csrf,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Attributes\Stateless,
    Z77\Shared\Libraries\Convention\Naming,
    Z77\Shared\Services\AuthService
;

/**
 * Reads the #[Stateless] mark of the current action (STATELESS-GET-001), for Bootstrap after the
 * route lock and before any session service exists. Also the one place that asks «is this action
 * public?» for every session-free branch — the cross-origin door uses it too.
 *
 * A stateless branch has no AccessGuard and therefore no login check. So an action on it MUST
 * require the role `guest`; anything else is a config error and THROWS at boot, never a 403 at
 * run time: the mistake is in the code, not in the request.
 */
final class StatelessAction
{
    /**
     * True when the current action runs stateless: the method or its class carries #[Stateless]
     * and the method is neither a #[CrossOriginPost] door nor a #[CapabilityPost] action (each has
     * its own branch — {@see CapabilityPostAction}).
     *
     * @throws \LogicException on a combination the mark excludes, or a role other than guest
     */
    public static function applies(ControllerHandler $handler, ModuleManager $modules): bool
    {
        $class  = $handler->getCurrentControllerClassName();
        $method = $handler->getCurrentActionMethod();

        // A class-level mark covers subclasses too (PHP does not inherit attributes), as
        // #[UrlLanguage] does — an unmarked subclass of a stateless controller stays
        // stateless (CSRF-REDECLARE-001).
        $onClass = false;
        for ($c = new \ReflectionClass($class); $c !== false && !$onClass; $c = $c->getParentClass()) {
            $onClass = $c->getAttributes(Stateless::class) !== [];
        }
        $ref      = method_exists($class, $method) ? new \ReflectionMethod($class, $method) : null;
        $onMethod = $ref !== null && $ref->getAttributes(Stateless::class) !== [];

        if (!$onClass && !$onMethod) {
            return false;
        }

        if ($ref !== null) {
            if ($ref->getAttributes(CapabilityPost::class) !== []) {
                if ($onMethod) {
                    throw new \LogicException("{$class}::{$method}(): #[Stateless] and #[CapabilityPost] exclude each other on one method.");
                }
                return false;   // a capability POST inside a stateless class takes its own branch
            }
            $isDoor = $ref->getAttributes(CrossOriginPost::class) !== [];
            if ($onMethod && $isDoor) {
                throw new \LogicException("{$class}::{$method}(): #[Stateless] and #[CrossOriginPost] exclude each other on one method.");
            }
            if ($isDoor) {
                return false;   // a door inside a stateless class takes the door's branch
            }
            if ($ref->getAttributes(Csrf::class) !== []) {
                throw new \LogicException("{$class}::{$method}(): #[Stateless] excludes #[Csrf] — it serves reads only.");
            }
            $methods = $ref->getAttributes(HttpMethod::class);
            if ($methods !== [] && array_diff($methods[0]->newInstance()->methods, ['GET', 'HEAD']) !== []) {
                throw new \LogicException("{$class}::{$method}(): #[Stateless] allows GET and HEAD only.");
            }
        }

        self::requireGuest($handler, $modules, '#[Stateless]');

        return true;
    }

    /**
     * Throws unless the current action requires the role `guest` — a session-free branch skips
     * the login check, so it may only ever carry a public action.
     */
    public static function requireGuest(ControllerHandler $handler, ModuleManager $modules, string $mark): void
    {
        $module = $handler->getCurrentModule();
        $config = $modules->getModuleConfig($module);
        $class  = $handler->getCurrentControllerClassName();
        $method = $handler->getCurrentActionMethod();

        $role = $config === null ? '' : AuthService::requiredRole(
            $config->get('moduleRole'),
            $config->get('controllers') ?? [],
            $handler->getCurrentGroup(),
            Naming::toClassBaseName($class),
            $method
        );

        if ($role !== AuthRole::GUEST) {
            throw new \LogicException(
                "{$class}::{$method}(): {$mark} runs without a session and without a login check, "
                . "so the action must require the role '" . AuthRole::GUEST . "' — it requires '{$role}'."
            );
        }
    }
}
