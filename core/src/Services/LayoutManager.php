<?php

namespace Z77\Core\Services;

use Z77\Core\DI,
    Z77\Core\Config\Config,
    Z77\Core\Exception\LayoutManagerException,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Controller\ControllerHandler,
    Z77\Core\Http\RequestMode,
    Z77\Shared\Libraries\Convention\Naming,
    Z77\Shared\Libraries\Convention\LayoutDefaults
;

/**
 * LayoutManager
 *
 * Builder for HTML layout configuration. Responsibilities:
 * - Loads layout configuration (skeleton, partials, assets) for the current module/controller
 * - Manages CSS and JS assets (add, remove, versioning)
 * - Manages partial template paths (add, remove)
 * - Hands off a fully configured snapshot to HtmlView for rendering
 *
 * Not responsible for: rendering itself (HtmlView does that), JSON, file
 * downloads, redirects, PDF, email — those are handled by their respective
 * Response types.
 *
 * Lifecycle:
 *   1. construct (in AbstractBaseController::run)
 *   2. initialize (lazy, via AbstractBaseController::html)
 *   3. addCss / addJs / addPartials may run from action and postExecute
 *   4. buildView (in HtmlResponse::getHtml — at send-time)
 */
class LayoutManager
{
    private string $module;
    private string $group;
    private string $controller;
    private string $action;
    private string $nameSpace;

    /** The module whose layout the page wears; null until {@see getLayoutModule()} read it. */
    private ?string $layoutModule = null;

    private array $partialFilePaths = [];
    private string $documentTplPath = '';
    private StylesheetManager $stylesheetManager;
    private JavascriptManager $javascriptManager;

    private array $assets = ['css' => [], 'js' => []];

    /**
     * Page mode: the `body.main` partials a layout config set before the action ran
     * (the fragment pattern pins the screen's list template for EVERY action).
     * Read by {@see hasPage()} after the action.
     */
    private array $configuredMain = [];

    /** Page mode: no config set `body.main` and the action has no `{action}.tpl.php`. */
    private bool $actionTemplateMissing = false;

    /** Page mode: the action dropped `body.main` after initialize() and built its own page. */
    private bool $mainReplaced = false;

    /** Fetch mode: initialize() set the fetch skeleton only — `main` is settled after the action by {@see completeFetchMain()}. */
    private bool $fetchMode = false;

    // -------------------------------------------------------------------------
    // Construction
    // -------------------------------------------------------------------------

    public function __construct(
        private ControllerHandler $controllerHandler,
        private bool $debug = false
    ) {
        $controllerFqcn   = $this->controllerHandler->getCurrentControllerClassName();
        $this->module     = $this->controllerHandler->getCurrentModule();
        $this->group      = Naming::toControllerGroupSegment($controllerFqcn);
        $this->controller = Naming::toClassBaseName($controllerFqcn);
        $this->action     = $this->controllerHandler->getCurrentActionMethod();
        $this->nameSpace  = Naming::toNamespaceString(['Z77', 'Module', $this->module]);

        $assetVersion             = new AssetVersionService($this->debug);
        $assetCleaner             = new AssetCleaner();
        $this->stylesheetManager  = new StylesheetManager($assetVersion, $assetCleaner);
        $this->javascriptManager  = new JavascriptManager($assetVersion, $assetCleaner, $this->debug);
    }

    // -------------------------------------------------------------------------
    // Initialisation — called once by AbstractBaseController before the action
    // -------------------------------------------------------------------------

    /**
     * Reads layout configuration for the current module and controller.
     * Sets skeleton template, partials, and assets.
     *
     * Fetch mode: only sets the fetch skeleton, skips config loading — after the
     * action, completeFetchMain() fills an empty `main` (LISTING-FETCH-001).
     * Page mode:
     *   1. Module config Ui/Config/layoutConfig.inc.php — required, defines defaults; the own
     *      module's, or the one of the module the controller config names ({@see getLayoutModule()})
     *   2. Controller config Ui/Config/{controller}Config.inc.php — optional, extends/overrides
     *   3. Default skeleton fallback if no config set one
     *   4. Action template fallback if body.main is empty — none found is not an
     *      error here: the action may be a dialog, see hasPage()
     *
     * After initialize(), the action may still extend the layout, e.g.:
     *   $this->layoutManager->addPartials('sidebar', 'partials', $ns,
     *       section: 'sidebar', level: 'body');
     */
    public function initialize(): self
    {
        if (DI::getRequest()->getMode() === RequestMode::Fetch) {
            $this->setFetchSkeleton();
            $this->fetchMode = true;
            return $this;
        }

        foreach ($this->layoutConfigs() as [$layoutConfig, $nameSpace]) {
            $this->applyLayoutConfig($layoutConfig, $nameSpace);
        }

        if ($this->documentTplPath === '') {
            $this->setSkeletonTemplate();
        }

        $this->configuredMain = $this->partialFilePaths['body']['main'] ?? [];
        $this->mainReplaced   = false;
        if ($this->configuredMain === []) {
            try {
                $this->addPartials(
                    $this->action,
                    $this->controllerTplDir(),
                    $this->nameSpace
                );
            } catch (LayoutManagerException) {
                // A dialog action (edit, add, confirm*, an actions hub) has no page
                // template — its form is added by the action. The controller asks
                // hasPage() after the action and answers a page request with a
                // redirect instead of a 500 (MODAL-PAGE-001, fetch.md).
                $this->actionTemplateMissing = true;
            }
        }

        // Dev tool: partial-label overlay script (gate: DEBUG + admin + user preference).
        // Missing deployment must not take a page down — tool goes silently off.
        if (PartialLabels::active()) {
            try {
                $this->addJs('partial-labels', 'Z77\\Shared');
            } catch (LayoutManagerException $e) {
                error_log(
                    'PartialLabels: overlay script not deployed to public/assets/shared/js — '
                    . $e->getMessage()
                );
            }
        }

        return $this;
    }

    /**
     * Fetch mode, after the action ran: an action that put nothing into `body.main`
     * gets what its page shows there — the `main` the layout configs pin (a
     * fragment's list), else its own `{action}.tpl.php`. A fetch region (core.js
     * «fetch regions», `refresh-region`) loads the list's own URL and takes its
     * region out of this `main`; before, the fetch skeleton answered an empty body
     * and the client fell back to a full page load (LISTING-FETCH-001).
     *
     * An action that added its own partials (a dialog, the journal's list without
     * its capture form) keeps exactly those. Only `main` is taken from the configs
     * — no skeleton, no assets, no other section: the answer stays a fragment.
     * No-op in page mode and before initialize().
     */
    public function completeFetchMain(): void
    {
        if (!$this->fetchMode || ($this->partialFilePaths['body']['main'] ?? []) !== []) {
            return;
        }

        foreach ($this->layoutConfigs() as [$layoutConfig, $nameSpace]) {
            if ($nameSpace !== $this->nameSpace) {
                continue;   // `main` is the own module's, as in applyLayoutConfig()
            }
            $entries = $layoutConfig->get(['levelElements', 'body', 'main'], []);
            foreach (is_string($entries) ? [$entries] : $entries as $entry) {
                $normalized = $this->normalizePartialEntry($entry, 'body', 'main', $nameSpace);
                $this->addPartials($normalized['name'], $normalized['path'], $normalized['nameSpace']);
            }
        }

        if (($this->partialFilePaths['body']['main'] ?? []) === []) {
            try {
                $this->addPartials($this->action, $this->controllerTplDir(), $this->nameSpace);
            } catch (LayoutManagerException) {
                // No page template either (a dialog that added nothing): the answer stays empty.
            }
        }
    }

    /**
     * Page mode, after the action ran: does `body.main` hold a page of THIS action?
     *
     * False in two cases, both «a dialog action reached as a page» (a direct URL,
     * a reload — no fetch header; MODAL-PAGE-001):
     *   - no config set `main` and the action has no `{action}.tpl.php`;
     *   - a config pinned `main` (fragment layouts pin the list for every action)
     *     and the action only APPENDED its dialog partial to the pin — the pinned
     *     list would render without its variables.
     * A page action replaces `main` (`removeSection('main')`, then its own
     * partials — journal, invoice, report pages) or leaves the pin alone (the
     * list itself, the mandator form), and stays a page.
     *
     * Always true in fetch mode and before initialize(): the question only exists
     * for a full page render.
     */
    public function hasPage(): bool
    {
        if ($this->mainReplaced) {
            return true;
        }
        if ($this->actionTemplateMissing) {
            return false;
        }
        $pinned = count($this->configuredMain);
        if ($pinned === 0) {
            return true;
        }
        $main = $this->partialFilePaths['body']['main'] ?? [];

        return !(count($main) > $pinned && array_slice($main, 0, $pinned) === $this->configuredMain);
    }

    /**
     * The layout configs in the order they apply, each with the namespace its entries default
     * to: the `Ui/Config/layoutConfig` of the layout's module (required, the defaults), then the
     * own controller's `Ui/Config/{controller}Config` (optional, extends / overrides).
     *
     * @return list<array{0: Config, 1: string}>
     */
    private function layoutConfigs(): array
    {
        $layoutNameSpace = $this->layoutNameSpace();

        return [
            [DI::getConfigManager()->getArrayConfig(
                configName: 'Ui/Config/layoutConfig',
                nameSpace: $layoutNameSpace,
                throwError: true
            ), $layoutNameSpace],
            [self::controllerLayoutConfig($this->module, $this->group, $this->controller), $this->nameSpace],
        ];
    }

    /**
     * A controller's own layout config; an empty one when the controller has none. Group-nested to
     * mirror the controller's location: `src/Ui/Config/{Group}/{controller}Config.inc.php`, or
     * `{controller}Config` when flat — two controllers may share a base name across groups.
     */
    private static function controllerLayoutConfig(string $module, string $group, string $controller): Config
    {
        return DI::getConfigManager()->getArrayConfig(
            configName: 'Ui/Config/' . ($group !== '' ? $group . '/' : '') . lcfirst($controller) . 'Config',
            nameSpace: Naming::toNamespaceString(['Z77', 'Module', $module]),
            throwError: false
        );
    }

    /**
     * The module whose layout the pages of a controller wear (LAYOUT-MODULE-001): its own, unless
     * the CONTROLLER layout config names another — `'layoutModule' => 'frontend'`. The only reader
     * of that key: {@see getLayoutModule()} asks it for the running request, the metadata list for
     * every navigation entry. Says what the config names, installed or not.
     *
     * @param string $group      as the class path writes it: `Main`, or '' for a flat controller
     * @param string $controller the class base name: `WelcomeController`
     */
    public static function layoutModuleOf(string $module, string $group, string $controller): string
    {
        return self::controllerLayoutConfig($module, $group, $controller)->get('layoutModule') ?? $module;
    }

    /**
     * The module whose layout this page wears: {@see layoutModuleOf()} of the requested controller.
     * Skeleton, sections, assets, site identity and offered languages are that module's,
     * override-first; `main`, routing, roles and page cache stay the requested module's. Not
     * installed → 404: the page has no layout to stand in. Asked through the module keys, because
     * hasModule() throws for a missing DEFAULT module, which `frontend` is on stock.
     *
     * @throws NotFoundException
     */
    public function getLayoutModule(): string
    {
        if ($this->layoutModule === null) {
            $layoutModule = self::layoutModuleOf($this->module, $this->group, $this->controller);
            if ($layoutModule !== $this->module && !in_array($layoutModule, DI::getModuleManager()->getModuleKeys(), true)) {
                throw new NotFoundException("Layout module not found: {$layoutModule}");
            }
            $this->layoutModule = $layoutModule;
        }

        return $this->layoutModule;
    }

    private function layoutNameSpace(): string
    {
        $module = $this->getLayoutModule();

        return $module === $this->module
            ? $this->nameSpace
            : Naming::toNamespaceString(['Z77', 'Module', $module]);
    }

    /**
     * Template directory for the current controller, group-nested to mirror the
     * controller's physical location (ADR-005): `{Group}/{Controller}`, or just
     * `{Controller}` for flat (group-less) controllers.
     * Used as the FileFinder sub-path for action templates and controller-owned
     * partials, e.g. `res/view/templates/Content/NavigationController/list.tpl.php`.
     */
    private function controllerTplDir(): string
    {
        return $this->group !== ''
            ? $this->group . '/' . $this->controller
            : $this->controller;
    }

    // -------------------------------------------------------------------------
    // Snapshot — called by HtmlResponse::getHtml() at send-time
    // -------------------------------------------------------------------------

    /**
     * Builds an immutable HtmlView from the current layout state.
     * Called lazily by HtmlResponse::getHtml(), after preExecute, the action,
     * and postExecute have all run — so every late asset registration is
     * captured.
     *
     * The view holds a snapshot — the LayoutManager may be discarded afterwards.
     */
    public function buildView(): HtmlView
    {
        return new HtmlView(
            skeletonPath:    $this->documentTplPath,
            partials:        $this->partialFilePaths,
            css:             $this->assets['css'],
            js:              $this->assets['js'],
            nameSpace:       $this->nameSpace,
            layoutNameSpace: $this->layoutNameSpace(),
        );
    }

    // -------------------------------------------------------------------------
    // Skeleton template
    // -------------------------------------------------------------------------

    /**
     * Sets the skeleton template by name.
     * Resolves the file path via FileFinder.
     */
    public function setSkeletonTemplate(
        string $name = LayoutDefaults::SKELETON,
        ?string $nameSpace = null
    ): void {
        try {
            $this->documentTplPath = DI::getFileFinder()->getFirstTplMatch(
                $name . '.tpl.php',
                $nameSpace ?? $this->nameSpace
            );
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(
                "Skeleton template '{$name}' not found: {$e->getMessage()}",
                0,
                $e
            );
        }
    }

    /**
     * The fetch skeleton is only `$main`, so a module need not bring its own: without one the
     * kernel's stands in. A module without it answered every fetch that reached one of its pages
     * with a 500, such as a redirect to its login that the browser followed.
     */
    private function setFetchSkeleton(): void
    {
        try {
            $this->setSkeletonTemplate(LayoutDefaults::FETCH_SKELETON);
        } catch (\RuntimeException) {
            $this->setSkeletonTemplate(LayoutDefaults::FETCH_SKELETON, 'Z77\Shared');
        }
    }

    // -------------------------------------------------------------------------
    // Partial templates
    // -------------------------------------------------------------------------

    /**
     * Adds one or more partial templates to a level/section slot.
     * Resolves paths via FileFinder.
     *
     * @param array|string $partials  Partial name(s) without extension
     * @param string|null  $path      Sub-path within templates directory
     * @param string|null  $nameSpace Module namespace to search in
     * @param string       $section   Slot within level: 'main', 'header', 'footer', ...
     * @param string       $level     Template level: 'body' or 'head'
     */
    public function addPartials(
        array|string $partials,
        ?string $path = null,
        ?string $nameSpace = null,
        string $section = 'main',
        string $level = 'body',
    ): void {
        foreach ((array) $partials as $partialFile) {
            try {
                $filePath = DI::getFileFinder()->getFirstTplMatch(
                    $path . '/' . $partialFile . '.tpl.php',
                    $nameSpace
                );
            } catch (\RuntimeException $e) {
                throw new LayoutManagerException(
                    "Partial '{$partialFile}' not found in namespace {$nameSpace}, path: {$path}.",
                    0,
                    $e
                );
            }
            $this->partialFilePaths[$level][$section][] = $filePath;
        }
    }

    /**
     * Removes a complete section (and all its partials) from a level.
     * Use case: action wants to drop a default section provided by module config,
     * e.g. removing the sidebar for a fullwidth landing page.
     */
    public function removeSection(string $section, string $level = 'body'): void
    {
        unset($this->partialFilePaths[$level][$section]);
        if ($level === 'body' && $section === 'main') {
            $this->mainReplaced = true;   // the action builds its own page (hasPage())
        }
    }

    // -------------------------------------------------------------------------
    // CSS assets
    // -------------------------------------------------------------------------

    /**
     * Adds a versioned CSS file to the asset list.
     * Resolves via StylesheetManager. Prevents duplicates by resolved path.
     */
    public function addCss(string $name, string $nameSpace, string $mediaQueryOption = ''): void
    {
        try {
            $filePath = $this->stylesheetManager->getVersionedCss(
                baseName: $name,
                nameSpace: $nameSpace
            );
            $webPath = $this->toWebPath($filePath);
            if (!in_array($webPath, array_column($this->assets['css'], 'path'), true)) {
                $this->assets['css'][] = [
                    'name'             => $name,
                    'path'             => $webPath,
                    'mediaQueryOption' => $mediaQueryOption,
                ];
            }
        } catch (\RuntimeException $e) {
            throw new LayoutManagerException(
                "CSS file 'css/{$name}.css' not found in assets directory.",
                0,
                $e
            );
        }
    }

    /**
     * Generates a CSS file from a PHP template and runtime data, then registers it as a CSS asset.
     * Version must come from the caller — typically max(updatedAt) of the driving entities, OR a
     * pure function of the driving data (e.g. an entity count) when the CSS depends on nothing
     * else: a count version never regenerates needlessly and cannot go backwards on a delete the
     * way max(updatedAt) can (see docs/01-handbook/patterns/slider.md).
     * If the versioned file already exists it is reused without re-rendering.
     *
     * Template path convention: res/view/templates/{group}/{controller}/css/{template}.css.tpl.php
     * Use case: CSS-only sliders where selectors and values depend on DB entities
     * (image count, indices, paths). Not suitable for static CSS — use addCss() for that.
     */
    public function createCss(
        string $name,
        string $nameSpace,
        string $template,
        array  $data,
        int    $version,
        string $mediaQueryOption = ''
    ): void {
        try {
            $filePath = $this->stylesheetManager->createCss($name, $nameSpace, $template, $data, $version);
            $webPath  = $this->toWebPath($filePath);
            if (!in_array($webPath, array_column($this->assets['css'], 'path'), true)) {
                $this->assets['css'][] = [
                    'name'             => $name,
                    'path'             => $webPath,
                    'mediaQueryOption' => $mediaQueryOption,
                ];
            }
        } catch (\RuntimeException $e) {
            throw new LayoutManagerException(
                "Generated CSS '{$name}': {$e->getMessage()}",
                0,
                $e
            );
        }
    }

    /**
     * Removes one or more CSS assets by their original name (as passed to addCss).
     */
    public function removeCss(string|array $names): void
    {
        $toRemove = (array) $names;
        $this->assets['css'] = array_values(array_filter(
            $this->assets['css'],
            fn(array $entry) => !in_array($entry['name'] ?? null, $toRemove, true)
        ));
    }

    // -------------------------------------------------------------------------
    // JS assets
    // -------------------------------------------------------------------------

    /**
     * Adds a versioned JS file to the asset list.
     * Uses minified suffix automatically (production: .min.js, debug: .js).
     * Prevents duplicates by path.
     *
     * @param string $position  'head' | 'footer' — where the <script> tag is rendered
     * @param bool   $defer     Add defer attribute (default true — non-blocking load)
     * @param bool   $async     Add async attribute (default false)
     */
    public function addJs(
        string $name,
        string $nameSpace,
        string $position = 'footer',
        bool $defer = true,
        bool $async = false
    ): void {
        try {
            $filePath = $this->javascriptManager->getVersionedJs($name, $nameSpace);
            $webPath  = $this->toWebPath($filePath);
            if (!in_array($webPath, array_column($this->assets['js'], 'path'), true)) {
                $this->assets['js'][] = [
                    'name'     => $name,
                    'path'     => $webPath,
                    'position' => $position,
                    'defer'    => $defer,
                    'async'    => $async,
                ];
            }
        } catch (\RuntimeException $e) {
            $min = $this->javascriptManager->minSuffix();
            $tried = $min !== ''
                ? "'js/{$name}{$min}.js' (unminified fallback 'js/{$name}.js' also missing)"
                : "'js/{$name}.js'";
            throw new LayoutManagerException(
                "JS file {$tried} not found in assets directory.",
                0,
                $e
            );
        }
    }

    /**
     * Resolves a JS asset to its versioned web path WITHOUT registering it as
     * a `<script>` in the page skeleton. Use this when the script is loaded
     * lazily from a fetch-mode popup via the `load-script` command — the
     * skeleton would not render it anyway, and we want to avoid polluting
     * $jsFooter with assets only relevant to modal partials.
     */
    public function resolveJsPath(string $name, string $nameSpace): string
    {
        try {
            $filePath = $this->javascriptManager->getVersionedJs($name, $nameSpace);
            return $this->toWebPath($filePath);
        } catch (\RuntimeException $e) {
            $min = $this->javascriptManager->minSuffix();
            $tried = $min !== ''
                ? "'js/{$name}{$min}.js' (unminified fallback 'js/{$name}.js' also missing)"
                : "'js/{$name}.js'";
            throw new LayoutManagerException(
                "JS file {$tried} not found in assets directory.",
                0,
                $e
            );
        }
    }

    /**
     * Removes one or more JS assets by their original name (as passed to addJs).
     */
    public function removeJs(string|array $names): void
    {
        $toRemove = (array) $names;
        $this->assets['js'] = array_values(array_filter(
            $this->assets['js'],
            fn(array $entry) => !in_array($entry['name'] ?? null, $toRemove, true)
        ));
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Applies a layout config (module or controller level) to skeleton, partials, and assets.
     *
     * Merge behavior on repeated apply:
     * - Skeleton: overwritten — last apply wins
     * - Partials: appended per (level, section) — multiple partials accumulate
     * - CSS / JS: appended with deduplication by resolved file path
     *
     * Body section keys are free-form (header, main, footer, sidebar, ...) and become
     * template variables in the skeleton. Reserved names (must not be used as section
     * keys): head, css, jsHead, jsFooter — these are layout system variables.
     *
     * @param string $nameSpace the module the config belongs to — the default of every entry
     *                          that names none. A borrowed layout's `body.main` is left out:
     *                          `main` is the own action's.
     */
    private function applyLayoutConfig(Config $layoutConfig, string $nameSpace): void
    {
        $documentName = $layoutConfig->get(['documentTpl', 'name'], null);
        if ($documentName !== null) {
            $this->setSkeletonTemplate($documentName, $layoutConfig->get(['documentTpl', 'nameSpace'], $nameSpace));
        } elseif (!$this->documentTplPath) {
            $this->setSkeletonTemplate(nameSpace: $nameSpace);
        }

        foreach ($layoutConfig->get('levelElements', []) as $level => $sections) {
            foreach ($sections as $section => $entries) {
                if ($level === 'body' && $section === 'main' && $nameSpace !== $this->nameSpace) {
                    continue;
                }
                // String shortcut: 'meta' => 'partials/head/meta'
                // Array shortcut: 'main' => ['partials/intro', 'partials/cta']
                // Full form:      'sidebar' => [['nameSpace' => '…', 'path' => '…', 'name' => '…']]
                // Mix:            'main' => ['partials/intro', ['nameSpace' => '…', …]]
                $entries = is_string($entries) ? [$entries] : $entries;

                foreach ($entries as $entry) {
                    $normalized = $this->normalizePartialEntry($entry, $level, $section, $nameSpace);
                    $this->addPartials(
                        $normalized['name'],
                        $normalized['path'],
                        $normalized['nameSpace'],
                        $section,
                        $level
                    );
                }
            }
        }

        $this->loadCssFromConfig($layoutConfig->get('styleSheets', []), $nameSpace);
        $this->loadJsFromConfig($layoutConfig->get('javascripts', []), $nameSpace);
    }

    /**
     * Normalizes a single partial entry from layoutConfig to {nameSpace, path, name}.
     * Accepts string shortcut ('partials/head/meta') or full array form.
     */
    private function normalizePartialEntry(mixed $entry, string $level, string $section, string $nameSpace): array
    {
        if (is_string($entry)) {
            $entry = trim($entry);
            if ($entry === '') {
                throw new LayoutManagerException(
                    "Empty partial entry at level:{$level}, section:{$section}"
                );
            }
            $lastSlash = strrpos($entry, '/');
            return [
                'nameSpace' => $nameSpace,
                'path'      => $lastSlash !== false ? substr($entry, 0, $lastSlash) : '',
                'name'      => $lastSlash !== false ? substr($entry, $lastSlash + 1) : $entry,
            ];
        }

        if (is_array($entry)) {
            $name = $entry['name'] ?? null;
            $path = $entry['path'] ?? null;
            if (!$name || $path === null) {
                throw new LayoutManagerException(
                    "Missing 'name' or 'path' in layoutConfig level:{$level}, section:{$section}"
                );
            }
            return [
                'nameSpace' => $entry['nameSpace'] ?? $nameSpace,
                'path'      => $path,
                'name'      => $name,
            ];
        }

        throw new LayoutManagerException(
            "Invalid layoutConfig entry at level:{$level}, section:{$section} — "
            . "expected string or array, got " . gettype($entry)
        );
    }

    private function loadCssFromConfig(array $styleSheets, string $nameSpace): void
    {
        foreach ($styleSheets as $styleSheet) {
            $this->addCss(
                $styleSheet['name'] ?? LayoutDefaults::STYLESHEET_NAME,
                $styleSheet['nameSpace'] ?? $nameSpace,
                $styleSheet['media'] ?? ''
            );
        }
    }

    private function loadJsFromConfig(array $javascripts, string $nameSpace): void
    {
        foreach ($javascripts as $javascript) {
            $this->addJs(
                name:      $javascript['name'],
                nameSpace: $javascript['nameSpace'] ?? $nameSpace,
                position:  $javascript['position'] ?? 'footer',
                defer:     (bool) ($javascript['defer'] ?? true),
                async:     (bool) ($javascript['async'] ?? false),
            );
        }
    }

    private function toWebPath(string $absFilePath): string
    {
        $normalized = str_replace('\\', '/', $absFilePath);
        $base       = rtrim(str_replace('\\', '/', ABS_PUBLIC_PATH), '/');
        return '/' . ltrim(substr($normalized, strlen($base)), '/');
    }
}
