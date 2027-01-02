<?php

namespace Z77\Shared\Mail;

use Z77\Shared\Site\LiveDoor;

/**
 * Which door a mail is queued through — production or not (ADR-062 decision 12, «the door is the
 * host»). In the release layout `next` (staging) and `current` (production) are two hosts over ONE
 * shared `config/client/` and ONE database, and the cron runs only through `current`: a mail queued
 * on `next` is sent by `current`'s job. So the decision is taken at QUEUE time, from where the
 * request came in, and stamped on the outbox row — never at send time.
 *
 * Production is the live door, {@see LiveDoor}: the host of `CANONICAL_BASE_URL`, or the CLI; DEBUG
 * on and an installation without a canonical URL are not. The rule stands there, once.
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
    private LiveDoor $door;

    public function __construct(
        string $canonicalBaseUrl,
        ?string $requestHost,
        bool $debug,
        private string $redirectAllTo = '',
    ) {
        $this->door = new LiveDoor($canonicalBaseUrl, $requestHost, $debug);
    }

    /** The door of THIS process, and the mail config's `redirectAllTo`. */
    public static function current(): self
    {
        $mail       = new self('', null, false, trim((string) MailConfig::load()->get('redirectAllTo', '')));
        $mail->door = LiveDoor::current();

        return $mail;
    }

    public function isProduction(): bool
    {
        return $this->door->isLive();
    }

    /** The address every outbox mail goes to on a non-production door; '' when not configured. */
    public function redirectAllTo(): string
    {
        return $this->redirectAllTo;
    }

    /** The host (and port, when one is configured) of `CANONICAL_BASE_URL`, lower-cased; '' when unset. */
    public function canonicalHost(): string
    {
        return $this->door->canonicalHost();
    }
}
