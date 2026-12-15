<?php
namespace Z77\Core;

use Z77\Core\DI,
    Z77\Core\Exception\ExceptionHandler,
    Z77\Core\Exception\FileNotFoundException,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Exception\InvalidRouteException,
    Z77\Core\Exception\LocalizedRedirectException,
    Z77\Core\Http\Response\RedirectResponse,
    Z77\Core\Http\Security\CsrfService,
    Z77\Core\Routing\Dispatcher,
    Z77\Core\Services\AccessGuard,
    Z77\Core\Services\ApiKeyGuard,
    Z77\Core\Services\CapabilityPostAction,
    Z77\Core\Services\CapabilityPostGuard,
    Z77\Core\Services\CrossOriginPostDoor,
    Z77\Core\Services\CrossOriginPostGuard,
    Z77\Core\Services\StatelessAction,
    Z77\Core\Services\StatelessGuard,
    Z77\Core\Services\MessageService,
    Z77\Core\Services\HelpService,
    Z77\Core\Services\NavigationService,
    Z77\Core\Services\NavigationUrlResolver,
    Z77\Shared\Entities\Navigation,
    Z77\Shared\Entities\NavigationAlias,
    Z77\Shared\Entities\MetaData,
    Z77\Core\Routing\AliasPathResolver,
    Z77\Core\Routing\PageCachePolicy,
    Z77\Core\Routing\Router,
    Z77\Core\Session\SessionManager,
    Z77\Shared\Auth\SessionPolicy,
    Z77\Core\Services\ModuleManager,
    Z77\Core\Services\I18n,
    Z77\Core\Services\Translator,
    Z77\Core\Services\SlugTranslator,
    Z77\Core\Services\TranslationCatalog,
    Z77\Persistence\File\Storage\FileStorage,
    Z77\Core\Controller\ControllerHandler,
    Z77\Core\Libraries\ConfigManager,
    Z77\Core\Libraries\FileFinder,
    Z77\Core\Libraries\CacheManager,
    Z77\Persistence\Resolver\DataSourceResolver,
    Z77\Persistence\Resolver\UnifiedEntityManager,
    Z77\Shared\Libraries\Convention\Naming,
    Z77\Shared\Services\AuthService,
    Z77\Shared\Services\CurrentUserService,
    Z77\Shared\Mail\EmailService
;

/**
 * Bootstrap
 *
 * Wires the DI container, loads configuration, and configures error handling.
 * Called once per request by index.php.
 *
 * Two-phase startup:
 *   __construct() — infrastructure: config, DI, error handling
 *   pullUp()      — routing: request parsing, session, router
 */
class Bootstrap
{
    /**
     * Wires infrastructure services and configures the runtime environment.
     *
     * Sequence:
     *   0. Register the uncaught-error handlers (status 500)
     *   1. Register CacheManager, FileFinder, ConfigManager in DI
     *   2. Load bootstrap config
     *   3. Define DEBUG constant and configure error reporting
     *   4. Load global helper functions
     *   5. Set timezone
     *   6. Locate log directory
     */
    public function __construct()
    {
        // 0. An uncaught error answers 500 — from the first line on, before any
        // config is read (a missing config is one of the errors it must cover).
        // DEBUG replaces the exception handler later (setOwnExceptionHandler),
        // which sets the status through the same ExceptionHandler::markFailed().
        // Not on the CLI (member-cleanup and other binaries boot this too): there
        // is no status to set, and PHP's own report + exit code 255 is the answer.
        if (PHP_SAPI !== 'cli') {
            set_exception_handler([ExceptionHandler::class, 'handleUncaught']);
            register_shutdown_function([ExceptionHandler::class, 'handleShutdown']);
        }

        // 1. Register infrastructure services
        DI::getInstance(true)
            ->set('CacheManager', CacheManager::class, true)
            ->set('FileFinder', function($c) {
                return new FileFinder($c->get('CacheManager'));
            }, true)
            ->set('ConfigManager', function($c) {
                return new ConfigManager($c->get('FileFinder'), $c->get('CacheManager'));
            }, true)
        ;
        $fileFinder = DI::getFileFinder();

        // 2. Load bootstrap config
        $bootstrapConfig = DI::getConfigManager()
            ->getBaseConfig(
                configName: 'config/bootstrap',
                cachePersist: false // never APCu-cache: bootstrap config must always be read fresh per request
            )
        ;

        // Release-local runtime state (ADR-035). Deliberately NOT configurable:
        // `var/` is part of the release-structure contract, not a project setting.
        // A configurable path could be pointed back into a shared store — which is
        // exactly the defect ADR-035 removes — and the old value would keep doing
        // so silently in every installation whose seed-once config nobody edited.
        // Same category as `vendor/`: the name is structure, not configuration.
        define('ABS_VAR_PATH', ABS_BASE_PATH . '/var');
        define('ABS_STATE_PATH', ABS_VAR_PATH . '/state');

        // 3. Configure error handling
        //
        // Both switches live in the RELEASE-LOCAL state directory, not in the shared
        // `data/`. In the release layout `data/` is one store behind two doors: a flag
        // placed there would put production into debug mode the moment the staging
        // door is switched on. `var/state/` belongs to the release the request entered
        // through, so `next` can run in debug / noindex while `current` does not.
        define('DEBUG', file_exists(ABS_STATE_PATH . '/debug.flag'));
        // Site-wide search-engine crawl block (staging / pre-launch) — flag-file
        // driven exactly like DEBUG (see metadata.md SEO-NOINDEX-001). When true the
        // frontend head emits `<meta name="robots" content="noindex, nofollow">` and
        // the backend shows a persistent Störer. Distinct from per-page MetaData.
        define('SEO_NOINDEX', file_exists(ABS_STATE_PATH . '/noindex.flag'));

        // Installation identity (ADR-030), seed-once in config/client/systemConfig.inc.php.
        // Published as a constant so a web request and a cron entry that boots the
        // framework read the same value. Loading TOLERATES an empty or absent value —
        // a fatal here would take the backend down too, i.e. the surface an operator
        // needs to fix it. Whoever USES the value throws instead (Request::getBaseUrl).
        $systemConfig = DI::getConfigManager()
            ->getBaseConfig(
                configName: 'config/systemConfig',
                throwError: false,
                cachePersist: false
            )
        ;
        define('CANONICAL_BASE_URL', rtrim(trim((string)$systemConfig->getCanonicalBaseUrl('')), '/'));

        // Release-local, for the same reason as ABS_STATE_PATH above: rendered pages
        // describe THIS release's code. Sharing them across releases let a staging
        // render reach production (ADR-035). The APCu stamp is the exception: it
        // follows the shared data and goes to `var/lib` (CacheManager, ADR-035
        // amendment 2026-12-12).
        DI::getCacheManager()->setCacheDir(ABS_VAR_PATH . '/cache');

        if (DEBUG) {
            DI::getCacheManager()->clearAllApcu();
        }

        define('ABS_PUBLIC_PATH', ABS_BASE_PATH.'/'.ltrim($bootstrapConfig->getHtmlRoot(), '/'));

        $logDir = $fileFinder->getAbsPath('/logs', true);

        ini_set('log_errors', '1');
        ini_set('error_log', $logDir . '/php-error.log');
        ini_set('display_errors', DEBUG ? '1' : '0');
        error_reporting(E_ALL);

        // 4. Load global helper functions
        require_once $fileFinder->getFirstSourceMatch(
            'autoload/preBoot/php/Functions.php',
            Naming::toNamespaceString(['Z77', 'Core'])
        );

        // 5. Set application timezone
        date_default_timezone_set($bootstrapConfig->getTimeZone());
    }

    /**
     * Registers the services that carry no HTTP context — modules, i18n,
     * translation, persistence, mail. Everything here is a lazy factory, so
     * nothing is constructed until something asks for it.
     *
     * Called as the first step of {@see pullUp()} (web) and directly by CLI
     * entry points that need the framework's service layer without a request
     * — the job runner above all (ADR-031). A generic runner cannot know what
     * an arbitrary job requires, so ADR-028's "boot only what you need" has
     * nothing to decide on; single-purpose binaries like z77-backup keep that
     * rule and do not call this.
     *
     * MUST NOT gain anything that touches Request, Session, or routing state —
     * that is what makes it callable from a CLI process.
     */
    public function pullUpServices(): void
    {
        DI::getInstance()
            ->set('ModuleManager', function($c) {
                return new ModuleManager($c->getConfigManager());
            }, true)
            ->set('I18n', function($c) {
                return new I18n($c->getConfigManager());
            }, true)
            ->set('Translator', function() {
                return new Translator();
            }, true)
            ->set('SlugTranslator', function() {
                return new SlugTranslator();
            }, true)
            ->set('TranslationCatalog', function($c) {
                return new TranslationCatalog(
                    new FileStorage(),
                    $c->get('I18n'),
                    $c->getCacheManager()
                );
            }, true)
            // Driver map: `#[Entity('<key>')]` → `Z77\Persistence\<Driver>\Bootstrap`.
            // A name here is no dependency (ADR-039): the Doctrine driver lives in
            // the separate package z77/persistence-doctrine and is booted only by
            // the first Doctrine entity; without the package that boot fails with
            // a message naming it, and an installation that touches only file
            // entities never loads it.
            ->set('DataSourceResolver', function() {
                return new DataSourceResolver(['file' => 'File', 'doctrine' => 'Doctrine']);
            }, true)
            ->set('UnifiedEntityManager', function($c) {
                return new UnifiedEntityManager($c->get('DataSourceResolver'));
            }, true)
            // The navigation/alias read side lives HERE, not in pullUp(): it is data
            // lookup, not routing state — none of these touches the Request — and
            // `localizedUrl()` needs it to tell an alias path from a technical one
            // (AliasPathResolver). A job or a mail template calls that helper without
            // a request; registered only in pullUp() it would throw there.
            ->set('NavigationUrlResolver', function($c) {
                $uem = $c->get('UnifiedEntityManager');
                return new NavigationUrlResolver(
                    $uem->getRepository(NavigationAlias::class),
                    $c->getCacheManager()
                );
            }, true)
            ->set('NavigationService', function($c) {
                $uem = $c->get('UnifiedEntityManager');
                return new NavigationService(
                    $uem->getRepository(Navigation::class),
                    $uem->getRepository(MetaData::class),
                    $c->getModuleManager(),
                    $c->get('NavigationUrlResolver'),
                    $c->getCacheManager()
                );
            }, true)
            ->set('Router', function($c) {
                return new Router(
                    $c->get('NavigationService'),
                    $c->get('NavigationUrlResolver')
                );
            }, true)
            ->set('AliasPathResolver', function($c) {
                return new AliasPathResolver(
                    $c->get('Router'),
                    $c->get('SlugTranslator'),
                    $c->get('I18n')
                );
            }, true)
            // Mail is HTTP-free by design: a job sends without a request, and
            // absolute links come from CANONICAL_BASE_URL, never from the Host
            // header (ADR-030, SEC-005).
            ->set('EmailService', function() {
                return new EmailService();
            }, true)
            // Content is consumption, not framework infrastructure: BlockRegistry
            // and ContentService are built on demand by their consumers via
            // factories (BlockRegistry::assemble() / ContentService::create()) —
            // deliberately NOT registered here. See adr-012.
        ;
    }

    /**
     * Registers routing services, parses the request, and returns the Dispatcher.
     *
     * Also defines REL_INDEX_PATH, loads autoloads, and starts the session.
     * The session is started after request parsing deliberately — routing first
     * validates that the request is valid (correct module, controller, action).
     * If routing throws, the request is rejected and no session is needed.
     * Starting the session only after a successful route match avoids unnecessary
     * session overhead (cookie, session file read/write) for invalid requests.
     *
     * @return Dispatcher
     */
    public function pullUp(): Dispatcher
    {
        define('REL_INDEX_PATH', getRelativePath(ABS_INDEX_PATH));

        $this->pullUpServices();

        // Register routing services
        $di = DI::getInstance();
        $di->set('ControllerHandler', function($c) {
                return new ControllerHandler($c->getModuleManager());
            }, true)
            ->set('Request', 'Z77\\Core\\Http\\Request', true)
            ->set('PageCachePolicy', function($c) {
                // Lazy factory: first resolved via the Dispatcher factory, at
                // which point AuthService and MessageService (registered after
                // routing) exist.
                return new PageCachePolicy(
                    $c->getModuleManager(),
                    $c->getCacheManager()->page(),
                    $c->get('AuthService'),
                    DEBUG,
                    $c->get('MessageService')
                );
            }, true)
        ;

        $request = $di->getRequest();

        try {
            $request->runParsing();
            /*
             * After Request parsing succeeded (no NotFoundException thrown),
             * lock ControllerHandler to guarantee that the current module,
             * action method, and controller class are resolved and cannot
             * be overwritten.
             */
            DI::getControllerHandler()->lock();
        } catch (LocalizedRedirectException $e) {
            // SEO single-form (ADR-014): canonical/non-localized slug reached a real
            // page → permanent redirect to its localized form. Routing-control flow,
            // not an error — emit the 301 and stop before dispatch (mirrors the
            // ExceptionHandler::handle() exit on the rejection paths below).
            (new RedirectResponse($e->getTargetUrl(), 301))->send();
            exit;
        } catch (
            NotFoundException |
            FileNotFoundException |
            InvalidRouteException $e
        ) {
            ExceptionHandler::handle($e);
        }

        // A #[CapabilityPost] action (security.md «capability POST») — read FIRST: a wrong
        // declaration (on a class, beside #[CrossOriginPost] …) throws before the door looks.
        $capabilityPost = CapabilityPostAction::applies(DI::getControllerHandler(), $di->getModuleManager());

        // A #[CrossOriginPost] door (CROSS-ORIGIN-POST-001) — decided here, after the route
        // is locked and BEFORE any session service is registered: the door never starts one.
        $crossOriginPolicy = CrossOriginPostDoor::policyFor($request, DI::getControllerHandler(), $di->getModuleManager());
        if ($crossOriginPolicy !== null) {
            $request->enterCrossOriginPost();
        } elseif (!$request->isStateless() && $capabilityPost) {
            // Same moment, same session-free branch — and the cookies are dropped here,
            // before the action could read one (Request::enterCapabilityPost()).
            $request->enterCapabilityPost();
        } elseif (!$request->isStateless()
            && StatelessAction::applies(DI::getControllerHandler(), $di->getModuleManager())
        ) {
            // A #[Stateless] read (STATELESS-GET-001), same moment: no session ever.
            $request->enterStatelessAction();
        }

        // Stateless reserved route (e.g. /api — see Request::isStateless()), a
        // cross-origin door, a #[CapabilityPost] action or a #[Stateless] read: no
        // session, no locale session, no page cache. The ApiKeyGuard /
        // CrossOriginPostGuard / CapabilityPostGuard / StatelessGuard replaces the
        // AccessGuard; everything session-bound stays deliberately
        // UNREGISTERED — a stateless code path resolving SessionManager,
        // MessageService or the page cache is a bug and must fail fast.
        if ($request->isStateless()) {
            $guardKey = match (true) {
                $crossOriginPolicy !== null      => 'CrossOriginPostGuard',
                $request->isCapabilityPost()     => 'CapabilityPostGuard',
                $request->isStatelessAction()    => 'StatelessGuard',
                default                          => 'ApiKeyGuard',
            };

            if ($crossOriginPolicy !== null) {
                $route = CrossOriginPostDoor::route($request);
                $di->set('CrossOriginPostGuard', function() use ($route, $crossOriginPolicy) {
                    return new CrossOriginPostGuard($route, $crossOriginPolicy);
                }, true);
            } elseif ($request->isCapabilityPost()) {
                $di->set('CapabilityPostGuard', function() {
                    return new CapabilityPostGuard();
                }, true);
            } elseif ($request->isStatelessAction()) {
                $di->set('StatelessGuard', function() {
                    return new StatelessGuard();
                }, true);
            } else {
                $di->set('ApiKeyGuard', function($c) {
                    return new ApiKeyGuard($c->getModuleManager());
                }, true);
            }

            $di->set('Dispatcher', function($c) use ($guardKey) {
                    return new Dispatcher(
                        $c->getCacheManager(),
                        null,               // no PageCachePolicy — it reads the session
                        $c->get($guardKey),
                        stateless: true
                    );
                }, true)
            ;

            $this->loadGlobalHelpers();

            return $di->getDispatcher();
        }

        // Session is started after routing — see method docblock for rationale
        $di->set('SessionManager', function() {
                // The installation's own session directory and file lifetime (LOGIN-SESSION-001).
                return new SessionManager(SessionPolicy::saveDir(), SessionPolicy::fromConfig()->gcMaxLifetime());
            }, true)
            ->set('MessageService', function($c) {
                return new MessageService($c->get('SessionManager'));
            }, true)
            ->set('HelpService', function() {
                return new HelpService();
            }, true)
            ->set('CsrfService', function($c) {
                return new CsrfService($c->get('SessionManager'));
            }, true)
            ->set('AuthService', function($c) {
                return new AuthService(
                    $c->get('SessionManager'),
                    $c->get('ControllerHandler')
                );
            }, true)
            ->set('CurrentUserService', function($c) {
                return new CurrentUserService(
                    $c->get('AuthService'),
                    $c->get('UnifiedEntityManager')
                );
            }, true)
            ->set('AccessGuard', function($c) {
                return new AccessGuard(
                    $c->get('AuthService'),
                    $c->get('SessionManager'),
                    $c->get('ControllerHandler'),
                    $c->get('ModuleManager'),
                    $c->get('CsrfService'),
                    $c->get('MessageService')
                );
            }, true)
            ->set('Dispatcher', function($c) {
                return new Dispatcher($c->getCacheManager(), $c->get('PageCachePolicy'), $c->get('AccessGuard'));
            }, true)
        ;

        $this->loadGlobalHelpers();

        return $di->getDispatcher();
    }

    /**
     * The template helpers (`e()`, `raw()`, `t()`, `localizedUrl()` …) without the
     * debug exception handler. A web request gets them through pullUp(); a CLI
     * entry that renders a template — the job runner sending a template mail
     * (`stats-report-mail`) — calls this after pullUpServices(). Found 2026-09-26:
     * before it, a template mail from a cron job died on «undefined function e()».
     * Static: the error alarm (ErrorAlarm) asks for them when a request failed before
     * its routing was done. Needs the FileFinder in the container, nothing else.
     */
    public static function loadTemplateHelpers(): void
    {
        $fileFinder = DI::getFileFinder();
        require_once $fileFinder->getFirstSourceMatch(
            'autoload/prod/php/Functions.php',
            Naming::toNamespaceString(['Z77', 'Core'])
        );
        require_once $fileFinder->getFirstSourceMatch(
            'autoload/prod/php/Helper.php',
            Naming::toNamespaceString(['Z77', 'Core'])
        );
    }

    /** Load global helpers — only after successful routing, before Dispatcher::execute(). */
    private function loadGlobalHelpers(): void
    {
        self::loadTemplateHelpers();
        $fileFinder = DI::getFileFinder();
        if (DEBUG) {
            require_once $fileFinder->getFirstSourceMatch(
                'autoload/debug/php/Functions.php',
                Naming::toNamespaceString(['Z77', 'Core'])
            );
            setOwnExceptionHandler();
        }
    }
}
