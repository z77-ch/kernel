<?php

namespace Z77\Shared\Alert;

use Z77\Core\DI;
use Z77\Core\Http\AfterResponse;
use Z77\Shared\Auth\AccessLog;
use Z77\Shared\Mail\EmailMessage;
use Z77\Shared\Site\InstallationLabel;
use Z77\Shared\Throttle\FileThrottle;

/**
 * Tells the operator by mail that a sign-in door is under attack (access-log.md): many refused
 * attempts within one hour, or a replaced device token presented again. Who is told: Service ›
 * E-Mail, entry `accessAlarm`; nobody named = nobody told.
 *
 * Called by {@see AccessLog} with every refused event, BEFORE the log's own bounds, so what the log
 * leaves out still counts. Not {@see AlertService}: that one reports the start and the end of an
 * outage, an attack has no end to report.
 *
 * ⚠️ Nothing here throws, and the mail goes out after the answer. It names the door and the
 * number, never an address or a person. No counter = no mail.
 */
final class AccessAlarm
{
    public const FORM_KEY = 'accessAlarm';

    /** Refused attempts in one realm within the fixed hour that raise the alarm. */
    public const THRESHOLD = 20;

    /** At most one such mail per realm in this time. */
    public const QUIET_SECONDS = 21600;

    private const THROTTLE_DIR = 'var/lib/throttle/accessalarm';

    private const DOORS = [
        AccessLog::BACKEND => 'Backend',
        AccessLog::MEMBER  => 'Mitglieder',
        AccessLog::APP     => 'z77 App',
    ];

    public static function refused(string $event, string $realm, int $now): void
    {
        try {
            $door = self::DOORS[$realm] ?? $realm;
            if ($event === 'device.reused') {
                // The reuse removed the device: it happens once per device, no counter needed.
                self::mail('Gemerktes Gerät möglicherweise kopiert', ['door' => $door, 'reused' => true, 'count' => 0]);
                return;
            }

            $counter = new FileThrottle(rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/' . self::THROTTLE_DIR);
            // allow() is false from the THRESHOLD-th attempt of the hour on.
            if (@$counter->allow('refused:' . $realm, self::THRESHOLD - 1, 3600, $now)
                || !@$counter->allow('mail:' . $realm, 1, self::QUIET_SECONDS, $now)
            ) {
                return;
            }
            self::mail('Viele abgewiesene Anmeldungen', ['door' => $door, 'reused' => false, 'count' => self::THRESHOLD]);
        } catch (\Throwable $e) {
            error_log('AccessAlarm: no alarm — ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /** @param array<string, scalar> $context */
    private static function mail(string $subject, array $context): void
    {
        AfterResponse::run(static function () use ($subject, $context): void {
            $service = DI::getEmailService();
            $to      = implode(',', $service->formRecipients(self::FORM_KEY)['to']);
            if ($to === '') {
                return;
            }
            $label = InstallationLabel::current();
            $service->send((new EmailMessage())
                ->to($to)
                ->language('de')
                ->subject($subject . ($label !== '' ? ' — ' . $label : ''))
                ->template('emails/accessAlarm', 'Z77\\Shared', $context + ['installation' => $label]));
        });
    }
}
