<?php

namespace Z77\Shared\Mail;

use Z77\Core\Config\Config;
use Z77\Core\DI;

/**
 * The ONE read of the installation's mail account, `config/client/mail.inc.php` (ADR-016).
 * Every reader goes through {@see load()}: the `Mailer`, the mail door, the setup check, the
 * newsletter's send check, the DMS bundle mail's sender name.
 *
 * `cachePersist: false`, like the bootstrap config: the file holds the SMTP password, and APCu
 * is shared by every vhost of a PHP pool — a persisted copy would sit there, readable by a
 * co-hosted installation, for the cache's TTL (a year). It is also why an edited file counts on
 * the next request without «Cache leeren». Read once per request, held in the request's local
 * tier (MAIL-CONFIG-001).
 */
final class MailConfig
{
    public const NAME = 'config/mail';

    public static function load(): Config
    {
        return DI::getConfigManager()->getBaseConfig(self::NAME, throwError: false, cachePersist: false);
    }
}
