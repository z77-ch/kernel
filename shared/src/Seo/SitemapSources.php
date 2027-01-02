<?php

namespace Z77\Shared\Seo;

use Z77\Core\Services\LayoutManager;
use Z77\Core\Services\ModuleManager;
use Z77\Shared\Libraries\Convention\Naming;

/**
 * The registry of the {@see SitemapSource} classes, the pattern of `ProjectChecks`. Two additive
 * places per module: the key `sitemapSources` of the module config, and — for a project, without
 * copying that config — the extension file `App/Config/sitemapSourcesConfig.inc.php`:
 *
 * ```php
 * // override/z77/module/frontend/src/App/Config/sitemapSourcesConfig.inc.php
 * return [\App\Seo\ProjectPages::class];
 * ```
 *
 * The pages of a source belong to a public view area, which decides their languages: the source's
 * module itself, or the module whose layout its DEFAULT controller wears (`layoutModule`,
 * LAYOUT-MODULE-001). Neither public → refused here, as is every class that could not be asked.
 */
final class SitemapSources
{
    public const CONFIG_KEY = 'sitemapSources';

    /** @var array<class-string<SitemapSource>, array{source: SitemapSource, area: string}> */
    private array $sources = [];

    private function __construct(private ModuleManager $modules)
    {
    }

    public static function fromModules(ModuleManager $modules): self
    {
        $registry = new self($modules);
        foreach ($modules->getModuleKeys() as $moduleKey) {
            $declared = $modules->getModuleConfig($moduleKey)?->get(self::CONFIG_KEY, []) ?? [];
            $lists    = $declared === [] ? [] : [self::CONFIG_KEY . " of module '{$moduleKey}'" => $declared];
            foreach ($lists + $modules->getConfigExtensions($moduleKey, self::CONFIG_KEY) as $origin => $classes) {
                $registry->add($moduleKey, $classes, $origin);
            }
        }

        return $registry;
    }

    /** @return list<array{source: SitemapSource, area: string}> area = the public view area its pages stand in */
    public function all(): array
    {
        return array_values($this->sources);
    }

    private function add(string $moduleKey, mixed $classes, string $origin): void
    {
        if (!is_array($classes) || !array_is_list($classes)) {
            throw new \RuntimeException("❌ {$origin} must be a list of " . SitemapSource::class . ' classes.');
        }
        foreach ($classes as $class) {
            if (!is_string($class) || !class_exists($class)) {
                throw new \RuntimeException("❌ {$origin} names a non-existent class: " . var_export($class, true));
            }
            if (!is_subclass_of($class, SitemapSource::class)) {
                throw new \RuntimeException("❌ {$origin} names {$class}, which does not implement " . SitemapSource::class . '.');
            }
            $reflection = new \ReflectionClass($class);
            if (!$reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
                throw new \RuntimeException("❌ {$origin} names {$class}, which cannot be instantiated without arguments — a source reaches its services through DI.");
            }
            $this->sources[$class] ??= ['source' => new $class(), 'area' => $this->areaOf($moduleKey, $origin)];
        }
    }

    private function areaOf(string $moduleKey, string $origin): string
    {
        $public = $this->modules->getPublicViewAreaKeys();
        if (in_array($moduleKey, $public, true)) {
            return $moduleKey;
        }
        $worn = LayoutManager::layoutModuleOf(
            $moduleKey,
            Naming::toCamelCase($this->modules->getDefaultGroup($moduleKey)),
            Naming::toCamelCase($this->modules->getDefaultController($moduleKey)) . 'Controller'
        );
        if (!in_array($worn, $public, true)) {
            throw new \RuntimeException("❌ {$origin}: module '{$moduleKey}' is no public view area and its default controller wears no public layout — its pages cannot stand in a sitemap. Register the source under the module whose pages it names.");
        }

        return $worn;
    }
}
