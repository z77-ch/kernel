<?php
namespace Z77\Core\Services;

use Z77\Core\Controller\ControllerHandler,
    Z77\Shared\Attributes\CapabilityPost,
    Z77\Shared\Attributes\CrossOriginPost,
    Z77\Shared\Attributes\Csrf,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Attributes\Page,
    Z77\Shared\Attributes\Stateless
;

/**
 * Reads the #[CapabilityPost] mark of the current action (security.md «capability POST»), for
 * Bootstrap after the route lock and BEFORE the cross-origin door and any session service exist.
 * The sibling of {@see StatelessAction}: the same session-free branch, which also takes a POST.
 *
 * A wrong declaration is a config error and THROWS at boot, never a 403 at run time — the mistake
 * is in the code, not in the request:
 *
 *   - the mark on a class (it opens ONE method, never a controller);
 *   - on the same method `#[Csrf]` (needs a session), `#[CrossOriginPost]` (the door for foreign
 *     forms, another branch), `#[Stateless]` (reads only), `#[Fetch]` / `#[Page]` (the branch
 *     serves the one-click of a mail client in either mode), `#[HttpMethod]` (the mark defines the
 *     methods: GET, HEAD, POST);
 *   - a required role other than `guest` (the branch has no login check).
 */
final class CapabilityPostAction
{
    /** Attributes the mark excludes on its own method. */
    private const EXCLUDED = [
        Csrf::class            => '#[Csrf]',
        CrossOriginPost::class => '#[CrossOriginPost]',
        Stateless::class       => '#[Stateless]',
        Fetch::class           => '#[Fetch]',
        Page::class            => '#[Page]',
        HttpMethod::class      => '#[HttpMethod]',
    ];

    /**
     * True when the current action carries #[CapabilityPost] on its method.
     *
     * @throws \LogicException the mark on the class, an excluded attribute beside it, or a role other than guest
     */
    public static function applies(ControllerHandler $handler, ModuleManager $modules): bool
    {
        $class  = $handler->getCurrentControllerClassName();
        $method = $handler->getCurrentActionMethod();

        if ((new \ReflectionClass($class))->getAttributes(CapabilityPost::class) !== []) {
            throw new \LogicException("{$class}: #[CapabilityPost] marks ONE action method, never a controller class.");
        }
        if (!method_exists($class, $method)) {
            return false;   // the Dispatcher answers «action not found»
        }
        $ref = new \ReflectionMethod($class, $method);
        if ($ref->getAttributes(CapabilityPost::class) === []) {
            return false;
        }

        foreach (self::EXCLUDED as $attribute => $name) {
            if ($ref->getAttributes($attribute) !== []) {
                throw new \LogicException("{$class}::{$method}(): #[CapabilityPost] excludes {$name} on the same method.");
            }
        }

        StatelessAction::requireGuest($handler, $modules, '#[CapabilityPost]');

        return true;
    }
}
