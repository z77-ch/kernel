<?php

namespace Z77\Core\Routing;

use Z77\Core\Config\AuthRole,
    Z77\Core\DI,
    Z77\Core\Exception\ExceptionHandler,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Http\Request,
    Z77\Core\Http\RequestMode,
    Z77\Core\Http\Response\CacheMode,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Core\Http\Response\RedirectResponse,
    Z77\Core\Http\Response\PageCacheStatus,
    Z77\Core\Http\Response\ResponseInterface,
    Z77\Core\Libraries\CacheManager,
    Z77\Core\Services\CapabilityPostGuard,
    Z77\Core\Services\CrossOriginPostGuard,
    Z77\Core\Services\NavigationService,
    Z77\Core\Services\RequestGuardInterface,
    Z77\Shared\Attributes\Csrf,
    Z77\Shared\Attributes\Fetch,
    Z77\Shared\Attributes\HttpMethod,
    Z77\Shared\Attributes\Page,
    Z77\Shared\Attributes\Stateless,
    Z77\Shared\Attributes\UrlLanguage,
    Z77\Shared\Libraries\Convention\Naming,
    Z77\Shared\Stats\StatsRecorder
;

class Dispatcher
{
    private CacheManager $cacheManager;
    /** null on the stateless path — the page cache needs the session (login check). */
    private ?PageCachePolicy $policy;
    private RequestGuardInterface $guard;
    private bool $stateless;

    public function __construct(
        CacheManager $cacheManager,
        ?PageCachePolicy $policy,
        RequestGuardInterface $guard,
        bool $stateless = false
    ) {
        $this->cacheManager = $cacheManager;
        $this->policy       = $policy;
        $this->guard        = $guard;
        $this->stateless    = $stateless;
    }

    public function execute(): void
    {
        // Constraints and the guard decide on the class name alone: the controller is
        // constructed only once nothing refused the request, right before run() — a
        // project constructor never runs for a method, CSRF or role refusal
        // (DISPATCH-ORDER-001, EXT-KERNEL-03).
        $controllerClass = DI::getControllerHandler()->getCurrentControllerClassName();
        $request         = DI::getRequest();

        try {
            $this->enforceActionConstraints($controllerClass, $request);

            $denied = $this->guard->enforce();

            if ($denied !== null) {
                $response = $denied;
            } elseif ($this->stateless) {
                // Stateless route (e.g. /api): no language session, no page
                // cache, no navigation resolution — guard, action, response.
                // A #[Stateless] read may render a page or fragment (html()), so it
                // gets its navigation — without the session's ref memory
                // (STATELESS-GET-001); so may a #[CapabilityPost] action.
                if ($request->isStatelessAction() || $request->isCapabilityPost()) {
                    $this->resolveNavigation(refMemory: false);
                }

                $response = $this->runAction();

                // A stateless HTML answer is never stored: no-store unless the action
                // fixed its own freshness (an ETag fragment), as on the NewPage path.
                if ($response instanceof HtmlResponse && !$response->hasFixedCacheMode()) {
                    $response
                        ->setCacheMode(CacheMode::NoStore)
                        ->setCacheStatus(PageCacheStatus::Bypass);
                }
                if ($request->isHead() && $response instanceof HtmlResponse) {
                    $response->omitBody();
                }

                // A cross-origin door: JSON only, and the door's CORS headers on the
                // answer (CROSS-ORIGIN-POST-001).
                if ($this->guard instanceof CrossOriginPostGuard) {
                    $response = $this->guard->finish($response);
                }
                // A #[CapabilityPost] action: its redirect is not stored either (its URL
                // carries a token).
                if ($this->guard instanceof CapabilityPostGuard) {
                    $response = $this->guard->finish($response);
                }

                // HEAD: same status and headers as GET, body suppressed
                // (api-envelope-v1 — monitoring tools HEAD health endpoints).
                if ($request->isHead() && $response instanceof JsonResponse) {
                    $response->omitBody();
                }
            } else {
                // The session is started by AccessGuard above. Reconcile the request
                // language with it now — before the page-cache decision keys on the
                // language (ADR-013 / ADR-015): a URL prefix persists the choice; the
                // rendered language is never taken from the session. A remembered
                // preference only redirects the bare site root to the localized root.
                $rootRedirect = $request->applyLanguageSession(DI::getInstance()->get('SessionManager'));

                // A module may render a signed-in person in her own language instead of
                // the URL's (ADR-056) — after the session line above, so the URL prefix
                // still records what it records, and before the page-cache decision,
                // which keys on the rendered language.
                $prefixRedirect = $this->adoptAccountLanguage($request, $controllerClass);

                if ($rootRedirect !== null) {
                    $response = new RedirectResponse($rootRedirect, 302);
                } elseif ($prefixRedirect !== null) {
                    $response = new RedirectResponse($prefixRedirect, 302);
                } else {
                    $decision = $this->policy->decide($request);
                    $response = $this->resolveResponse($decision);

                    // HEAD: same headers as GET, but body is suppressed in send().
                    if ($request->isHead() && $response instanceof HtmlResponse) {
                        $response->omitBody();
                    }
                }
            }

            $response->send();

            // Web statistics — AFTER the response went out, whatever produced
            // it: a page-cache HIT or a 304 passes through here exactly like a
            // fresh render (the counter never sits inside the render path).
            $this->countVisit($request, $response);

        } catch (NotFoundException $e) {
            ExceptionHandler::handle($e);
        }

        if (DEBUG) {
            $this->cacheManager->flush();
        } else {
            register_shutdown_function(function() {
                $this->cacheManager->flush();
            });
        }
    }

    /**
     * ADR-056: in a module whose config sets `languageFromAccount` to true, a signed-in
     * request renders in the language of the account (the identity's `language`, set by the
     * module's AuthBridge) — not in the URL's. No language chosen = the default language,
     * also on a `/fr/…` URL: after sign-in the account decides, the URL only decides for a
     * guest (the login card, `/fr/member/main/login`). Without the key nothing changes —
     * the URL alone decides, as everywhere else (I18N-LANG-STABLE-001).
     *
     * After sign-in no URL carries a prefix (owner decision 2026-11-07): a
     * signed-in page view (GET/HEAD, Page mode) on a prefixed URL answers with the redirect
     * target without it — an old bookmark or a link from the login phase cleans itself up.
     * `localizedUrl()` builds no prefix there either (Translator::urlLanguage()).
     *
     * A page marked `#[UrlLanguage]` (a guest act: invitation, login card, confirmation)
     * is left alone — URL language, no redirect — whoever is signed in.
     *
     * @return ?string the prefix-less target to redirect to, else null
     */
    private function adoptAccountLanguage(Request $request, string $controllerClass): ?string
    {
        // A backend login carries no language of its own (the backend is German, the
        // admin passing through a member page keeps the URL's).
        $user = DI::getAuthService()->getCurrentUser();
        if (!$user->isLoggedIn() || $user->isBackendRealm()) {
            return null;
        }
        $config = DI::getModuleManager()->getModuleConfig($request->getModule());
        if ($config === null || $config->get('languageFromAccount', false) !== true) {
            return null;
        }
        if ($this->rendersInUrlLanguage($controllerClass)) {
            return null;
        }

        $request->adoptAccountLanguage(DI::getI18n()->resolve($user->getLanguage()));

        if (!$request->isLanguageFromUrl() || !$request->isReadMethod() || $request->getMode() !== RequestMode::Page) {
            return null;
        }
        return $request->urlWithoutLanguage();
    }

    /** `#[UrlLanguage]` on the current action, on the controller, or on one of its parents. */
    private function rendersInUrlLanguage(string $controllerClass): bool
    {
        $method = new \ReflectionMethod($controllerClass, DI::getControllerHandler()->getCurrentActionMethod());
        if ($method->getAttributes(UrlLanguage::class) !== []) {
            return true;
        }
        for ($class = new \ReflectionClass($controllerClass); $class !== false; $class = $class->getParentClass()) {
            if ($class->getAttributes(UrlLanguage::class) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * One line per counted page view (docs/topics/stats.md). Sits behind
     * send() so it can never delay or break what the visitor sees, and
     * outside resolveResponse() so a cache HIT — a real visit — is counted
     * like a rendered page. The recorder decides what counts (GET, Page mode,
     * public module, no bot, no `data-stats="off"`); this only tells it
     * whether the session is an editor's or admin's, which is never counted.
     * A stateless route (/api) has no session and no page: nothing to count.
     */
    private function countVisit(Request $request, ResponseInterface $response): void
    {
        if ($this->stateless) {
            return;
        }
        try {
            $privileged = DI::getAuthService()->getCurrentUser()->hasAtLeast(AuthRole::EDITOR);
            StatsRecorder::observe($request, $response, $privileged);
        } catch (\Throwable) {
            // A statistic is never worth a failed request — and the page is out already.
        }
    }

    /**
     * Enforces declarative constraints on the resolved action method:
     *   #[Fetch] / #[Page]     — restrict to a single RequestMode
     *   #[HttpMethod(...)]     — restrict to listed HTTP methods
     *
     * Missing attribute = no constraint = action handles dispatch itself.
     * Violation throws NotFoundException — caught by execute() and rendered
     * by ExceptionHandler (HTML for Page, JSON for Fetch).
     *
     * Reads the class name, not an instance: nothing of the controller has run yet
     * (DISPATCH-ORDER-001).
     */
    private function enforceActionConstraints(string $controllerClass, Request $request): void
    {
        $ref = new \ReflectionMethod($controllerClass, DI::getControllerHandler()->getCurrentActionMethod());

        $this->assertGuardAttributesKept($ref);

        if ($ref->getAttributes(Fetch::class) !== [] && $request->getMode() !== RequestMode::Fetch) {
            throw new NotFoundException('Action requires Fetch mode');
        }
        if ($ref->getAttributes(Page::class) !== [] && $request->getMode() !== RequestMode::Page) {
            throw new NotFoundException('Action requires Page mode');
        }

        $methodAttrs = $ref->getAttributes(HttpMethod::class);
        if ($methodAttrs !== []) {
            $allowed = $methodAttrs[0]->newInstance()->methods;
            if (!in_array(strtoupper($request->getMethod()), $allowed, true)) {
                throw new NotFoundException('Action does not accept method: ' . strtoupper($request->getMethod()));
            }
        }
    }

    /**
     * PHP does not inherit attributes: a method redeclared in a subclass or over a trait
     * method carries only its own. A redeclaration that drops a guard attribute of the
     * parent or trait declaration would silently open the action (a POST-only, token-checked
     * write answering a GET without token). So it fails fast instead — the redeclaration
     * must repeat the guard attributes (ADR-006 amendment 2026-12-12, CSRF-REDECLARE-001).
     * An unchanged inherited or trait method keeps its attributes and passes.
     *
     * @throws \LogicException naming the method and the missing attribute
     */
    private function assertGuardAttributesKept(\ReflectionMethod $effective): void
    {
        $guards = [Csrf::class, HttpMethod::class, Fetch::class, Page::class, Stateless::class];
        $name   = $effective->getName();

        for ($class = $effective->getDeclaringClass(); $class !== false; $class = $class->getParentClass()) {
            $sources = $class->getTraits();
            if ($class->getParentClass() !== false) {
                $sources[] = $class->getParentClass();
            }
            foreach ($sources as $source) {
                if (!$source->hasMethod($name) || $source->getMethod($name)->isPrivate()) {
                    continue;
                }
                $earlier = $source->getMethod($name);
                foreach ($guards as $guard) {
                    if ($earlier->getAttributes($guard) !== [] && $effective->getAttributes($guard) === []) {
                        throw new \LogicException(sprintf(
                            '%s::%s() redeclares %s::%s() without its #[%s] — repeat the guard attributes (ADR-006).',
                            $effective->getDeclaringClass()->getName(), $name, $source->getName(), $name,
                            Naming::toClassBaseName($guard)
                        ));
                    }
                }
            }
        }
    }

    /**
     * Constructs the controller and runs the action — the only place an instance is made,
     * after constraints and guard passed (DISPATCH-ORDER-001).
     */
    private function runAction(): ResponseInterface
    {
        return DI::getControllerHandler()->getCurrentControllerInstance()->run();
    }

    /**
     * Builds the response for the chosen cache mode. Each branch returns a
     * fully prepared response (cache mode + ETag where applicable) so the
     * caller only has to invoke send().
     *
     *   PageFromClientCache → empty 304 with the ETag the policy already knows
     *   PageFromCache       → load body from disk; on miss, render and store
     *   NewPage             → render fresh, no cache touched
     */
    private function resolveResponse(PageCacheDecision $decision): ResponseInterface
    {
        if ($decision->mode === PageCachePolicyMode::PageFromClientCache) {
            return HtmlResponse::notModified($decision->etag);
        }

        if ($decision->mode === PageCachePolicyMode::PageFromCache) {
            $cached = $this->cacheManager->page()->get($decision->identity);
            if ($cached !== null) {
                $cached->setCacheStatus(PageCacheStatus::Hit);
                return $cached;
            }
            // Cache miss despite policy expecting a hit — render and store.
            // The page-cache generation is read BEFORE anything is sourced: an
            // invalidation during the render makes set() refuse it (PAGE-CACHE-GEN-001).
            $generation = $this->cacheManager->page()->generation();
            // Without the session ref memory: this render enters the SHARED
            // cache, one visitor's menu path must not become everyone's.
            $this->resolveNavigation(refMemory: false);
            $response = $this->runAction();
            $this->tryStore($decision, $response, $generation);
            return $response;
        }

        // NewPage — render fresh, do not cache.
        // ⚠️ Ausser der Controller hat den Modus selbst festgelegt: manche
        // Antworten kennen ihre Frische besser als die Routing-Schicht (B3
        // liefert Fragmente mit ETag). Ohne diese Ausnahme wurde jede solche
        // Angabe hier stillschweigend auf `no-store` zurueckgedreht.
        $this->resolveNavigation();
        $response = $this->runAction();
        if ($response instanceof HtmlResponse && !$response->hasFixedCacheMode()) {
            $response
                ->setCacheMode(CacheMode::NoStore)
                ->setCacheStatus(PageCacheStatus::Bypass);
        }
        return $response;
    }

    /**
     * Resolves the routing entry and the UI cursor. A valid `?via=` is remembered
     * per target in the session and applied to later requests on that screen
     * without `via` (NAV-VIA-001). `$refMemory = false` neither reads nor writes it.
     */
    private function resolveNavigation(bool $refMemory = true): void
    {
        $request = DI::getRequest();
        $navigationService = DI::getInstance()->get('NavigationService');
        $navigationService->resolveCurrent(
            $request->getModule(),
            $request->getGroup(),
            $request->getController(),
            $request->getAction(),
            $request->getQueryParameters()
        );

        $via = $request->getGetParameter('via');
        // The session only when its ref memory is wanted: a stateless read
        // (STATELESS-GET-001) has no SessionManager registered.
        $session = $refMemory ? DI::getInstance()->get('SessionManager') : null;
        $memory  = $session?->get(NavigationService::VIA_SESSION_KEY, []) ?? [];
        $memory  = $navigationService->resolveUiCurrent($via !== null ? (int)$via : null, is_array($memory) ? $memory : []);
        $session?->set(NavigationService::VIA_SESSION_KEY, $memory);
    }

    /**
     * Stores the response in the page cache and stamps it with the resulting ETag.
     * Cache write failures (disk full, permission denied, etc.) are caught: the
     * fresh response is still served, only its caching is skipped — the request
     * succeeds even when the cache backend does not.
     *
     * $generation is the page-cache generation read before the render; set() stores
     * nothing when an invalidation moved it meanwhile (PAGE-CACHE-GEN-001).
     */
    private function tryStore(PageCacheDecision $decision, mixed $response, int $generation): void
    {
        if (!$response instanceof HtmlResponse) {
            return;
        }
        // A response whose freshness the controller decided (fixCacheMode(): a NoStore page
        // that shows a visitor's flash, an ETag fragment) is not stored and keeps its mode and
        // ETag: storing would serve one visitor's render to the next and overwrite what the
        // controller declared (CACHE-FIX-001, CACHE-FLASH-001). Only the diagnostic is ours.
        if ($response->hasFixedCacheMode()) {
            $response->setCacheStatus(PageCacheStatus::Bypass);
            return;
        }
        try {
            // A render that carries the visitor's session CSRF token (a public form
            // mounted on a cacheable action) is personal: stored, it would hand one
            // session's token to every later visitor (PAGE-CACHE-TOKEN-001, EXT-CACHE-05).
            // html() created the token for every render on this path already, so this
            // reads it; the session is open (AccessGuard).
            $token = DI::getCsrfService()->getToken();
            if ($token !== '' && str_contains($response->getHtml(), $token)) {
                static $logged = false;
                if (!$logged) {
                    $logged = true;
                    error_log('PageCache: not stored, the render carries the session CSRF token — '
                        . 'give the action a bypass in its module cache config (PAGE-CACHE-TOKEN-001).');
                }
                $response
                    ->setCacheMode(CacheMode::NoStore)
                    ->setCacheStatus(PageCacheStatus::Bypass);
                return;
            }
            $etag = $this->cacheManager->page()->set(
                $decision->identity,
                $response,
                $decision->ttl,
                $generation
            );
            if ($etag === null) {
                // An invalidation ran during the render — serve it, do not keep it.
                $response
                    ->setCacheMode(CacheMode::NoStore)
                    ->setCacheStatus(PageCacheStatus::Bypass);
                return;
            }
            $response
                ->setEtag($etag)
                ->setCacheMode(CacheMode::ServerCached)
                ->setCacheStatus(PageCacheStatus::Miss);
        } catch (\Throwable $e) {
            error_log('PageCache write failed: ' . $e->getMessage());
            $response
                ->setCacheMode(CacheMode::NoStore)
                ->setCacheStatus(PageCacheStatus::Bypass);
        }
    }
}
