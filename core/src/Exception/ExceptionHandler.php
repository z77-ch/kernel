<?php
namespace Z77\Core\Exception;

use Z77\Core\DI;
use Z77\Core\Http\RequestMode;
use Z77\Core\Http\Response\RedirectResponse;
use Z77\Core\Http\Response\SecurityHeaders;
use Z77\Shared\Alert\ErrorAlarm;
use Z77\Shared\Seo\AddressRedirect;

class ExceptionHandler
{
    /** The status of the answer being built by {@see handle()}; a fatal while rendering it keeps it. */
    private static ?int $answering = null;

    /** A changed decision reaches a returning visitor within a day. */
    private const REDIRECT_MAX_AGE = 86400;

    /**
     * Answers a request that ends without a page (routing.md «error pages»): 404 for an unknown
     * address, file or entry, 400 for an invalid route. Exits.
     *
     * The ONE exception (SEO-AREA-001, ADR-005 addendum): an old address a person gave a target under
     * «SEO › Check» answers 301 ({@see decidedRedirect()}).
     *
     * Who gets what:
     *   - stateless route (/api)  → the API error envelope, always
     *   - fetch request           → JSON; a missing FILE: one short sentence
     *   - an embedded file        → one short sentence, no page rendered
     *   - a person                → an error page ({@see ErrorPage}), never the message
     * `display_errors` on adds the message and a trace without arguments. No error answer is
     * cacheable or indexable.
     *
     * $format: 'html' / 'json' force one, 'auto' (default) lets the request's mode decide.
     */
    public static function handle(\Throwable $e, string $format = 'auto'): void
    {
        $statusCode = 500;

        if (
            ($e instanceof NotFoundException) ||
            ($e instanceof FileNotFoundException)
        ) {
            $statusCode = 404;
        } elseif ($e instanceof InvalidRouteException) {
            $statusCode = 400;
        }

        $redirect = $statusCode === 500 ? null : self::decidedRedirect();
        if ($redirect !== null) {
            self::dropOutput();
            $redirect->send();
            exit;
        }

        self::$answering = $statusCode;
        http_response_code($statusCode);

        // Stateless route (e.g. /api): ALWAYS the API error envelope — JSON,
        // no-store, never a trace, never HTML (api-envelope-v1). Checked before
        // the FileNotFound short-circuit so /api/…/x.json cannot answer HTML.
        if (self::isStatelessRequest()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['error' => [
                'code'    => $statusCode === 404 ? 'unknown_endpoint' : 'internal',
                'message' => $statusCode >= 500 ? 'Internal error.' : $e->getMessage(),
            ]], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $display = (bool)ini_get('display_errors');
        if (!$display) {
            // What the action or a template printed before it gave up is no part of the answer.
            self::dropOutput();
        }

        if ($format === 'auto') {
            $format = self::resolveFormatFromRequest();
            if (($format === 'json' && $e instanceof FileNotFoundException) || self::isForAsset()) {
                self::sendHtml(static fn(): string => self::shortText($statusCode));
                exit;
            }
        }

        if ($format === 'json') {
            self::sendErrorHeaders('application/json');
            echo json_encode([
                'error'   => $display ? $e->getMessage() : self::shortText($statusCode),
                'code'    => $statusCode,
                'details' => $display ? self::traceWithoutArgs($e) : null,
            ], JSON_PRETTY_PRINT);
            exit;
        }

        self::sendHtml(
            static fn(): string => $statusCode === 404 ? ErrorPage::notFound() : ErrorPage::plain($statusCode),
            $display ? $e : null
        );
        exit;
    }

    /**
     * The redirect of a decided address, for a person's or a crawler's GET or HEAD only. Whatever goes
     * wrong here leaves the error answer as it was.
     */
    private static function decidedRedirect(): ?RedirectResponse
    {
        try {
            $request = DI::getRequest();
            if (!$request->isReadMethod() || $request->getMode() !== RequestMode::Page || $request->isStateless()) {
                return null;
            }
            $target = AddressRedirect::targetOf($request->getRawRequestUri());

            return $target === null ? null : (new RedirectResponse($target, 301))->maxAge(self::REDIRECT_MAX_AGE);
        } catch (\Throwable $failure) {
            error_log('ExceptionHandler: no redirect looked up: ' . $failure->getMessage());

            return null;
        }
    }

    /**
     * The trace an answer may carry (DEBUG-TRACE-ARGS-001): file, line, class and
     * function of every frame, never the `args` — the values a frame was called
     * with (a password handed to the SMTP transport, a token) must not leave in a
     * response that any client of a DEBUG installation receives. Whether PHP
     * collects them at all depends on `zend.exception_ignore_args`; this does not.
     *
     * @return list<array<string, mixed>>
     */
    private static function traceWithoutArgs(\Throwable $e): array
    {
        return array_map(
            static function (array $frame): array {
                unset($frame['args']);
                return $frame;
            },
            $e->getTrace()
        );
    }

    /** Class, message, place and trace as plain text, for the developer under an error page. */
    private static function detailsOf(\Throwable $e): string
    {
        $lines = [explode("\0", get_class($e))[0] . ': ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine(), ''];
        foreach (self::traceWithoutArgs($e) as $i => $frame) {
            $lines[] = "#{$i} " . (isset($frame['file']) ? $frame['file'] . ':' . ($frame['line'] ?? 0) : '[internal function]')
                . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
        }

        return implode("\n", $lines);
    }

    /**
     * The one way an HTML error answer goes out: headers first (so a page that fails while it is
     * rendered cannot change them), then the markup — none for HEAD, which is not rendered either.
     * $page that throws or answers nothing leaves one last sentence: ErrorPage itself may be what a
     * half-uploaded release is missing.
     *
     * @param \Closure(): string $page
     * @param ?\Throwable $e shown under the page; null in production
     */
    private static function sendHtml(\Closure $page, ?\Throwable $e = null): void
    {
        self::sendErrorHeaders('text/html');
        if (self::isHeadRequest()) {
            return;
        }
        try {
            $html = $page();
        } catch (\Throwable $failure) {
            error_log('ExceptionHandler: no error page — ' . $failure);
            $html = '';
        }
        if ($html === '') {
            $html = '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><title>Fehler</title></head>'
                . '<body><h1>Die Seite kann nicht angezeigt werden.</h1></body></html>';
        }
        if ($e !== null) {
            // Escaped: a message can quote the request.
            $details = '<pre class="z77-error-details">'
                . htmlspecialchars(self::detailsOf($e), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
            $end  = strripos($html, '</body>');
            $html = $end === false ? $html . $details : substr_replace($html, $details, $end, 0);
        }
        echo $html;
    }

    /** Content type, the security headers, and: nobody stores or indexes an error. */
    private static function sendErrorHeaders(string $type): void
    {
        if (headers_sent()) {
            return;
        }
        // Validators and cache marks of the answer that failed belong to a page, not to this one.
        foreach (['ETag', 'Last-Modified', 'Content-Length', 'Content-Disposition', 'X-Z77-PageCache'] as $name) {
            header_remove($name);
        }
        header('Content-Type: ' . $type . '; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        if ($type === 'text/html') {
            try {
                SecurityHeaders::send();
            } catch (\Throwable $failure) {
                error_log('ExceptionHandler: no security headers — ' . $failure->getMessage());
            }
        }
    }

    private static function shortText(int $status): string
    {
        try {
            return ErrorPage::short($status);
        } catch (\Throwable) {
            return 'Error ' . $status;
        }
    }

    private static function dropOutput(): void
    {
        while (ob_get_level() > 0 && @ob_end_clean()) {   // false: a buffer the host does not let go of
        }
    }

    /**
     * Last resort for a Throwable nobody caught — registered by Bootstrap as
     * the process exception handler, so it covers the whole request, early
     * boot included.
     *
     * Why it exists: PHP answers an uncaught error with 500 only while
     * `display_errors` is off and no user handler took the error. In DEBUG
     * both are the other way round, so a fatal went out as HTTP 200 (P2 exit
     * check 2026-09-22: the first setup page died with status 200). The
     * status is set here, in one place, before anything is printed.
     *
     * The client gets the plain 500 page ({@see ErrorPage::plain()}), which needs
     * nothing that may have failed. `display_errors` off (production): the
     * half-built page is dropped, no internals. `display_errors` on: message and
     * trace under the page; DEBUG page requests come here too (setOwnExceptionHandler).
     * A stateless route (/api) keeps its JSON envelope (handle()).
     *
     * The operator is told by mail ({@see ErrorAlarm}, access-log.md): silent in
     * DEBUG, after the answer, and it can neither throw nor change what follows.
     */
    public static function handleUncaught(\Throwable $e): void
    {
        self::markFailed();
        error_log('Uncaught ' . $e);
        self::tellOperator(static fn() => ErrorAlarm::raise($e));

        if (self::isStatelessRequest()) {
            self::handle($e);   // JSON envelope, never a trace; exits
        }

        $display = (bool)ini_get('display_errors');
        if (!$display) {
            // Drop what the request rendered so far — a half page must not go
            // out ahead of the error. Kept when displaying: in DEBUG that output
            // may be the developer's own debug() calls.
            self::dropOutput();
            if (headers_sent()) {
                return;   // part of the answer (a page, a download) is out: an error page inside it helps nobody
            }
        }

        if (self::resolveFormatFromRequest() === 'json') {
            self::sendErrorHeaders('application/json');
            echo json_encode([
                'error' => $display ? $e->getMessage() : 'Internal error.',
                'code'  => 500,
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        self::sendHtml(static fn(): string => ErrorPage::plain(500), $display ? $e : null);
    }

    /**
     * Shutdown check for a real fatal (E_ERROR, parse/compile errors) — those
     * bypass every exception handler. Registered by Bootstrap next to
     * handleUncaught(); best effort: once PHP has printed the message, the
     * headers may already be out.
     */
    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        if (str_starts_with($error['message'], 'Allowed memory size')) {
            // What is left when the limit is hit is chance; alarm and plain page need some of their own.
            ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));
        }
        self::markFailed();
        self::tellOperator(static fn() => ErrorAlarm::raiseFatal($error));

        // `display_errors` off: PHP printed nothing, so the body would be the
        // half-rendered page (or empty). Same plain page as handleUncaught() — and
        // when the fatal hit while a 404 page was being rendered, a plain 404.
        if (!ini_get('display_errors') && !headers_sent()) {
            self::dropOutput();
            self::sendHtml(static fn(): string => ErrorPage::plain(self::$answering ?? 500));
        }
    }

    /** The alarm never throws; this covers the class itself missing (a half-uploaded release). */
    private static function tellOperator(\Closure $report): void
    {
        try {
            $report();
        } catch (\Throwable $e) {
            error_log('ExceptionHandler: error alarm failed — ' . $e->getMessage());
        }
    }

    /**
     * Sets 500 on a response whose headers are still open — the one place the
     * «request failed» status is set for uncaught errors. An error answer that is
     * being built already (a 404 page that fails) keeps its own status.
     */
    public static function markFailed(): void
    {
        if (!headers_sent()) {
            http_response_code(self::$answering ?? 500);
        }
    }

    /**
     * Determines render format from RequestMode. Falls back to 'html' if the
     * request is not yet available (very early bootstrap errors).
     */
    private static function resolveFormatFromRequest(): string
    {
        try {
            $request = DI::getRequest();
            return $request->getMode() === RequestMode::Fetch ? 'json' : 'html';
        } catch (\Throwable) {
            return 'html';
        }
    }

    private static function isForAsset(): bool
    {
        try {
            return DI::getRequest()->isForAsset();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function isHeadRequest(): bool
    {
        try {
            return DI::getRequest()->isHead();
        } catch (\Throwable) {
            return false;
        }
    }

    /** False when the request is not available yet (very early bootstrap errors). */
    private static function isStatelessRequest(): bool
    {
        try {
            return DI::getRequest()->isStateless();
        } catch (\Throwable) {
            return false;
        }
    }
}
