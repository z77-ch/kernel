<?php

namespace Z77\Shared\Mail;

use Z77\Core\DI;

/**
 * Which door a mail is queued through — production or not (ADR-062 decision 12, «the door is the
 * host»). In the release layout `next` (staging) and `current` (production) are two hosts over ONE
 * shared `config/client/` and ONE database, and the cron runs only through `current`: a mail queued
 * on `next` is sent by `current`'s job. So the decision is taken at QUEUE time, from where the
 * request came in, and stamped on the outbox row — never at send time.
 *
 * NON-PRODUCTION is:
 *
 *   - an HTTP request whose host differs from the host of `CANONICAL_BASE_URL` (lower-cased, a
 *     leading `www.` ignored on both sides; a port counts as part of the host);
 *   - an HTTP request while `CANONICAL_BASE_URL` is empty — fail-closed: an installation that does
 *     not know its own origin cannot tell its doors apart;
 *   - DEBUG on (release-local `var/state/debug.flag`), HTTP or CLI.
 *
 * The CLI (the job runner, a console command) is production unless DEBUG is on: it has no host,
 * and the cron runs only through `current`.
 *
 * A non-production door sends every OUTBOX mail to `redirectAllTo` of the shared
 * `config/client/mail.inc.php` ('' = not set: the outbox refuses to queue there). The Host header is the
 * client's to choose, which is acceptable here: the worst a forged Host can cause is a redirect to
 * the configured test address. In-request mail (`Mailer::send()` directly, a login code) never
 * asks the door.
 *
 * Built by {@see current()}; the explicit constructor takes the values for isolated testing
 * (`$requestHost` null = no HTTP request, the CLI).
 */
final class MailDoor
{
    public function __construct(
        private string $canonicalBaseUrl,
        private ?string $requestHost,
        private bool $debug,
        private string $redirectAllTo = '',
    ) {
    }

    /** The door of THIS process: the constants Bootstrap defines, the request's host, the mail config. */
    public static function current(): self
    {
        $cli = PHP_SAPI === 'cli';

        return new self(
            defined('CANONICAL_BASE_URL') ? (string) CANONICAL_BASE_URL : '',
            $cli ? null : DI::getRequest()->getHost(),
            defined('DEBUG') && DEBUG,
            trim((string) DI::getConfigManager()->getBaseConfig('config/mail', throwError: false)->get('redirectAllTo', '')),
        );
    }

    public function isProduction(): bool
    {
        if ($this->debug) {
            return false;
        }
        if ($this->requestHost === null) {
            return true;    // the CLI: no host, the cron runs only through `current`
        }
        $canonical = $this->canonicalHost();

        return $canonical !== '' && self::withoutWww($this->requestHost) === self::withoutWww($canonical);
    }

    /** The address every outbox mail goes to on a non-production door; '' when not configured. */
    public function redirectAllTo(): string
    {
        return $this->redirectAllTo;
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
