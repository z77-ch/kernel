<?php

namespace Z77\Core\Http;

use Z77\Core\DI,
    Z77\Core\Services\ModuleManager,
    Z77\Core\Session\SessionManager,
    Z77\Core\Controller\ControllerHandler,
    Z77\Core\Exception\NotFoundException,
    Z77\Core\Exception\InvalidRouteException,
    Z77\Core\Exception\LocalizedRedirectException,
    Z77\Core\Exception\FileNotFoundException,
    Z77\Shared\Libraries\Cleaner\StringCleaner,
    Z77\Shared\ValueObjects\UploadedFile
;

class Request {
    private string $language;
    private bool $languageFromUrl = false;
    /** ADR-056: the signed-in account's language was adopted (Dispatcher). */
    private bool $languageFromAccount = false;
    private string $module;
    private string $group;
    private string $controller;
    private string $action;

    private string $method;
    private string $rawRequestUri;
    private array $pathSegments;
    /** A path segment decoded to `/`, `\` or a control character (ROUTE-DECODE-001): runParsing() answers 404. */
    private bool $pathRejected = false;
    /** Content slugs captured after a NavigationAlias match (ADR-015); empty otherwise. */
    private array $slugs = [];
    private RequestMode $mode;
    /** True when the matched reserved route is declared `stateless` (e.g. /api). */
    private bool $statelessRoute = false;
    /** True once Bootstrap found a #[CrossOriginPost] door for this request (CROSS-ORIGIN-POST-001). */
    private bool $crossOriginPost = false;
    /** True once Bootstrap found a #[Stateless] action for this request (STATELESS-GET-001). */
    private bool $statelessAction = false;
    /** True once Bootstrap found a #[CapabilityPost] action for this request (security.md «capability POST»). */
    private bool $capabilityPost = false;
    /** True when a reserved route (e.g. /media) resolved this request. */
    private bool $reservedRoute = false;

    /** Session key under which the chosen language is remembered (ADR-013). */
    private const SESSION_LANGUAGE_KEY = 'language';


    private ModuleManager $moduleManager;
    private ControllerHandler $controllerHandler;

    public function __construct()
    {
        $this->setRawRequestUri();
        $this->method    = strtolower($_SERVER['REQUEST_METHOD'] ?? 'get');
        $this->mode      = $this->resolveRequestMode();
        $this->setPathSegments();

        $this->moduleManager = DI::getModuleManager();
        $this->controllerHandler = DI::getControllerHandler();
    }

    public function runParsing(): void
    {
        // Thrown here, not in the constructor: Bootstrap catches routing exceptions around
        // runParsing() and answers them as a 404 (ROUTE-DECODE-001).
        if ($this->pathRejected) {
            throw new NotFoundException('Malformed path segment');
        }

        $this->extractLanguage();

        // Reserved routes (ADR-017 R3): highest precedence. Structural and
        // mode-independent — resolved before NavigationAlias / static nav / convention
        // AND before the Fetch short-circuit, because a reserved URL like /media is
        // reached via <img src> (Sec-Fetch-Mode: no-cors → Fetch mode), not only by
        // browser navigation. Matched on raw post-language segments (the trailing
        // folder/file path is structural and never language-translated).
        $reserved = $this->matchReserved($this->pathSegments);
        if ($reserved !== null) {
            $this->slugs = $reserved['slugs'];
            $this->reservedRoute  = true;
            $this->statelessRoute = !empty($reserved['tuple']['stateless']);
            $this->assignModule($reserved['tuple']['module']);
            $this->assignGroup($reserved['tuple']['group']);
            $this->assignController($reserved['tuple']['controller']);
            $this->setAction($reserved['tuple']['action']);
            return;
        }

        // Fetch addresses module/group/controller/action directly — it never meets
        // the alias layer and is therefore never translated (ADR-014 amendment
        // 2026-09-17): the segments are resolved as written.
        if ($this->mode === RequestMode::Fetch) {
            $this->parsePathSegments();
            return;
        }

        $hasNavigationSegment = !empty($this->pathSegments);

        if ($hasNavigationSegment) {
            // FIRST question: is this an alias URL? (ADR-015, amended 2026-09-17.)
            // Slug translation lives entirely inside that question — a non-default
            // language is translated to look the alias up, and only an alias hit
            // adopts the translated form. Precedence after a miss: static navigation
            // → convention, both on the segments AS REQUESTED.
            $aliasMatch = DI::getAliasPathResolver()->resolve($this->pathSegments, $this->language);

            if ($aliasMatch !== null) {
                $entry = $aliasMatch['navigation'];
                // The single indexable form: /fr/kontakt → 301 /fr/contact. Only the
                // alias part is ever localized; the slugs pass through as requested.
                $this->enforceLocalizedForm($this->pathSegments, $aliasMatch['localized']);
                $this->slugs        = $aliasMatch['slugs'];
                $this->pathSegments = $aliasMatch['canonical'];
                $this->assignModule($entry->getModule());
                $this->assignGroup($entry->getGroup());
                $this->assignController($entry->getController());
                $this->setAction($entry->getAction());
                return;
            }

            // Not an alias: a technical path. No translation, hence no localized form
            // to redirect to — the technical URL of an aliased page is consolidated by
            // rel=canonical, not by a 301.
            $path  = '/' . implode('/', $this->pathSegments);
            $entry = DI::getRouter()->match($path, $_GET);

            if ($entry !== null) {
                $this->assignModule($entry->getModule());
                $this->assignGroup($entry->getGroup());
                $this->assignController($entry->getController());
                $this->setAction($entry->getAction());
                return;
            }
        }

        $this->parsePathSegments();
    }

    private function parsePathSegments(): void
    {
        $lastSegment = end($this->pathSegments);
        if ($lastSegment !== false && strpos($lastSegment, '.') !== false) {
            throw new FileNotFoundException('404');
        }

        $count = count($this->pathSegments);

        // Full 4-segment URL: assign positionally without default cascade.
        // Cascading set* methods would resolve default action in segment 2 before
        // segment 3 can set the explicit action — breaks POST-only controllers
        // like SystemController that intentionally have no defaultAction.
        if ($count >= 4) {
            $this->assignModule($this->pathSegments[0]);
            $this->assignGroup($this->pathSegments[1]);
            $this->assignController($this->pathSegments[2]);
            $this->setAction($this->pathSegments[3]);
            return;
        }

        // Partial URL (0-3 segments): cascade through defaults.
        $this->setDefaults();

        foreach ($this->pathSegments as $index => $path) {
            match ((int)$index) {
                0 => $this->setModule($path),
                1 => $this->setGroup($path),
                2 => $this->setController($path),
            };
        }
    }

    /**
     * Longest-prefix reserved-route match (ADR-017 R3). Returns the routing target
     * (4-tuple) plus the trailing segments as content slugs, or null when no reserved
     * prefix matches. Reserved routes are declared per module (`reservedRoutes` config)
     * and aggregated by {@see ModuleManager::getReservedRoutes()}.
     *
     * @param list<string> $segments canonical path segments (language already stripped)
     * @return array{tuple: array{module:string,group:string,controller:string,action:string}, slugs: list<string>}|null
     */
    private function matchReserved(array $segments): ?array
    {
        if ($segments === []) {
            return null;
        }

        $best    = null;
        $bestLen = 0;
        foreach ($this->moduleManager->getReservedRoutes() as $path => $tuple) {
            $prefix = array_values(array_filter(explode('/', $path)));
            $len    = count($prefix);
            if ($len === 0 || $len > count($segments) || $len <= $bestLen) {
                continue;
            }
            if (array_slice($segments, 0, $len) === $prefix) {
                $best    = ['tuple' => $tuple, 'slugs' => array_values(array_slice($segments, $len))];
                $bestLen = $len;
            }
        }

        return $best;
    }

    private function extractLanguage(): void
    {
        $i18n = DI::getI18n();
        $this->language = $i18n->getDefaultLanguage();

        if (empty($this->pathSegments)) {
            return;
        }

        $lang = $this->getCleanLanguage($this->pathSegments[0]);

        if ($lang) {
            $lang = strtolower($lang);
            // A two-letter alpha segment is reserved for the language. It MUST be a
            // configured language (i18n whitelist) — an unknown code is no longer
            // silently accepted (ADR-013).
            if (!$i18n->isValidLanguage($lang)) {
                throw new InvalidRouteException("Unknown language segment: {$this->pathSegments[0]}");
            }

            $this->language       = $lang;
            $this->languageFromUrl = true;
            array_shift($this->pathSegments);
            return;
        }

        if (strlen($this->pathSegments[0]) === 2) {
            throw new InvalidRouteException("Invalid language segment: {$this->pathSegments[0]}");
        }
    }

    /**
     * SEO single-form enforcement (ADR-014, 301): in a non-default language the
     * localized alias path is the one URL that should be indexed. If the page was
     * reached through any other spelling — its canonical slug (`/fr/kontakt`), a
     * partially localized one — permanently redirect to the localized form.
     *
     * Alias URLs only (amendment 2026-09-17): a technical path has no localized form.
     * The target comes from {@see \Z77\Core\Routing\AliasPathResolver::resolve()} —
     * the same class that emits URLs — so it resolves back to this very page (never a
     * redirect into a 404). Read methods only (GET/HEAD): a POST is never 301'd
     * (would drop the body).
     *
     * @param list<string> $requested the path segments (language prefix already
     *                                stripped) exactly as requested
     * @param list<string> $localized the single indexable form of the same URL
     * @throws LocalizedRedirectException when a 301 to the localized form is due
     */
    private function enforceLocalizedForm(array $requested, array $localized): void
    {
        // The default language IS canonical: it has no slug table and no localized
        // form, so it is never redirected. Only non-default languages own localized
        // URLs — this is the deliberate SEO choice (canonical = default language).
        if (!$this->isReadMethod()
            || $this->language === DI::getI18n()->getDefaultLanguage()
            || $localized === $requested) {
            return;
        }

        // The segments are percent-DECODED (setRawRequestUri) and the remainder of a
        // slug-accepting alias is entity content — spaces, umlauts. Encode per segment.
        $target = '/' . $this->language . '/' . implode('/', array_map('rawurlencode', $localized));
        // Carry the original query verbatim — $_SERVER['QUERY_STRING'] is already
        // encoded and preserves repeated keys (?tag=a&tag=b) that $_GET would collapse.
        $query = $_SERVER['QUERY_STRING'] ?? '';
        if ($query !== '') {
            $target .= '?' . $query;
        }

        throw new LocalizedRedirectException($target);
    }

    /**
     * Reconciles the request language with the session (ADR-013, revised by ADR-015).
     * Runs after the session starts (Dispatcher), before the page-cache language key.
     *
     * The rendered language of a resolved URL is ALWAYS determined by the URL itself —
     * a prefix sets it, its absence means the (canonical) default language. The session
     * NEVER overrides the rendered language of a resolved page; doing so made a
     * prefix-less canonical URL (`/home`) render in whatever language the session held,
     * so the same URL served different content (broken canonical / page-cache key).
     *
     * The remembered preference is used only to route the bare site root: a non-default
     * remembered language redirects `/` → `/{lang}` (the localized home). An explicit
     * prefix-less page (e.g. `/home`) renders the default language and is never
     * redirected — it is the stable canonical form.
     *
     * What is remembered is the language of the last PAGE the visitor looked at: a
     * prefix sets it, and a prefix-less page — the default language has no prefix —
     * resets it (I18N-SWITCH-DEFAULT-001, 2026-09-17). Without that reset the switch
     * to the default language was never remembered: `/fr` → «Deutsch» (`/home`) → logo
     * (`/`) redirected back to `/fr`. Only a real page view resets: a GET/HEAD in Page
     * mode that is not a reserved route. A Fetch call (a form's blur check posts
     * prefix-less from a French page), a POST, or a file opened from `/media` in a new
     * tab says nothing about the visitor's language and must not reset it.
     *
     * @return string|null target URL when the bare root must redirect, else null
     */
    public function applyLanguageSession(SessionManager $session): ?string
    {
        // URL prefix = explicit choice → persist it. Rendered language stays the URL's.
        if ($this->languageFromUrl) {
            $session->set(self::SESSION_LANGUAGE_KEY, $this->language);
            return null;
        }

        $remembered = $session->get(self::SESSION_LANGUAGE_KEY);

        // A prefix-less page = a default-language page = the visitor's choice now.
        if ($this->pathSegments !== []) {
            if ($remembered !== null
                && $this->mode === RequestMode::Page
                && $this->isReadMethod()
                && !$this->reservedRoute
            ) {
                $session->remove(self::SESSION_LANGUAGE_KEY);
            }
            return null;
        }

        // The bare root: the one prefix-less URL that honors the remembered preference,
        // via a redirect to the localized root. It renders the default language itself.
        if (is_string($remembered)
            && $remembered !== DI::getI18n()->getDefaultLanguage()
            && DI::getI18n()->isValidLanguage($remembered)
        ) {
            return '/' . $remembered;
        }
        return null;
    }

    /**
     * The current request path with the language prefix removed, in its canonical
     * (default-language) spelling: the alias path plus content slugs after an alias
     * hit (`/kontakt` for both `/kontakt` and `/fr/contact`), the path as requested
     * for a technical URL, `/` for the home root. Used to build language-switch
     * links that re-prefix the same page.
     */
    public function getPathWithoutLanguage(): string
    {
        return '/' . implode('/', $this->pathSegments);
    }

    /**
     * The request URI exactly as the browser sent it: language prefix and query
     * string included, still PERCENT-ENCODED (ROUTE-DECODE-001, owner 2026-12-12).
     * Ready to go back into a link, a `Location` or a log line as it is — a caller
     * MUST NOT decode it and put it back together (`?token=a%26b` stays `a%26b`).
     * Source for same-page return redirects (the admin-overlay toggle form, the
     * member tenant switch), the member language links' query and the API log.
     */
    public function getRawRequestUri(): string
    {
        return $this->rawRequestUri;
    }

    private function setAction(string $action): void
    {
        $cleanActionName = $this->cleanAndTranslate($action, 'cleanAlphaNum');
        if ($this->controllerHandler->hasAction($cleanActionName)) {
            $this->action = $cleanActionName;
            return;
        }

        throw new NotFoundException("Action not Found: $cleanActionName");
    }

    private function setController(string $controller): void
    {
        $cleanController = $this->cleanAndTranslate($controller, 'cleanAlphaNum');

        if ($this->controllerHandler->hasController($this->module, $this->group, $cleanController)) {
            $this->controller = $cleanController;

            $defaultAction = $this->moduleManager->getDefaultActionForController($this->module, $this->group, $cleanController)
                ?? $this->moduleManager->getDefaultAction($this->module);

            if ($defaultAction === null) {
                throw new NotFoundException("No default action defined for controller: $cleanController");
            }

            $this->setAction($defaultAction);
            return;
        }

        throw new NotFoundException("Controller not Found: $cleanController");
    }

    private function setGroup(string $group): void
    {
        $cleanGroup = $this->cleanAndTranslate($group, 'cleanAlpha');

        if (!$this->moduleManager->hasGroup($this->module, $cleanGroup)) {
            throw new NotFoundException("Group not Found: $group");
        }
        $this->group = $cleanGroup;
        $this->setController($this->moduleManager->getGroupDefaultController($this->module, $cleanGroup));
    }

    private function assignModule(string $moduleUrl): void
    {
        $cleanModuleUrl = $this->cleanAndTranslate($moduleUrl, 'cleanAlpha');
        if (!$this->moduleManager->hasModule($cleanModuleUrl)) {
            throw new NotFoundException("Module not Found: $moduleUrl");
        }
        $this->module = $cleanModuleUrl;
    }

    private function assignGroup(string $group): void
    {
        $cleanGroup = $this->cleanAndTranslate($group, 'cleanAlpha');
        if (!$this->moduleManager->hasGroup($this->module, $cleanGroup)) {
            throw new NotFoundException("Group not Found: $group");
        }
        $this->group = $cleanGroup;
    }

    private function assignController(string $controller): void
    {
        $cleanController = $this->cleanAndTranslate($controller, 'cleanAlphaNum');
        if (!$this->controllerHandler->hasController($this->module, $this->group, $cleanController)) {
            throw new NotFoundException("Controller not Found: $cleanController");
        }
        $this->controller = $cleanController;
    }

    /**
     * @throws NotFoundException
     */
    private function setModule(string $moduleUrl): void
    {
        $cleanModuleUrl = $this->cleanAndTranslate($moduleUrl, 'cleanAlpha');

        // A module without a `defaultGroup` (contact: reachable only as a group of
        // /backend/…) has no convention URL of its own — a 404 like an unknown
        // module, not the RuntimeException of getDefaultGroup() (ROUTE-GROUP-001).
        if ($this->moduleManager->hasModule($cleanModuleUrl)
            && $this->moduleManager->getModuleConfig($cleanModuleUrl)?->getDefaultGroup()) {
            $this->module = $cleanModuleUrl;
            $this->setGroup($this->moduleManager->getDefaultGroup($cleanModuleUrl));
            return;
        }

        throw new NotFoundException("Module not Found: $moduleUrl");
    }

    private function getCleanLanguage(string $lang): string
    {
        $lang = StringCleaner::cleanAlpha($lang);
        if (strlen($lang) === 2 && ctype_alpha($lang)) {
            return $lang;
        }
        return '';
    }

    private function cleanAndTranslate(string $dirty, string $cleaner): string
    {
        if (!$dirty) { return ''; }

        return StringCleaner::$cleaner($dirty);
    }

    private function setDefaults(): void
    {
        $this->setModule($this->moduleManager->getDefaultModuleKey());
    }

    public function getModule(): string
    {
        return $this->module;
    }

    /** False while the routing has not settled a module — on an address it refused (ErrorPage). */
    public function hasModule(): bool
    {
        return isset($this->module);
    }

    /** The first path segment after the language, as requested; '' for the root. */
    public function getFirstPathSegment(): string
    {
        return $this->pathSegments[0] ?? '';
    }

    public function getGroup(): string
    {
        return $this->group;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    /**
     * Renders this request in the signed-in person's own language instead of the URL's
     * (ADR-056). Called by the Dispatcher only — after the guard established who is signed
     * in, and only for a module that declares `languageFromAccount`. What the URL prefix
     * wrote into the session stays untouched (`applyLanguageSession()` ran before); only
     * the rendered language moves. Takes a value that is already resolved to a configured
     * language ({@see \Z77\Core\Services\I18n::resolve()}); anything else is ignored.
     */
    public function adoptAccountLanguage(string $language): void
    {
        if (DI::getI18n()->isValidLanguage($language)) {
            $this->language            = $language;
            $this->languageFromAccount = true;
        }
    }

    /**
     * True when the account, not the URL, decides this request's language (ADR-056). A
     * language switch built from URLs would change nothing here — the controller leaves it
     * out, and the person changes her language on her profile.
     */
    public function isLanguageFromAccount(): bool
    {
        return $this->languageFromAccount;
    }

    /**
     * This request's URL without its language prefix, ready to redirect to: the segments
     * re-encoded, the query carried verbatim (ADR-056 — a signed-in page on `/fr/member/…`
     * moves to `/member/…`).
     */
    public function urlWithoutLanguage(): string
    {
        $target = '/' . implode('/', array_map('rawurlencode', $this->pathSegments));
        $query  = $_SERVER['QUERY_STRING'] ?? '';

        return $query !== '' ? $target . '?' . $query : $target;
    }

    /** True when the URL carried a language prefix (`/fr/…`). */
    public function isLanguageFromUrl(): bool
    {
        return $this->languageFromUrl;
    }

    /**
     * The path segments of the origin-form request target (ROUTE-DECODE-001): the path
     * is cut from the target AS SENT — before any decoding and without the Host header —
     * then split on `/`, and only then is each segment decoded. So an encoded `%3F`,
     * `%23` or `%2F` stays inside its segment instead of ending the path or adding a
     * level. A segment that decodes to `/`, `\` or a control character is ambiguous
     * between the front server and the router: the request is refused with a 404.
     */
    private function setPathSegments(): void
    {
        $path = substr($this->rawRequestUri, 0, strcspn($this->rawRequestUri, '?#'));
        // Drop EMPTY segments only. A bare array_filter() also drops "0" — and "0" is a
        // legitimate content slug behind a slug-accepting alias (`/referenzen/0`).
        $segments = [];
        foreach (explode('/', $path) as $raw) {
            if ($raw === '') {
                continue;
            }
            $segment = rawurldecode($raw);   // not urldecode(): `+` stays a plus in a path
            if (preg_match('~[/\\\\\x00-\x1F\x7F]~', $segment) === 1) {
                $this->pathRejected = true;
            }
            $segments[] = $segment;
        }
        $this->pathSegments = $this->removeBasePath($segments, REL_INDEX_PATH);
    }

    public function getMode(): RequestMode
    {
        return $this->mode;
    }

    /**
     * A file a page embeds (an image, a stylesheet, a script, a font) or a machine asks for
     * (robots.txt, a sitemap), judged by its ending — not a person opening an address: a browser
     * says `navigate` then. A missing one gets a short answer instead of a rendered page.
     */
    public function isForAsset(): bool
    {
        $path = substr($this->rawRequestUri, 0, strcspn($this->rawRequestUri, '?#'));

        return ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '') !== 'navigate'
            && preg_match('~\.(?:avif|bmp|css|eot|gif|ico|jpe?g|js|json|map|mjs|mp3|mp4|ogg|otf|png|svg|ttf|txt|webm|webmanifest|webp|woff2?|xml)$~i', $path) === 1;
    }

    private function resolveRequestMode(): RequestMode
    {
        $fetchMode = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '';

        if ($fetchMode !== '' && $fetchMode !== 'navigate') {
            return RequestMode::Fetch;
        }

        // NOTE: Accept-header fallback intentionally removed — the mode never
        // decides API dispatch. API clients are served via STATELESS reserved
        // routes (see isStateless()), which are matched mode-independently;
        // a non-browser client without Sec-Fetch-Mode simply lands in Page
        // mode, which is irrelevant on that path.

        return RequestMode::Page;
    }

    /**
     * Absolute origin of this installation — scheme + host, no trailing slash —
     * for every link generated to leave this request. Mail links above all: the
     * one-time login link is only as trustworthy as the host it points at.
     *
     * Comes from `canonicalBaseUrl` (systemConfig, ADR-030), never from the Host
     * header: that header belongs to the client, so under a catch-all vhost a
     * forged Host would put an attacker's domain into a genuine mail from this
     * installation and hand over the token that link carries (SEC-005).
     *
     * Throws when unconfigured — see the comment at the throw.
     */
    public function getBaseUrl(): string
    {
        $configured = defined('CANONICAL_BASE_URL') ? CANONICAL_BASE_URL : '';
        if ($configured !== '') {
            return $configured;
        }

        // No default is possible — any guessed host would be wrong, and wrong
        // invisibly. So this throws rather than falling back to the header
        // (ADR-030, point 4): a cron aborts instead of mailing links that point
        // nowhere, and a page that never builds an absolute URL is unaffected.
        throw new \RuntimeException(
            "This installation has no canonicalBaseUrl. Set it in config/client/systemConfig.inc.php "
            . "(e.g. 'https://kunde.ch') — it is the origin of every mail link and of the SEO "
            . "canonical, and it cannot be derived from the request: the Host header is the "
            . "client's to choose (SEC-005)."
        );
    }

    private function setRawRequestUri(): void
    {
        // Kept as sent, still encoded (ROUTE-DECODE-001): decoding the whole target before
        // its path is split turned an encoded `?`, `#` or `/` into structure. Routing no
        // longer reads Host either — an unparsable one made parse_url() fail (TypeError).
        $this->rawRequestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getController(): string
    {
        return $this->controller;
    }

    public function isPost(): bool
    {
        return ($this->method === 'post');
    }

    public function isGet(): bool
    {
        return ($this->method === 'get');
    }

    public function isHead(): bool
    {
        return $this->method === 'head';
    }

    /**
     * GET and HEAD are equivalent for caching/routing — HEAD is "GET without body".
     * Use this anywhere you would otherwise reject non-GET methods for safe reads.
     */
    public function isReadMethod(): bool
    {
        return $this->method === 'get' || $this->method === 'head';
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPostParameter(string $parameter): mixed
    {
        return $_POST[$parameter] ?? null;
    }

    /**
     * All POST body parameters. THE way to hand a whole form to a DTO/mapper
     * (e.g. Form::fromPost($request->getPostParameters())) — controllers must
     * never touch $_POST directly (Key Rule 4).
     */
    public function getPostParameters(): array
    {
        return $_POST;
    }

    /**
     * Uploaded files for a form field as transport-agnostic {@see UploadedFile} VOs.
     * Handles both a single `<input name="doc">` and a multiple `<input name="doc[]">`
     * (PHP's column-wise `$_FILES` layout). Entries with no file are skipped; an absent
     * field yields an empty array. The bytes/MIME are resolved server-side by the VO —
     * the downstream `UploadService` never sees `$_FILES` (placement decision C).
     *
     * @return list<UploadedFile>
     */
    public function getUploadedFiles(string $field): array
    {
        if (!isset($_FILES[$field])) {
            return [];
        }
        $entry = $_FILES[$field];

        // Multiple: every key holds an array, indexed by upload slot.
        if (is_array($entry['name'])) {
            $files = [];
            foreach (array_keys($entry['name']) as $i) {
                if ((int) ($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $files[] = UploadedFile::fromPhpFile([
                    'name'     => $entry['name'][$i] ?? '',
                    'tmp_name' => $entry['tmp_name'][$i] ?? '',
                    'size'     => $entry['size'][$i] ?? 0,
                    'type'     => $entry['type'][$i] ?? '',
                    'error'    => $entry['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                ]);
            }
            return $files;
        }

        // Single upload.
        if ((int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return [];
        }

        return [UploadedFile::fromPhpFile($entry)];
    }

    /**
     * First uploaded file for a field, or null if none.
     */
    public function getUploadedFile(string $field): ?UploadedFile
    {
        return $this->getUploadedFiles($field)[0] ?? null;
    }

    public function getJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function getGetParameter(string $parameter): mixed
    {
        return $_GET[$parameter] ?? null;
    }

    public function getQueryParameters(): array
    {
        return $_GET;
    }

    /**
     * Positional content slugs captured after a NavigationAlias match (ADR-015) —
     * the path remainder beyond a slug-accepting alias, RAW as requested (never run
     * through the slug table — entity content, not URL structure). Empty for
     * routes without a dynamic remainder, in Fetch mode, and on convention routes.
     * The action resolves its entity from these (e.g. `getSlugs()[0]` = `basel`).
     *
     * @return list<string>
     */
    public function getSlugs(): array
    {
        return $this->slugs;
    }

    public function hasQueryString(): bool
    {
        return !empty($_GET);
    }

    public function getCsrfToken(): ?string
    {
        $value = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        return ($value === null || $value === '') ? null : $value;
    }

    /**
     * A question of the live listener (core.js, fetch.md FETCH-LIVE-001): the page asks by
     * itself, nobody did anything. Only ever means «less activity», so a forged header gains nothing.
     */
    public function isLiveRequest(): bool
    {
        return ($_SERVER['HTTP_X_Z77_LIVE'] ?? '') === '1';
    }

    public function getIfNoneMatch(): ?string
    {
        $value = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        return ($value === null || $value === '') ? null : $value;
    }

    /** The `Range` header as sent, '' without one ({@see \Z77\Core\Http\Response\ByteRange} reads it). */
    public function getRange(): string
    {
        return (string) ($_SERVER['HTTP_RANGE'] ?? '');
    }

    /** The `If-Range` header as sent, null without one ({@see \Z77\Core\Http\Response\ByteRange::underIfRange()} reads it). */
    public function getIfRange(): ?string
    {
        $value = $_SERVER['HTTP_IF_RANGE'] ?? null;
        return ($value === null || $value === '') ? null : $value;
    }

    /**
     * True when the matched route is a `stateless` reserved route (e.g. /api),
     * a #[CrossOriginPost] door, a #[Stateless] action or a #[CapabilityPost]
     * action: no session, no locale session, no page cache, JSON errors.
     * Bootstrap::pullUp() branches on this AFTER runParsing().
     */
    public function isStateless(): bool
    {
        return $this->statelessRoute || $this->crossOriginPost || $this->statelessAction || $this->capabilityPost;
    }

    /**
     * Bootstrap marks the request once the action carries #[CapabilityPost]
     * (security.md «capability POST»). One way only.
     *
     * The request's cookies are DROPPED here, before the action runs: its only
     * authority is the token in its path, so no cookie may be readable — not
     * through getCookie(), not through `$_COOKIE` (DeviceCookie reads it), not
     * through the raw header, not through `$_REQUEST` (which may hold cookies,
     * depending on `request_order`). `getenv('HTTP_COOKIE')` / getallheaders()
     * still see the raw header under some SAPIs — no framework code reads those.
     */
    public function enterCapabilityPost(): void
    {
        $this->capabilityPost = true;

        $_COOKIE = [];
        unset($_SERVER['HTTP_COOKIE'], $_ENV['HTTP_COOKIE']);
        $_REQUEST = array_replace($_GET, $_POST);
    }

    /** True on a #[CapabilityPost] action (see enterCapabilityPost()). */
    public function isCapabilityPost(): bool
    {
        return $this->capabilityPost;
    }

    /**
     * Bootstrap marks the request once the action carries #[Stateless]
     * (STATELESS-GET-001). One way only.
     */
    public function enterStatelessAction(): void
    {
        $this->statelessAction = true;
    }

    /**
     * The request ends on the website's 404 page (Z77\Core\Exception\ErrorPage): it stands on that
     * page's route, rendered like a #[Stateless] read — no session, nobody signed in — and the
     * requested path is dropped, so no link, canonical or language switch of the page carries it.
     * The language of the address stays.
     */
    public function enterErrorPage(string $module, string $group): void
    {
        $this->module          = $module;
        $this->group           = $group;
        $this->controller      = ControllerHandler::ERROR_CONTROLLER;
        $this->action          = ControllerHandler::ERROR_METHOD;
        $this->language      ??= DI::getI18n()->getDefaultLanguage();   // refused before it was read
        $this->pathSegments    = [];
        $this->slugs           = [];
        $this->statelessAction = true;
    }

    /** True on a #[Stateless] action (see enterStatelessAction()). */
    public function isStatelessAction(): bool
    {
        return $this->statelessAction;
    }

    /**
     * Bootstrap marks the request once it has found a `#[CrossOriginPost]` action
     * named in `crossOriginPosts` (CROSS-ORIGIN-POST-001): from then on it is
     * stateless like a stateless reserved route. One way only.
     */
    public function enterCrossOriginPost(): void
    {
        $this->crossOriginPost = true;
    }

    /** True on a #[CrossOriginPost] door (see enterCrossOriginPost()). */
    public function isCrossOriginPost(): bool
    {
        return $this->crossOriginPost;
    }

    /**
     * The media type of the body as sent — `Content-Type` without its parameters,
     * lowercase — or '' without one.
     */
    public function getContentType(): string
    {
        $value = (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');

        return strtolower(trim(explode(';', $value, 2)[0]));
    }

    /** The `Content-Length` header as a byte count, or null when absent or not a number. */
    public function getContentLength(): ?int
    {
        $value = trim((string) ($_SERVER['CONTENT_LENGTH'] ?? ''));

        return ctype_digit($value) ? (int) $value : null;
    }

    /**
     * The peer's address as the web server saw it — REMOTE_ADDR, nothing else.
     * ⚠️ Never X-Forwarded-For or Client-IP: those are headers the caller sets,
     * and everything keyed on this value (throttles above all) would be keyed
     * on an attacker-chosen string. Null in CLI / malformed setups.
     */
    public function getClientIp(): ?string
    {
        $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return $ip === '' ? null : $ip;
    }

    /**
     * The client's user agent, trimmed to a sane length, or null when absent.
     * Free text from outside: classify it, never store it verbatim
     * (the statistics derive a device class and a bot verdict from it).
     */
    public function getUserAgent(): ?string
    {
        $ua = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));

        return $ua === '' ? null : mb_substr($ua, 0, 250);
    }

    /** The Referer header as sent, or null. A claim by the client — classify, never trust. */
    public function getReferer(): ?string
    {
        $referer = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));

        return $referer === '' ? null : mb_substr($referer, 0, 500);
    }

    /**
     * The host this request arrived on (`Host` header, no scheme, no port
     * stripping). For telling an internal referer from an external one —
     * NOT for building URLs that leave the request; that is getBaseUrl().
     */
    public function getHost(): string
    {
        return strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    }

    /**
     * Bearer value of the Authorization header, or null when absent/malformed.
     * REDIRECT_HTTP_AUTHORIZATION covers the Apache CGI/FastCGI pass-through
     * (`SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` — see the api
     * envelope doc): depending on the rewrite chain the value can land in
     * either key.
     */
    public function getBearerToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';

        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    /** A cookie as the browser sent it, or null when absent or empty. */
    public function getCookie(string $name): ?string
    {
        $value = $_COOKIE[$name] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The `Origin` header as sent (`https://example.ch`), or null. Browsers send
     * it on every cross-origin request and on same-origin POSTs; the API device
     * channel compares it with {@see getHost()} (ADR-057).
     */
    public function getOrigin(): ?string
    {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        return $origin === '' ? null : $origin;
    }

    /**
     * True when the request carries `X-Z77-App: 1` — the app shell's mandatory
     * header on the API device channel (ADR-057). A foreign HTML form cannot set
     * a header, and a foreign script setting it triggers a CORS preflight the
     * API never answers.
     */
    public function isAppRequest(): bool
    {
        return ($_SERVER['HTTP_X_Z77_APP'] ?? '') === '1';
    }

    /**
     * The `Sec-Fetch-Site` header in lower case (`same-origin`, `same-site`, `cross-site`,
     * `none`), or null when the browser sent none (older browsers, non-browser clients). The API
     * device channel lets a picture be read without `X-Z77-App` only when this is absent or
     * `same-origin` (ADR-057 addendum 2026-12-23).
     */
    public function getFetchSite(): ?string
    {
        $value = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
        return $value === '' ? null : $value;
    }

    /** The `Idempotency-Key` header of a writing API request, or null (ADR-057). */
    public function getIdempotencyKey(): ?string
    {
        $value = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
        return $value === '' ? null : $value;
    }

    /**
     * The `X-Z77-App-User` header, or null: the app user a queued capture was made by
     * (API-QUEUE-OWNER-001). A precondition, never a credential — the gateway only compares it
     * with the principal behind the device cookie.
     */
    public function getExpectedAppUser(): ?string
    {
        $value = trim((string) ($_SERVER['HTTP_X_Z77_APP_USER'] ?? ''));
        return $value === '' ? null : $value;
    }

    /**
     * How often the raw `Cookie` header names $name. PHP keeps the first of two equal names in
     * `$_COOKIE` and drops the others silently — a cookie planted from a sibling host under the
     * parent domain arrives beside the real one under the same name (API-COOKIE-DUP-001). Names
     * are compared as PHP stores them: URL-decoded, `.` and space read as `_`.
     */
    public function countCookie(string $name): int
    {
        $count = 0;
        foreach (explode(';', (string) ($_SERVER['HTTP_COOKIE'] ?? '')) as $pair) {
            $raw = ltrim(explode('=', $pair, 2)[0]);
            if (strtr(urldecode($raw), ' .', '__') === $name) {
                $count++;
            }
        }
        return $count;
    }

    /** True when the request arrived over HTTPS (same detection as the session cookie). */
    public function isHttps(): bool
    {
        return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    }

    /**
     * Every uploaded file of the request, per form field ({@see getUploadedFiles()}
     * for each field) — for a caller that forwards the whole upload without
     * knowing the field names (the API gateway). Fields without a file are left out.
     *
     * @return array<string, list<UploadedFile>>
     */
    public function getAllUploadedFiles(): array
    {
        $files = [];
        foreach (array_keys($_FILES) as $field) {
            $list = $this->getUploadedFiles((string) $field);
            if ($list !== []) {
                $files[(string) $field] = $list;
            }
        }
        return $files;
    }

    /**
     * Removes the installation's base path (`/shop` under a subdirectory) — as whole
     * segments only: `/shopping` under `/shop` stays `shopping` (ROUTE-DECODE-001).
     *
     * @param list<string> $segments decoded path segments
     * @return list<string>
     */
    private function removeBasePath(array $segments, string $basePath): array
    {
        $base = array_values(array_filter(explode('/', $basePath), static fn(string $s): bool => $s !== ''));

        if ($base !== [] && array_slice($segments, 0, count($base)) === $base) {
            return array_slice($segments, count($base));
        }

        return $segments;
    }
}
