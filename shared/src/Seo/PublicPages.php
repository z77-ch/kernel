<?php

namespace Z77\Shared\Seo;

use Z77\Core\Config\AuthRole;
use Z77\Core\Services\LayoutManager;
use Z77\Core\Services\ModuleManager;
use Z77\Shared\Attributes\NoIndex;
use Z77\Shared\Attributes\SlugRequired;
use Z77\Shared\Entities\Navigation;
use Z77\Shared\Libraries\Convention\Naming;
use Z77\Shared\Repositories\NavigationRepository;
use Z77\Shared\Services\AuthService;

/**
 * The pages the navigation knows, and the view area each one stands in. ONE rule for the metadata
 * list and the sitemap (SEO-AREA-001): an entry is a page when it has a route of its own and is no
 * ref; its area is the module whose layout it wears (LAYOUT-MODULE-001), which may be none that is
 * public, or one that is not installed.
 */
final class PublicPages
{
    public function __construct(
        private NavigationRepository $navigation,
        private ModuleManager $modules,
    ) {
    }

    /** @return list<Navigation> every entry that is a page, whatever its area, switched off or not */
    public function all(): array
    {
        return array_values(array_filter(
            $this->navigation->findAll(),
            static fn(Navigation $entry): bool => $entry->getRef() === null && $entry->getCanonicalUrl() !== ''
        ));
    }

    /** @return array<string, list<Navigation>> the pages of every public view area, areas in config order */
    public function byArea(): array
    {
        $areas = array_fill_keys($this->modules->getPublicViewAreaKeys(), []);
        foreach ($this->all() as $page) {
            $area = $this->areaOf($page);
            if (isset($areas[$area])) {
                $areas[$area][] = $page;
            }
        }

        return $areas;
    }

    /** The module whose layout the page wears — its own, unless its controller's layout config names another. */
    public function areaOf(Navigation $page): string
    {
        $class = $this->controllerOf($page);

        return LayoutManager::layoutModuleOf(
            $page->getModule(),
            Naming::toControllerGroupSegment($class),
            Naming::toClassBaseName($class)
        );
    }

    /** True when the code still has the page: its controller class and its action method. */
    public function exists(Navigation $page): bool
    {
        return method_exists($this->controllerOf($page), Naming::toActionMethod($page->getAction()));
    }

    /** True when the entry's own address is no page, only what stands below it ({@see SlugRequired}). The page must exist. */
    public function isSlugRequired(Navigation $page): bool
    {
        return (new \ReflectionMethod($this->controllerOf($page), Naming::toActionMethod($page->getAction())))->getAttributes(SlugRequired::class) !== [];
    }

    /** True when the page is nothing for a search engine: a guest may not open it, or it carries {@see NoIndex}. */
    public function isKeptOut(Navigation $page): bool
    {
        return !$this->isOpenToGuests($page)
            || self::isNoIndex($this->controllerOf($page), Naming::toActionMethod($page->getAction()));
    }

    /**
     * The only reader of {@see NoIndex}: the sitemap asks it for an entry, `html()` for the running
     * action. The mark of a controller class holds for every controller that extends it.
     */
    public static function isNoIndex(object|string $controller, string $actionMethod): bool
    {
        if (!method_exists($controller, $actionMethod)) {
            return false;
        }
        if ((new \ReflectionMethod($controller, $actionMethod))->getAttributes(NoIndex::class) !== []) {
            return true;
        }
        for ($class = new \ReflectionClass($controller); $class !== false; $class = $class->getParentClass()) {
            if ($class->getAttributes(NoIndex::class) !== []) {
                return true;
            }
        }

        return false;
    }

    /** The access rule AccessGuard applies to the same page, so a page behind any login is out without a list of names. */
    private function isOpenToGuests(Navigation $page): bool
    {
        $config = $this->modules->getModuleConfig($page->getModule());

        return $config !== null && AuthService::requiredRole(
            $config->get('moduleRole'),
            $config->get('controllers') ?? [],
            $page->getGroup(),
            Naming::toClassBaseName($this->controllerOf($page)),
            Naming::toActionMethod($page->getAction())
        ) === AuthRole::GUEST;
    }

    private function controllerOf(Navigation $page): string
    {
        return Naming::toControllerClassName(
            $this->modules->getNamespacePrefix($page->getModule()),
            $page->getGroup(),
            $page->getController()
        );
    }
}
