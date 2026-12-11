<?php

namespace Z77\Shared\Security;

/**
 * THE check for «a path on this site», wherever one comes from outside and goes into a redirect
 * (`Location`) or an address the page loads (`src`, `href`): `/…` and nothing that a browser could
 * read as another host.
 *
 * Refused:
 *   - anything not starting with exactly one `/` — `https://…`, `javascript:…`, `x/y`, ``
 *   - `//host` (scheme-relative) and `/\host`: browsers read a backslash as a slash, so `/\host`
 *     is `//host` — and therefore every backslash, anywhere
 *   - whitespace and control characters (U+0000–U+001F, U+007F): a browser strips a tab or a
 *     newline from a URL, so `/<TAB>/host` becomes `//host`; a CR/LF would also split a header
 *   - `"`, `'`, `<`, `>`: never needed in a path a browser sends (it encodes them), always a sign
 *     of an attribute or markup being broken out of
 *
 * The cost: a return path whose query holds a raw `'` (browsers leave it unencoded) falls back to
 * the caller's default. Accepted — a safe landing page beats a clever parser.
 *
 * Users: `SiteLogo` (the logo address), the frontend overlay's `return`, the member tenant
 * switcher's `back`, the member's `afterLoginUrl` (security.md SEC-REDIRECT-001).
 */
final class LocalPath
{
    public static function isLocal(mixed $path): bool
    {
        return is_string($path)
            && preg_match('~^/(?![/\\\\])[^\x00-\x20\x7F"\'<>\\\\]*$~D', $path) === 1;
    }

    /** `$path` when it is local, else `$fallback` (which the caller owns and must be local itself). */
    public static function orDefault(mixed $path, string $fallback): string
    {
        return self::isLocal($path) ? $path : $fallback;
    }
}
