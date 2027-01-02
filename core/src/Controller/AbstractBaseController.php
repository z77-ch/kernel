<?php

namespace Z77\Core\Controller;

use Z77\Core\Services\LayoutManager,
    Z77\Core\Services\MessageService,
    Z77\Core\Services\HelpService,
    Z77\Core\Http\Response\ResponseInterface,
    Z77\Core\Http\Response\HtmlResponse,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Core\Http\Response\FetchResponse,
    Z77\Core\Http\Response\FileResponse,
    Z77\Core\Http\Response\BytesResponse,
    Z77\Core\Http\Response\RedirectResponse,
    Z77\Core\Http\Response\VoidResponse,
    Z77\Core\Http\Response\NoContentResponse,
    Z77\Core\Http\Response\CacheMode,
    Z77\Core\Http\Response\PageCacheStatus,
    Z77\Core\Http\RequestMode,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Exception\LayoutManagerException,
    Z77\Shared\Libraries\Convention\Naming,
    Z77\Shared\Security\LocalPath,
    Z77\Shared\Seo\PublicPages,
    Z77\Core\DI,
    Z77\Core\Libraries\Seo\PagePreview,
    Z77\Core\Libraries\Seo\SeoLinks,
    Z77\Core\Libraries\Seo\SiteIdentity
;

/**
 * @method void preExecute()   Optional hook — runs before the action. Define in concrete controller for auth checks or shared setup. Throw an exception to abort.
 * @method void postExecute()  Optional hook — runs after the action. Define in concrete controller to add controller-wide assets or shared data.
 */
abstract class AbstractBaseController
{
    protected string $actionMethod;
    protected LayoutManager $layoutManager;
    protected MessageService $messageService;
    /** Help for the answer being built (ADR-048): `$this->help->attach(...)`. */
    protected HelpService $help;

    /**
     * What html() took from the session for the page (flashes, messages) — put
     * back when that page is not rendered after all (MODAL-PAGE-001 redirect).
     * @var array{flashes: list<array{type:string,text:string}>, messages: list<array{type:string,text:string}>}
     */
    private array $pageFeedback = ['flashes' => [], 'messages' => []];

    public function __construct(string $actionMethod)
    {
        $this->actionMethod = $actionMethod;
    }

    public function run(): ResponseInterface
    {
        $this->layoutManager = new LayoutManager(
            DI::getControllerHandler(),
            DEBUG
        );
        // A stateless request (a #[CrossOriginPost] door, CROSS-ORIGIN-POST-001) has no session:
        // MessageService and HelpService are not registered there, and an action that reaches for
        // them fails on the uninitialised property — fail fast, never a session started by accident.
        if (!DI::getRequest()->isStateless()) {
            $this->messageService = DI::getMessageService();
            $this->help           = DI::getHelpService();
        }
        // initialize() is called lazily in html() — only when HTML output is needed

        if (method_exists($this, 'preExecute')) {
            $this->preExecute();
        }

        $response = $this->execute();

        if (method_exists($this, 'postExecute')) {
            $this->postExecute();
        }

        if ($response instanceof HtmlResponse && !$this->layoutManager->hasPage()) {
            return $this->dialogPageFallback();
        }
        if ($response instanceof HtmlResponse) {
            // Fetch mode: a list action adds nothing to `main` — it gets its page's
            // `main` (the fragment pin), so a region load finds its region (LISTING-FETCH-001).
            $this->layoutManager->completeFetchMain();
        }

        return $response;
    }

    /**
     * A dialog action (edit, add, confirm*, an actions hub) reached as a PAGE — a
     * direct URL, a reload, a bookmark: no fetch header, so no dialog to fill and
     * no page template of its own (MODAL-PAGE-001, fetch.md). One answer for every
     * controller instead of a 500: 303 to the controller's `list`, the screen the
     * dialog is opened from. Only a request whose last path segment names the
     * action qualifies — under any other spelling (an alias), or for `list`
     * itself, the missing page stays the programming error it is.
     *
     * The target is built from the RESOLVED route (language prefix, module, group,
     * controller), never from the raw path: routing drops empty segments and cleans
     * the names, so `//backend@1.2.3.4/content/navigation/add` resolves locally while
     * its raw path would answer `Location: //backend@1.2.3.4/…` — a network-path
     * redirect to another host (SEC-REDIRECT-002).
     */
    private function dialogPageFallback(): RedirectResponse
    {
        $request = DI::getRequest();
        $uri     = $request->getRawRequestUri();
        $path    = rtrim(strtok($uri, '?#') ?: '', '/');
        $cut     = strrpos($path, '/');
        $last    = $cut === false ? '' : substr($path, $cut + 1);

        $refusal = "Action {$this->actionMethod} has no page template and no list to fall back to ({$uri}).";
        $refuse  = static fn(): LayoutManagerException => new LayoutManagerException($refusal);

        if ($last === ''
            || strcasecmp(Naming::toActionMethod($last), $this->actionMethod) !== 0
            || strcasecmp($this->actionMethod, Naming::toActionMethod('list')) === 0
        ) {
            throw $refuse();
        }

        // The prefix only when the URL carried one and still decides the language: a
        // module whose account language rules (ADR-056) serves its pages prefix-less.
        $segments = [$request->getModule(), $request->getGroup(), $request->getController(), 'list'];
        if ($request->isLanguageFromUrl() && !$request->isLanguageFromAccount()) {
            array_unshift($segments, $request->getLanguage());
        }
        $target = '/' . implode('/', array_map('rawurlencode', $segments));

        // Belt and braces: the resolved names are cleaned already — anything that
        // is not a plain local path still never reaches a Location header.
        if (!LocalPath::isLocal($target)) {
            throw $refuse();
        }

        // html() already took the session's flashes for this page — they belong on the list.
        foreach ($this->pageFeedback['flashes'] as $flash) {
            $this->messageService->pushFlashAfterRedirect($flash['type'], $flash['text']);
        }
        foreach ($this->pageFeedback['messages'] as $message) {
            $this->messageService->pushMessageAfterRedirect($message['type'], $message['text']);
        }

        return $this->redirect($target, 303);
    }

    private function execute(): ResponseInterface
    {
        $actionMethod = $this->actionMethod;
        if (method_exists($this, $actionMethod)) {
            return $this->$actionMethod();
        }
        throw new NotFoundException("Action not found: {$actionMethod}");
    }

    // -------------------------------------------------------------------------
    // Optional hooks — define in concrete controller if needed, do NOT call parent
    // -------------------------------------------------------------------------
    //
    // preExecute(): void
    //   Runs before the action. Use for auth checks or shared setup.
    //   Throw an exception to abort — do not return a value.
    //
    //   Example:
    //     protected function preExecute(): void {
    //         if (!$this->auth->isLoggedIn()) {
    //             throw new UnauthorizedException();
    //         }
    //     }
    //
    // postExecute(): void
    //   Runs after the action, before send(). Use to add controller-wide
    //   assets or prepare shared data for all actions in this controller.
    //
    //   Example:
    //     protected function postExecute(): void {
    //         $this->layoutManager->addJs('my-controller', $this->nameSpace);
    //     }
    //
    // -------------------------------------------------------------------------
    // Response helpers — use these in actions instead of instantiating directly
    // -------------------------------------------------------------------------

    /**
     * Returns an HTML response for the current action.
     * LayoutManager decides full page or AJAX fragment automatically.
     */
    protected function html(array $context = []): HtmlResponse
    {
        $this->layoutManager->initialize();
        $navigationService            = DI::getInstance()->get('NavigationService');
        $navigation                   = $navigationService->getCurrent();
        $language                     = DI::getRequest()->getLanguage();
        $context['navigationService'] = $navigationService;
        $context['navigation']        = $navigation;
        $context['language']          = $language;
        // ADR-056: where the account decides the language, URL links would switch nothing.
        $context['languageSwitch']    = DI::getRequest()->isLanguageFromAccount() ? [] : $this->buildLanguageSwitch($language);
        // Deferred to the first read (SeoLinks): only layouts that print the
        // canonical need the configured origin, so the backend and the setup
        // stay reachable on an installation without canonicalBaseUrl (SEC-005).
        $context['seo']               = new SeoLinks(fn() => $this->buildSeoLinks($language));
        $context['metaData']          = $navigation
            ? $navigationService->findMetaData($navigation->getId(), $language)
            : null;
        $context['site']              = $this->buildSiteIdentity($language);
        // `previewImage` is the controller's: a page's own picture (PagePreview). Deferred like `seo`.
        $context['pagePreview']       = new PagePreview(
            $context['previewImage'] ?? null,
            $navigation,
            $language,
            $this->layoutManager->getLayoutModule(),
            $context['site'],
        );
        // #[NoIndex] on the running action: the head prints it, the sitemap leaves the page out (SEO-AREA-001).
        $context['noIndex']           = PublicPages::isNoIndex($this, $this->actionMethod);
        // A #[Stateless] read (STATELESS-GET-001) renders without a session: no token, no
        // session feedback, no help — the services behind them are not registered there.
        $stateless                    = DI::getRequest()->isStateless();
        $context['csrfToken']         = $stateless ? '' : DI::getCsrfService()->getToken();
        $context['clientI18n']        = DI::getTranslator()->clientDictionary($language);

        // Consume session feedback only on full page loads; fetch-mode partials
        // (popup HTML) must not eat the buffers intended for the next page render.
        $context['_flashes']  = [];
        $context['_messages'] = [];
        if (!$stateless && DI::getRequest()->getMode() === RequestMode::Page) {
            $context['_flashes']  = $this->messageService->consumeFlashesForPage();
            $context['_messages'] = $this->messageService->consumeMessagesForPage();
            $this->pageFeedback   = ['flashes' => $context['_flashes'], 'messages' => $context['_messages']];
        }

        // Help the action attached (ADR-048): HtmlView appends it to `main` — page and fetch
        // mode alike, so a window gets it too; a skeleton reads `helpBlock` for its trigger and
        // `helpInToolbar` for where it stands (top bar, or a list's toolbar — HELP-003).
        if (!$stateless && $this->help->has()) {
            $context['helpBlock']     = $this->help->render();
            $context['helpInToolbar'] = $this->help->inToolbar();
        }

        $response = new HtmlResponse($this->layoutManager, $context);

        // A page that shows feedback (a flash, a message) is this visitor's page: it must not
        // enter the shared page cache (CACHE-FLASH-001). PageCachePolicy already bypasses when
        // feedback waits in the session; this covers what the action pushed while rendering.
        if ($context['_flashes'] !== [] || $context['_messages'] !== []) {
            $response
                ->fixCacheMode(CacheMode::NoStore)
                ->setCacheStatus(PageCacheStatus::Bypass);
        }

        // Fetch-mode partials (popup HTML) deliver in-place feedback through
        // the embedded envelope block — flashes pushed during the action are
        // dispatched by the client-side handler after the popup is mounted.
        if (!$stateless && DI::getRequest()->getMode() === RequestMode::Fetch) {
            $response
                ->setFlashes($this->messageService->consumeFlashesForEnvelope())
                ->setMessages($this->messageService->consumeMessagesForEnvelope());
        }

        return $response;
    }

    /**
     * Builds the language-switch list for the current environment (ADR-013):
     * the languages the layout's module offers (config key `languages`, opt-in) filtered to
     * the global i18n whitelist. Each item carries the target URL (same page,
     * re-prefixed) and whether it is the active language. Empty when the module
     * offers fewer than two languages → the template renders no switch.
     *
     * @return list<array{code: string, url: string, active: bool}>
     */
    /**
     * Canonical base path of the current page for canonical/hreflang + language-switch
     * links (ADR-015): the current navigation's canonical NavigationAlias path plus any
     * captured content slugs — NOT the as-requested path. A non-canonical alias (e.g.
     * `/extra` pointing at the same navigation as the canonical `/home`) must still emit
     * `/home` as its canonical. Falls back to the requested path on convention routes
     * (no navigation entry). The default-language (canonical) form; callers localize it.
     */
    private function currentCanonicalPath(): string
    {
        $request           = DI::getRequest();
        $navigationService = DI::getInstance()->get('NavigationService');
        $urlResolver       = DI::getInstance()->get('NavigationUrlResolver');
        $nav               = $navigationService->getCurrent();

        if ($nav !== null) {
            $base = $urlResolver->urlFor($nav);
            if ($base !== '') {
                $slugs = $request->getSlugs();
                return $slugs === [] ? $base : $base . '/' . implode('/', $slugs);
            }
        }
        return $request->getPathWithoutLanguage();
    }

    private function buildLanguageSwitch(string $current): array
    {
        $i18n    = DI::getI18n();
        $offered = array_values(array_filter(
            DI::getModuleManager()->getModuleLanguages($this->layoutManager->getLayoutModule()),
            fn($code) => $i18n->isValidLanguage($code)
        ));

        if (count($offered) < 2) {
            return [];
        }

        $base = $this->currentCanonicalPath();

        return array_map(fn($code) => [
            'code'   => $code,
            'url'    => localizedUrl($base, $code),
            'active' => $code === $current,
        ], $offered);
    }

    /**
     * SEO link data for the document head (ADR-014): a self-referencing canonical
     * (the localized URL of the current language — the one form the 301 funnels to)
     * plus hreflang alternates for every language the environment offers, with an
     * `x-default` pointing at the default language. Absolute URLs — hreflang requires
     * them. The canonical is always set; alternates only when the environment offers
     * more than one language (a single-language area needs no hreflang set).
     *
     * @return array{canonical: string, alternates: list<array{hreflang: string, url: string}>}
     */
    /**
     * The `site` config block (name, author, og:locale, preview image) of the layout's
     * module — {@see LayoutManager::getLayoutModule()}, normally the requested one —
     * resolved for the request language; the head partials print it as
     * `$site`. No block → SiteIdentity::empty(), and the tags that need it stay out.
     */
    private function buildSiteIdentity(string $language): SiteIdentity
    {
        $request = DI::getRequest();
        $config  = DI::getModuleManager()->getModuleConfig($this->layoutManager->getLayoutModule())?->get('site', []);

        return is_array($config) && $config !== []
            ? SiteIdentity::fromConfig($config, $language, $request->getBaseUrl())
            : SiteIdentity::empty();
    }

    private function buildSeoLinks(string $current): array
    {
        $request = DI::getRequest();
        $i18n    = DI::getI18n();
        // Configured origin, never the Host header: these URLs are rendered INTO the
        // page and the page cache keys on path only (no host), so one request with a
        // forged Host would poison the canonical/hreflang served to every visitor
        // afterwards (SEC-005).
        $origin  = $request->getBaseUrl();
        $base    = $this->currentCanonicalPath();   // canonical alias path (+ content slugs)

        $canonical = $origin . localizedUrl($base, $current);

        $offered = array_values(array_filter(
            DI::getModuleManager()->getModuleLanguages($this->layoutManager->getLayoutModule()),
            fn($code) => $i18n->isValidLanguage($code)
        ));

        if (count($offered) < 2) {
            return ['canonical' => $canonical, 'alternates' => []];
        }

        $alternates = array_map(fn($code) => [
            'hreflang' => $code,
            'url'      => $origin . localizedUrl($base, $code),
        ], $offered);

        // x-default → the default-language version (search-engine fallback target).
        $alternates[] = [
            'hreflang' => 'x-default',
            'url'      => $origin . localizedUrl($base, $i18n->getDefaultLanguage()),
        ];

        return ['canonical' => $canonical, 'alternates' => $alternates];
    }

    /**
     * Returns a FetchResponse with the current in-place flash/message buffers
     * already merged into the envelope. Controllers should push via
     * $this->messageService->pushFlash()/pushMessage() and then return
     * $this->fetch()->addCommand(...) — never instantiate FetchResponse directly.
     */
    protected function fetch(): FetchResponse
    {
        // Without a session there is no feedback to carry: the same envelope, empty
        // flashes and messages — byte-identical to a stateful answer that had none
        // (STATELESS-GET-001; a frozen client on a foreign site reads it).
        if (DI::getRequest()->isStateless()) {
            return new FetchResponse();
        }

        return (new FetchResponse())
            ->setFlashes($this->messageService->consumeFlashesForEnvelope())
            ->setMessages($this->messageService->consumeMessagesForEnvelope());
    }

    /**
     * Returns a JSON response.
     */
    protected function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }

    /**
     * Returns a file download response.
     */
    protected function file(string $path, string $filename, ?string $mimeType = null): FileResponse
    {
        return new FileResponse($path, $filename, $mimeType);
    }

    /**
     * Returns bytes that exist in memory only (a rendered PDF, an assembled
     * CSV) as a file — inline in the browser by default, $inline false = a
     * download. A file on disk goes through {@see file()}.
     */
    protected function bytes(string $content, string $filename, string $mimeType, bool $inline = true): BytesResponse
    {
        return new BytesResponse($content, $filename, $mimeType, $inline);
    }

    /**
     * Returns an HTTP redirect response.
     */
    protected function redirect(string $url, int $status = 302): RedirectResponse
    {
        return new RedirectResponse($url, $status);
    }

    /**
     * Returns a void response — no output, clean termination.
     */
    protected function void(): VoidResponse
    {
        return new VoidResponse();
    }

    /**
     * Returns a 204 No Content response — success without a body.
     * For fetch endpoints that signal "up to date / nothing to deliver"
     * (e.g. revalidation: data unchanged). Not for error cases.
     */
    protected function noContent(): NoContentResponse
    {
        return new NoContentResponse();
    }
}
