<?php

namespace Z77\Shared\Site;

use Z77\Core\DI;

/**
 * What KIND of installation this is: a demo or a real one — `isDemo` in
 * `config/client/systemConfig.inc.php` (owner 2026-12-15).
 *
 * It is a statement on the server, never derived from the data: whoever tries a demo out is an
 * admin there and can enter a real company, logo and IBAN. No screen changes it.
 *
 * The seed writes `true`, so a NEW installation is a demo until somebody takes the key out (or
 * sets it to `false`). A file without the key is a real installation: the file is seed-once, so
 * one written before the key existed lacks it, and its documents must not change with an update.
 *
 * What follows from it: every PDF carries the demo stamp ({@see \Z77\Shared\Pdf\PdfWriter}), a
 * QR-bill prints a sample account (module-debtor `Invoicing\QrBill`), the backend's top bar says
 * «Demo» and the superUser's dashboard names the open step.
 */
final class Installation
{
    /**
     * Only a missing key or exactly `false` means «real». Anything else that stands there —
     * `'false'` in quotes, 0, null — counts as a demo: a typo must not take the stamp off, and
     * the top bar shows it. False where no ConfigManager is registered: a script that boots
     * nothing belongs to no installation.
     */
    public static function isDemo(): bool
    {
        if (!DI::getInstance()->has('ConfigManager')) {
            return false;
        }
        $config = DI::getConfigManager()->getBaseConfig(configName: 'config/systemConfig', throwError: false, cachePersist: false);

        return self::meansDemo($config->toArray());
    }

    /** @param array<string, mixed> $systemConfig the file's values */
    public static function meansDemo(array $systemConfig): bool
    {
        return array_key_exists('isDemo', $systemConfig) && $systemConfig['isDemo'] !== false;
    }
}
