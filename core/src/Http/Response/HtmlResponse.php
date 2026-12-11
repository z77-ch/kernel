<?php

namespace Z77\Core\Http\Response;

use Z77\Core\Services\LayoutManager;

/**
 * HtmlResponse
 *
 * Carries the context array for HTML rendering, or pre-rendered HTML when
 * served from the page cache. Three construction paths:
 *   - Normal:       new HtmlResponse($layoutManager, $context) — controller path
 *   - Cache hit:    HtmlResponse::fromCache($html, $etag)      — page-cache path
 *   - 304 reply:    HtmlResponse::notModified($etag)           — client-cache path
 *
 * An ETag is either a TIME (int — the page cache's entry mtime, which also
 * yields `Last-Modified`) or an opaque HASH (string — a controller that knows
 * what its answer depends on, e.g. the axo3 widget fragment). {@see Etag}
 * owns both readings; nothing here interprets the value.
 *
 * send() is the single point that emits headers and body, so all three paths
 * cannot drift apart (e.g. one sending Cache-Control while the other does not).
 *
 * The Dispatcher tells this response which CacheMode to advertise; this class
 * maps the mode to the concrete Cache-Control header value so the routing
 * layer stays free of HTTP cache syntax.
 *
 * Created via AbstractBaseController::html() helper, not directly in actions.
 */
class HtmlResponse implements ResponseInterface
{
    use EnvelopeFields;

    private ?string $html = null;
    private CacheMode $cacheMode = CacheMode::NoStore;
    private ?PageCacheStatus $cacheStatus = null;
    private int|string|null $etag = null;
    private bool $omitBody = false;

    /**
     * Hat der CONTROLLER den Modus selbst bestimmt?
     *
     * ⚠️ Der Dispatcher setzt fuer jede nicht seitengecachte Route
     * `CacheMode::NoStore`, NACHDEM der Controller geantwortet hat — und
     * ueberschreibt damit alles, was dieser gesetzt hat. Fuer eine gewoehnliche
     * Seite ist das richtig. Es gibt aber Antworten, deren Frische der
     * Controller besser kennt als die Routing-Schicht: das B3-Widget-Fragment
     * etwa haengt an Bestand und Eintrag und will `public, no-cache` mit ETag,
     * damit ein unveraenderter Stand als 304 zurueckkommt statt als 400 KB.
     * `fixCacheMode()` sagt: Finger weg, hier ist entschieden.
     * (Gefunden 2026-08-16: der raw `header('Cache-Control: …')` im Controller
     * war wirkungslos, weil sendHeaders() die Kopfzeile selbst schreibt.)
     */
    private bool $cacheModeFixed = false;

    public function __construct(
        private ?LayoutManager $layoutManager = null,
        private array $context = []
    ) {}

    /**
     * Builds a response around already-rendered HTML loaded from the page cache.
     * No LayoutManager is needed because nothing will be rendered.
     */
    public static function fromCache(string $html, int|string $etag): self
    {
        $r = new self();
        $r->html = $html;
        $r->etag = $etag;
        $r->cacheMode = CacheMode::ServerCached;
        return $r;
    }

    /**
     * Builds an empty 304 Not Modified response. The browser holds the body;
     * we ship only the validators (status, Cache-Control, ETag).
     */
    public static function notModified(int|string $etag): self
    {
        $r = new self();
        $r->html = '';
        $r->etag = $etag;
        // ⚠️ FEST: sonst dreht der Dispatcher den Modus gleich wieder auf
        // NoStore, und aus dem 304 wird eine leere 200 — der Browser haelt
        // eine leere Antwort fuer den neuen Inhalt.
        $r->cacheMode = CacheMode::NotModified;
        $r->cacheModeFixed = true;
        return $r;
    }

    /**
     * Adds or overwrites a single context value.
     * Used by preRender() on the controller to inject controller-wide data.
     */
    public function addContext(string $key, mixed $value): void
    {
        $this->context[$key] = $value;
    }

    public function setCacheMode(CacheMode $mode): self
    {
        $this->cacheMode = $mode;
        return $this;
    }

    /**
     * Wie setCacheMode(), aber der Dispatcher laesst den Modus danach in Ruhe.
     * Fuer Antworten, deren Frische der Controller kennt (siehe $cacheModeFixed).
     */
    public function fixCacheMode(CacheMode $mode): self
    {
        $this->cacheMode      = $mode;
        $this->cacheModeFixed = true;
        return $this;
    }

    public function hasFixedCacheMode(): bool
    {
        return $this->cacheModeFixed;
    }

    public function setCacheStatus(PageCacheStatus $status): self
    {
        $this->cacheStatus = $status;
        return $this;
    }

    public function setEtag(int|string $etag): self
    {
        $this->etag = $etag;
        return $this;
    }

    /**
     * Suppresses the response body in send(). Used by the Dispatcher for HEAD
     * requests, which carry response headers identical to GET but no body.
     */
    public function omitBody(bool $omit = true): self
    {
        $this->omitBody = $omit;
        return $this;
    }

    /**
     * Renders the HTML once and returns the string.
     * Memoized — repeated calls return the same string without re-rendering.
     * Used by the page cache to capture output for storage.
     *
     * The view snapshot is built lazily, here at send-time, so any late asset
     * registrations from postExecute() are included.
     *
     * When envelope channels (flashes/messages/commands) are populated, an
     * embedded JSON block is appended so the client-side dispatcher in core.js
     * can run them after inserting the HTML into the DOM. The block is silent
     * for full-page loads (no handler picks it up) and active in fetch popups
     * (popup.show triggers the dispatcher).
     */
    public function getHtml(): string
    {
        if ($this->html === null) {
            $this->html = $this->layoutManager
                ->buildView()
                ->assign($this->context)
                ->render();

            if ($this->hasEnvelopeFields()) {
                // JSON_HEX_TAG / JSON_HEX_AMP: no `<`, `>` or `&` reaches the <script> block, so
                // neither `</script>` nor `<!--` in a flash text can change how it is parsed.
                $json = json_encode(
                    $this->buildEnvelopeFields(),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
                );
                $this->html .= "\n<script type=\"application/json\" data-z77-envelope>{$json}</script>\n";
            }
        }
        return $this->html;
    }

    public function send(): void
    {
        $this->assertHeadersNotSent();
        $this->sendHeaders();
        $this->sendBody();
    }

    private function assertHeadersNotSent(): void
    {
        if (!headers_sent($file, $line)) {
            return;
        }
        if (defined('DEBUG') && DEBUG) {
            throw new \LogicException("HtmlResponse::send(): headers already sent in {$file}:{$line}");
        }
        // Production: headers are lost but body still goes out — better than
        // crashing on a misconfigured request lifecycle.
    }

    private function sendHeaders(): void
    {
        if ($this->cacheMode === CacheMode::NotModified) {
            http_response_code(304);
        }

        header('Content-Type: text/html; charset=utf-8');
        SecurityHeaders::send();

        // ⚠️ `public` lets a shared cache (proxy, CDN) store the answer WITH its headers. An
        // answer that sets a cookie (a guest's first visit starts the session) would hand that
        // session id to the next caller — such an answer may be stored by the browser only
        // (CACHE-COOKIE-001). The body is the same; only who may keep it changes.
        header('Cache-Control: ' . match ($this->cacheMode) {
            CacheMode::ServerCached,
            CacheMode::NotModified => self::setsCookie() ? 'private, no-cache' : 'public, no-cache',
            CacheMode::NoStore     => 'no-store',
        });

        if ($this->etag !== null) {
            header('ETag: ' . Etag::header($this->etag));

            // ⚠️ Only a tag that IS a time may become a date. The page cache
            // stamps an entry's mtime (int) and gets both validators; a
            // content hash (string) gets the ETag alone — deriving a date
            // from it would put every such response into 1970, and caches
            // and tools do arithmetic with that header.
            if (Etag::isTime($this->etag)) {
                header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $this->etag) . ' GMT');
            }
        }

        if ($this->cacheStatus !== null) {
            header('X-Z77-PageCache: ' . $this->cacheStatus->value);
        }

        // Which installation answered — the basename of the resolved root,
        // under a release structure the release name (`2026-08-30-1500`).
        // Static files come from wherever the web server's link points;
        // this header comes from wherever PHP's compiled entry point points,
        // and on a host whose OPcache validates against the resolved path
        // the two drift apart after a switch (measured on cyon 2026-08-30:
        // the door on release N served PHP from release N-1 for an hour).
        // `.releases/switch.php` reads this header to prove the switch; a
        // human reads it with `curl -I`. A date is all it discloses.
        if (defined('ABS_BASE_PATH')) {
            header('X-Z77-Release: ' . basename(ABS_BASE_PATH));
        }
    }

    /**
     * Whether a `Set-Cookie` is queued for this answer — by `session_start()`, a session id
     * regeneration or `setcookie()`. Read from what PHP will send, so no caller can forget to
     * say so. (Always false on the CLI SAPI, which keeps no header list.)
     */
    private static function setsCookie(): bool
    {
        foreach (headers_list() as $line) {
            if (stripos($line, 'set-cookie:') === 0) {
                return true;
            }
        }
        return false;
    }

    private function sendBody(): void
    {
        // No body for 304 (validators only) or HEAD (caller wants headers, not body).
        if ($this->cacheMode === CacheMode::NotModified || $this->omitBody) {
            return;
        }

        echo $this->getHtml();
    }
}
