<?php

namespace Z77\Shared\Forms;

use Z77\Core\DI,
    Z77\Core\Session\SessionManager,
    Z77\Shared\Throttle\FileThrottle
;

/**
 * Session-based abuse protection for public forms — the generic mechanics every
 * public form needs, extracted from the first consumer (a client project's contact
 * form; see docs/03-development/review-email-service-usage.md §1a):
 *
 *   - Time-trap: armTimeTrap() on every form render (idempotent — a re-render
 *     keeps the running window), disarmTimeTrap() when the submit completed;
 *     isTooFast() treats a submit without a render timestamp (direct POST) or
 *     faster than $minSeconds as a bot. The caller decides the reaction
 *     (convention: pretend success, send nothing).
 *   - Rate limit: recordSend() after each successful send; isRateLimited()
 *     caps successful sends per session within a sliding one-hour window.
 *   - Address limit (FORM-IP-001): allowFromAddress() counts valid submits per
 *     client address and form across sessions — the session limit alone ends
 *     where a client drops its cookie.
 *
 * No confirmation flag: the PRG target is a REAL page of its own (a thank-you
 * action), not the form page rendering something else because a session flag
 * says so — see docs/topics/forms.md.
 *
 * Honeypot fields stay on the form DTO (field names differ per form); this
 * guard covers the session-side mechanics only. Not a DI singleton — built per
 * form key via forKey() (placement decision B, like Mailer/DocumentService).
 */
final class FormGuard
{
    /** Counter directory of the address limit — disposable like every throttle (`var/lib`, ADR-035). */
    public const IP_THROTTLE_DIR = 'var/lib/throttle/forms';

    /** Default valid submits per address and form within a fixed hour ({@see allowFromAddress()}). */
    public const IP_PER_HOUR = 20;

    /** Default valid submits per address and form within a fixed (UTC) day — the daily cap. */
    public const IP_PER_DAY = 100;

    private function __construct(
        private string $key,
        private SessionManager $session,
    ) {}

    public static function forKey(string $key): self
    {
        return new self($key, DI::getSessionManager());
    }

    /**
     * Arms the time-trap window — call on every render of the form. IDEMPOTENT:
     * a running window is kept, so the re-render after a rejected submit
     * (validation error, CSRF error) does not restart the clock. Restarting it
     * would classify the very next correction as a bot: fixing one field and
     * pressing Send takes well under $minSeconds, and the caller's reaction to
     * "too fast" is a silent fake success — the message would be dropped while
     * the visitor reads a thank-you. The window measures "time since the form
     * was first handed out", which is what the trap is about.
     */
    public function armTimeTrap(): void
    {
        if ((int) $this->session->get($this->sessionKey('renderedAt'), 0) === 0) {
            $this->session->set($this->sessionKey('renderedAt'), time());
        }
    }

    /**
     * Ends the current form cycle — call after a completed submit (real or
     * bot-faked) so the next render arms a fresh window instead of inheriting
     * the finished one.
     */
    public function disarmTimeTrap(): void
    {
        $this->session->set($this->sessionKey('renderedAt'), 0);
    }

    /** True when the submit came without a render timestamp or too fast after it. */
    public function isTooFast(int $minSeconds = 3): bool
    {
        $renderedAt = (int) $this->session->get($this->sessionKey('renderedAt'), 0);
        return $renderedAt === 0 || (time() - $renderedAt) < $minSeconds;
    }

    /** True when the per-session send limit within the last hour is reached. */
    public function isRateLimited(int $maxPerHour = 3): bool
    {
        return count($this->recentSends()) >= $maxPerHour;
    }

    /**
     * How many sends THIS BROWSER got through on this form within the last
     * hour.
     *
     * The point of exposing the number next to {@see self::isRateLimited()} is
     * that the two carry different knowledge. The verdict is about the limit —
     * on a silent form, saying anything about it would tell a stranger that
     * this submit was treated differently from the last. The COUNT is about
     * what this visitor just did, which the visitor already knows: it names no
     * account, no address and no limit, so a page may act on it without
     * becoming an oracle.
     *
     * ⚠️ It saturates at the limit — past it nothing is recorded any more
     * ({@see PublicFormHandler} records only a successful send). Read it as
     * «asked once» vs. «asked again», never as a total.
     */
    public function sendCount(): int
    {
        return count($this->recentSends());
    }

    /**
     * The address limit (FORM-IP-001): counts this attempt for the client address and this
     * form, in an hourly window and a daily cap, and answers whether it is still inside both.
     * The session limit ({@see isRateLimited()}) counts per browser, and a client that throws
     * its cookie away gets a fresh session with every request — this one survives that.
     *
     * The address is normalised ({@see FileThrottle::normalizeIp()}): an IPv6 client counts
     * per /64, or one home prefix would hold 2^64 fresh counters. `$ip` MUST be the peer
     * address (`Request::getClientIp()`, REMOTE_ADDR), never a header the client sets.
     *
     * No usable address (CLI, a malformed setup): nothing to count, allowed — like the API
     * and cross-origin throttles. A counter store that cannot be written (a dangling
     * `var/lib`) FAILS CLOSED: refused and logged, because a public form that sends mail must
     * not run unthrottled unnoticed.
     */
    public function allowFromAddress(?string $ip, int $perHour = self::IP_PER_HOUR, int $perDay = self::IP_PER_DAY): bool
    {
        $address = FileThrottle::normalizeIp((string) $ip);
        if ($address === null) {
            return true;
        }

        $key = 'form:' . $this->key . ':ip:' . $address;
        try {
            $throttle = new FileThrottle(rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/' . self::IP_THROTTLE_DIR);

            return $throttle->allow($key . ':day', $perDay, 86400)
                && $throttle->allow($key . ':hour', $perHour, 3600);
        } catch (\RuntimeException $e) {
            error_log('[forms] address limit unavailable, submit refused (' . $this->key . '): ' . $e->getMessage());
            return false;
        }
    }

    /** Registers a successful send for the rate-limit window. */
    public function recordSend(): void
    {
        $sends   = $this->recentSends();
        $sends[] = time();
        $this->session->set($this->sessionKey('sends'), $sends);
    }

    /** @return list<int> send timestamps within the last hour (pruned) */
    private function recentSends(): array
    {
        $cutoff = time() - 3600;
        return array_values(array_filter(
            (array) $this->session->get($this->sessionKey('sends'), []),
            static fn ($t) => (int) $t > $cutoff
        ));
    }

    private function sessionKey(string $name): string
    {
        return 'formGuard.' . $this->key . '.' . $name;
    }
}
