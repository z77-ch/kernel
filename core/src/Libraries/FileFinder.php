<?php
namespace Z77\Core\Libraries;

use Z77\Core\Config\Config,
    Z77\Shared\Libraries\Convention\Naming
;

class FileFinder
{
    private CacheManager $cacheManager;
    private ?Config $config = null;

    public function __construct(CacheManager $cacheManager)
    {
        $this->cacheManager = $cacheManager;
    }

    /**
     * Loads fileFinder.inc.php, resolves namespace paths against the filesystem,
     * and caches the result for the request lifetime.
     */
    private function resolveConfig(): Config
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $cached = $this->cacheManager->data()->get(self::class, ['config']);
        if ($cached instanceof Config) {
            $this->config = $cached;
            return $cached;
        }

        // Split layout (ADR-036): generated → config/vendor/, legacy flat fallback.
        $configFile = \Z77\Shared\Libraries\ConfigLocator::path('fileFinder.inc.php');
        if ($configFile === null) {
            throw new \RuntimeException('Missing config file. Run composer run-script post-install-cmd.');
        }

        $raw = require $configFile;
        $cfgReader = new Config($raw);
        $namespacePaths = [];

        $sourceRoots = self::sourceRoots($cfgReader->getResourceDir());

        foreach ($cfgReader->getNamespaces() as $namespace => $resources) {
            foreach ($resources as $resource => $paths) {
                foreach ($paths as $path) {
                    $exists = $resource === 'sourcePaths'
                        ? self::hasAnyDir($path, $sourceRoots)
                        : (bool) realpath($path);

                    if (!$exists) {
                        continue; // path does not exist — skip silently (e.g. module has no assets)
                    }

                    $namespacePaths[$namespace][$resource][] = $path;
                }
            }
        }

        $this->config = new Config(array_merge($raw, ['namespacePaths' => $namespacePaths]));
        $this->cacheManager->data()->set(self::class, ['config'], $this->config, true);

        return $this->config;
    }

    /**
     * The directories below a source path that make it count: the class and config root
     * (`resourceDir.sourceDir`, e.g. `src`) and the resource root (first segment of
     * `resourceDir.tplDir`, e.g. `res` — templates, dictionaries, PDF fonts, migrations).
     *
     * Either one is enough. A template-only override has no `src/`, and git carries no
     * empty directory, so a check on `src/` alone dropped such an override silently after
     * a checkout or deploy (BOOT-FILEFINDER-SRC-001). Registering a path without `src/`
     * grants it no classes: class autoload is Composer's, and a source lookup below the
     * missing `src/` simply misses and falls through to the next path.
     *
     * @return list<string>
     */
    private static function sourceRoots(array $resourceDirs): array
    {
        $tplDir = trim((string) ($resourceDirs['tplDir'] ?? ''), '/');
        $roots  = [
            trim((string) ($resourceDirs['sourceDir'] ?? ''), '/'),
            $tplDir === '' ? '' : explode('/', $tplDir)[0],
        ];

        return array_values(array_unique(array_filter($roots, static fn(string $r): bool => $r !== '')));
    }

    /** @param list<string> $dirs */
    private static function hasAnyDir(string $path, array $dirs): bool
    {
        foreach ($dirs as $dir) {
            if (realpath($path . '/' . $dir)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Core lookup: walks registered paths for the given namespace and resource type,
     * returns the absolute path of the first matching file.
     */
    private function findFirstMatch(
        string $fileName,
        string $nameSpace,
        string $resourceType,
        string $subDir = '',
        bool $throwError = true,
        bool $cachePersist = true
    ): ?string {
        $ns = Naming::toNamespaceString($nameSpace);

        $key = [$ns, $resourceType, $subDir, $fileName];
        $cached = $this->cacheManager->data()->get(self::class, $key);

        if ($cached !== null) {
            return $cached;
        }

        $paths = $this->getBasePaths($ns, $resourceType);

        if (empty($paths)) {
            if ($throwError) {
                throw new \RuntimeException(
                    "Namespace '{$ns}' has no registered {$resourceType} paths. " .
                    "Check config/vendor/fileFinder.inc.php."
                );
            }
            return null;
        }

        foreach ($paths as $p) {
            $fullPath = rtrim($p, '/') . ($subDir !== '' ? "/{$subDir}" : '') . "/{$fileName}";

            if (is_file($fullPath)) {
                $this->cacheManager->data()->set(self::class, $key, $fullPath, $cachePersist);
                return $fullPath;
            }
        }

        if ($throwError) {
            throw new \RuntimeException(
                "File '{$fileName}' not found in: " . implode(', ', $paths) . " (namespace '{$ns}')."
            );
        }
        return null;
    }

    public function getFirstAssetMatch(
        string $fileName,
        string $nameSpace,
        bool $throwError = true,
        bool $cachePersist = true
    ): ?string {
        return $this->findFirstMatch(
            fileName: $fileName,
            nameSpace: $nameSpace,
            resourceType: 'assetPaths',
            throwError: $throwError,
            cachePersist: $cachePersist
        );
    }

    public function getFirstSourceMatch(
        string $fileName,
        string $nameSpace,
        bool $throwError = true,
        bool $cachePersist = true
    ): ?string {
        $cfg = $this->resolveConfig();

        return $this->findFirstMatch(
            fileName: $fileName,
            nameSpace: $nameSpace,
            resourceType: 'sourcePaths',
            subDir: $cfg->getResourceDir()['sourceDir'],
            throwError: $throwError,
            cachePersist: $cachePersist
        );
    }

    /**
     * Every match of $fileName under the namespace's source paths, in lookup order
     * (override first, package last) — for ADDITIVE configs where each source
     * contributes (e.g. `App/Config/doctrineEntitiesConfig.inc.php`, see
     * ModuleManager::collectEntityClasses()), unlike getFirstSourceMatch(), where
     * the first match replaces the rest. Not cached: callers memoize the result.
     *
     * @return list<string> absolute file paths
     */
    public function getAllSourceMatches(string $fileName, string $nameSpace): array
    {
        $sourceDir = $this->resolveConfig()->getResourceDir()['sourceDir'];
        $matches   = [];
        foreach ($this->getBasePaths($nameSpace, 'sourcePaths') as $p) {
            $fullPath = rtrim($p, '/') . "/{$sourceDir}/{$fileName}";
            if (is_file($fullPath)) {
                $matches[] = $fullPath;
            }
        }
        return $matches;
    }

    public function getFirstTplMatch(
        string $fileName,
        string $nameSpace,
        bool $throwError = true,
        bool $cachePersist = true
    ): ?string {
        $cfg = $this->resolveConfig();

        return $this->findFirstMatch(
            fileName: $fileName,
            nameSpace: $nameSpace,
            resourceType: 'sourcePaths',
            subDir: $cfg->getResourceDir()['tplDir'],
            throwError: $throwError,
            cachePersist: $cachePersist
        );
    }

    /** The template directory below each source path (`resourceDir.tplDir`, e.g. `res/view/templates`). */
    public function getTplDir(): string
    {
        return trim((string) $this->resolveConfig()->getResourceDir()['tplDir'], '/');
    }

    public function getBasePaths(string $ns, string $resourceType): array
    {
        $ns = Naming::toNamespaceString($ns);
        return $this->resolveConfig()->getNamespacePaths()[$ns][$resourceType] ?? [];
    }

    public function getAbsPath(string $subDir, bool $mkdir = false): string
    {
        $absPath = ABS_BASE_PATH . '/' . ltrim($subDir, '/');
        if (!is_dir($absPath) && $mkdir && !mkdir($absPath, 0755, true) && !is_dir($absPath)) {
            throw new \RuntimeException(sprintf('Could not create directory %s', $absPath));
        }
        return $absPath;
    }

    public function getAllNamespaces(): array
    {
        return $this->resolveConfig()->getNamespacePaths();
    }
}
