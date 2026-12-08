<?php

namespace Z77\Shared\Mail;

/**
 * An e-mail to be sent (DMS Phase 6, ADR-016 / OPEN-5 — own build, no dependency). A
 * fluent value object: recipients, subject, a plain-text body (and an optional HTML
 * alternative), plus {@see Attachment}s. {@see MimeMessage} turns it into the RFC 5322
 * wire format; {@see MailTransport} sends it.
 *
 * Every address and the subject pass through {@see assertHeaderSafe()} / address
 * validation on the way in: a CR/LF in a header field is the classic mail-injection
 * vector (smuggling extra recipients/headers), so an invalid value throws immediately
 * rather than being silently stripped at build time.
 */
final class Message
{
    private string $fromAddress = '';
    private string $fromName = '';
    /** @var list<string> */
    private array $to = [];
    /** @var list<string> */
    private array $cc = [];
    /** @var list<string> */
    private array $bcc = [];
    private string $replyTo = '';
    private string $replyToName = '';
    private string $subject = '';
    private string $textBody = '';
    private ?string $htmlBody = null;
    /** @var list<Attachment> */
    private array $attachments = [];
    /** @var list<Attachment> inline parts (with a Content-ID), shown by the HTML body */
    private array $embedded = [];
    private string $listUnsubscribe = '';

    public function from(string $address, string $name = ''): self
    {
        $this->fromAddress = $this->assertEmail($address);
        $this->fromName    = $this->assertHeaderSafe($name);
        return $this;
    }

    /**
     * The From DISPLAY NAME only (2026-10-23, the sender identity): the address stays unset, so
     * the `Mailer` fills in the installation's account — «Max Muster <no-reply@…>».
     */
    public function fromName(string $name): self
    {
        $this->fromName = $this->assertHeaderSafe($name);
        return $this;
    }

    public function to(string ...$addresses): self    { return $this->add('to', $addresses); }
    public function cc(string ...$addresses): self    { return $this->add('cc', $addresses); }
    public function bcc(string ...$addresses): self   { return $this->add('bcc', $addresses); }

    public function replyTo(string $address, string $name = ''): self
    {
        $this->replyTo     = $this->assertEmail($address);
        $this->replyToName = $this->assertHeaderSafe($name);
        return $this;
    }

    public function subject(string $subject): self
    {
        $this->subject = $this->assertHeaderSafe($subject);
        return $this;
    }

    /**
     * The one-click unsubscribe link (RFC 8058, ADR-062 decision 12): {@see MimeMessage} writes
     * `List-Unsubscribe: <url>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`. Only an
     * absolute https URL — the mailbox provider POSTs to it without asking the reader, so a plain
     * http or relative target is refused, and whitespace, `<`, `>`, CR, LF or NUL would break out
     * of the angle brackets or the header line (header injection). Which host the URL may name is
     * the caller's rule (the outbox: the installation's canonical host).
     *
     * @throws \InvalidArgumentException not an absolute https URL, or an unsafe character
     */
    public function listUnsubscribe(string $url): self
    {
        if (preg_match('/[\s<>\x00]/', $url) === 1
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || (string) parse_url($url, PHP_URL_HOST) === ''
        ) {
            throw new \InvalidArgumentException("List-Unsubscribe must be an absolute https URL without whitespace, '<', '>' or control characters: '{$url}'.");
        }
        $this->listUnsubscribe = $url;
        return $this;
    }

    public function text(string $body): self
    {
        $this->textBody = $body;
        return $this;
    }

    public function html(string $body): self
    {
        $this->htmlBody = $body;
        return $this;
    }

    public function attach(Attachment $attachment): self
    {
        if ($attachment->isInline()) {
            $this->embedded[] = $attachment;
        } else {
            $this->attachments[] = $attachment;
        }
        return $this;
    }

    /**
     * Embeds a file as an INLINE part (2026-10-23, the e-mail logo): the HTML body shows it
     * as `<img src="cid:{$cid}">` — {@see MimeMessage} wraps HTML + inline parts into a
     * `multipart/related`. An inline image travels with the mail, so the client shows it
     * without loading anything remote (no tracking-pixel prompt, works offline). The MIME
     * type comes from the image header (`getimagesize()`), anything else is
     * `application/octet-stream`. Without an HTML body the part is not sent (nothing could
     * show it).
     *
     * An EMPTY file is refused like an unreadable one: an empty inline part shows a broken image
     * in the client (a logo upload cut off half-way, a zero-byte placeholder).
     *
     * @throws \InvalidArgumentException the file is not readable or empty, or the cid has a bad shape
     */
    public function embed(string $path, string $cid): self
    {
        $bytes = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            throw new \InvalidArgumentException("Inline file is not readable or empty: '{$path}'.");
        }
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) && isset($info['mime']) ? (string) $info['mime'] : 'application/octet-stream';

        return $this->attach(new Attachment(basename($path), $mime, $bytes, $cid));
    }

    // ── getters (used by MimeMessage) ────────────────────────────────────────────
    public function getFromAddress(): string { return $this->fromAddress; }
    public function getFromName(): string { return $this->fromName; }
    /** @return list<string> */
    public function getTo(): array { return $this->to; }
    /** @return list<string> */
    public function getCc(): array { return $this->cc; }
    /** @return list<string> */
    public function getBcc(): array { return $this->bcc; }
    public function getReplyTo(): string { return $this->replyTo; }
    public function getReplyToName(): string { return $this->replyToName; }
    public function getSubject(): string { return $this->subject; }
    /** The one-click unsubscribe URL; '' when the mail carries none. */
    public function getListUnsubscribe(): string { return $this->listUnsubscribe; }
    public function getTextBody(): string { return $this->textBody; }
    public function getHtmlBody(): ?string { return $this->htmlBody; }
    /** @return list<Attachment> */
    public function getAttachments(): array { return $this->attachments; }
    /** @return list<Attachment> the inline parts, each with a Content-ID */
    public function getEmbedded(): array { return $this->embedded; }

    /** All envelope recipients (to + cc + bcc), de-duplicated. @return list<string> */
    public function getRecipients(): array
    {
        return array_values(array_unique([...$this->to, ...$this->cc, ...$this->bcc]));
    }

    /**
     * @param list<string> $addresses
     */
    private function add(string $field, array $addresses): self
    {
        foreach ($addresses as $address) {
            $this->{$field}[] = $this->assertEmail($address);
        }
        return $this;
    }

    private function assertEmail(string $address): string
    {
        $address = trim($address);
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException("Invalid e-mail address: '{$address}'.");
        }
        return $address;
    }

    private function assertHeaderSafe(string $value): string
    {
        if (preg_match('/[\r\n]/', $value)) {
            throw new \InvalidArgumentException('Header value must not contain CR or LF (mail injection).');
        }
        return trim($value);
    }
}
