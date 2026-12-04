<?php

namespace Z77\Shared\Mail;

/**
 * The SMTP server answered a step with an unexpected reply code (MAILING-CLASSIFY-001). The message
 * text is the one {@see SmtpTransport} always threw («SMTP: unexpected reply 550 … (expected 250/251).»);
 * the reply code and the STAGE of the conversation travel with it, so a caller can tell a refusal of
 * THIS mail from a problem every mail would hit.
 *
 * {@see isPermanentRefusal()} is true only for a 5xx reply to `RCPT TO` (the recipient is refused:
 * unknown, mailbox gone) or to the end of `DATA` (the content is refused) — sending the same mail again
 * cannot succeed. A 5xx at the greeting, `EHLO`, `STARTTLS`, `AUTH` (535: wrong password), `MAIL FROM`
 * or the `DATA` command is a configuration or server problem that hits every mail: it stays a temporary
 * failure for the caller, so the outbox keeps its retries and nothing is failed for good by a typo
 * in `config/client/mail.inc.php`.
 */
final class SmtpReplyException extends \RuntimeException
{
    public const STAGE_GREETING  = 'greeting';
    public const STAGE_EHLO      = 'ehlo';
    public const STAGE_STARTTLS  = 'starttls';
    public const STAGE_AUTH      = 'auth';
    public const STAGE_MAIL_FROM = 'mail-from';
    public const STAGE_RCPT_TO   = 'rcpt-to';
    public const STAGE_DATA      = 'data';
    public const STAGE_DATA_END  = 'data-end';

    public function __construct(
        string $message,
        private readonly int $replyCode,
        private readonly string $stage,
    ) {
        parent::__construct($message, $replyCode);
    }

    /** The three-digit SMTP reply code (0 when the line carried none). */
    public function replyCode(): int
    {
        return $this->replyCode;
    }

    /** One of the `STAGE_*` constants: the step of the conversation the reply answered. */
    public function stage(): string
    {
        return $this->stage;
    }

    /** A 5xx to `RCPT TO` or to the end of `DATA`: this mail can never be delivered as it is. */
    public function isPermanentRefusal(): bool
    {
        return $this->replyCode >= 500 && $this->replyCode <= 599
            && in_array($this->stage, [self::STAGE_RCPT_TO, self::STAGE_DATA_END], true);
    }
}
