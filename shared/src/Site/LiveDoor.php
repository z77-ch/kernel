<?php

namespace Z77\Shared\Site;

use Z77\Core\DI;

/**
 * Is this process the LIVE door of the installation, or another release door (staging «next»)?
 * ONE rule for everything that may speak for the live site only: outbox mail
 * ({@see \Z77\Shared\Mail\MailDoor}), the stock of known addresses (SEO-AREA-001). In the release
 * layout both doors are hosts over ONE shared `data/` and `config/client/`, and the cron runs only
 * through `current`; so the host decides.
 *
 * NOT live is:
 *
 *   - an HTTP request whose host differs from the host of `CANONICAL_BASE_URL` (lower-cased, a
 *     leading `www.` ignored on both sides; a port counts as part of the host);
 *   - an HTTP request while `CANONICAL_BASE_URL` is empty — fail-closed: an installation that does
 *     not know its own origin cannot tell its doors apart;
 *   - DEBUG on (release-local `var/state/debug.flag`), HTTP or CLI.
 *
 * The CLI (the job runner, a console command) is live unless DEBUG is on: it has no host.
 *
 * The Host header is the client's to choose. Never decide access by it: a forged Host may at most
 * do what an authorised person could do on that door anyway.
 *
 * Built by {@see current()}; the constructor takes the values for isolated testing
 * (`$requestHost` null = no HTTP request, the CLI).
 */
final class LiveDoor
{
    public function __construct(
        private string $canonicalBaseUrl,
        private ?string $requestHost,
        private bool $debug,
    ) {
    }

    /** The door of THIS process: the constants Bootstrap defines and the request's host. */
    public static function current(): self
    {
        return new self(
            defined('CANONICAL_BASE_URL') ? (string) CANONICAL_BASE_URL : '',
            PHP_SAPI === 'cli' ? null : DI::getRequest()->getHost(),
            defined('DEBUG') && DEBUG,
        );
    }

    public function isLive(): bool
    {
        return !$this->debug && ($this->requestHost === null || $this->isCanonicalHost($this->requestHost));
    }

    /** `$host` names the live site: the canonical host, with or without `www.`; always false when none is configured. */
    private function isCanonicalHost(string $host): bool
    {
        $canonical = $this->canonicalHost();

        return $canonical !== '' && self::withoutWww($host) === self::withoutWww($canonical);
    }

    /** The host (and port, when one is configured) of `CANONICAL_BASE_URL`, lower-cased; '' when unset. */
    public function canonicalHost(): string
    {
        $host = (string) parse_url($this->canonicalBaseUrl, PHP_URL_HOST);
        if ($host === '') {
            return '';
        }
        $port = parse_url($this->canonicalBaseUrl, PHP_URL_PORT);

        return strtolower($host) . (is_int($port) ? ':' . $port : '');
    }

    private static function withoutWww(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
