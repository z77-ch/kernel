<?php

namespace Z77\Shared\Alert;

use Z77\Core\Bootstrap;
use Z77\Core\DI;
use Z77\Core\Http\AfterResponse;
use Z77\Shared\Mail\EmailMessage;
use Z77\Shared\Site\InstallationLabel;
use Z77\Shared\Throttle\FileThrottle;

/**
 * Tells the operator by mail that a page answered 500 (access-log.md): an uncaught error, a fatal,
 * or an error the API gateway caught. Who is told: Service › E-Mail, entry `errorAlarm`; nobody
 * named = nobody told. The PHP error log stays the full record.
 *
 * The mail says the class, the file and line, the path and the time — ⚠️ never the message (it may
 * hold data) and no query string; a part of the path that looks like a token or an address is
 * left out. The same file and line: one mail in six hours; ten mails an hour in all.
 *
 * Runs where everything else has failed already, so it asks for nothing: without DI, config or a
 * counter there is no mail, it never throws, and an error it causes itself raises no second one.
 * Silent with DEBUG on. Not seen: an error before the services exist, out of memory, CLI and jobs.
 */
final class ErrorAlarm
{
    public const FORM_KEY = 'errorAlarm';

    /** The same file and line is reported once in this time. */
    public const QUIET_SECONDS = 21600;

    public const MAILS_PER_HOUR = 10;

    private const THROTTLE_DIR = 'var/lib/throttle/erroralarm';

    private static bool $running = false;

    public static function raise(\Throwable $e): void
    {
        // An anonymous class carries its file path behind a NUL byte.
        self::report(explode("\0", get_class($e))[0], $e->getFile(), $e->getLine());
    }

    /** @param array{file: string, line: int} $error from error_get_last() */
    public static function raiseFatal(array $error): void
    {
        self::report('Fatal error', $error['file'], $error['line']);
    }

    private static function report(string $class, string $file, int $line): void
    {
        if (self::$running || (defined('DEBUG') && DEBUG)) {
            return;
        }
        self::$running = true;
        try {
            if (!defined('ABS_BASE_PATH') || !DI::getInstance()->has('EmailService')) {
                return;
            }
            $base    = rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/');
            $file    = str_replace('\\', '/', $file);
            $counter = new FileThrottle($base . '/' . self::THROTTLE_DIR);
            $place   = 'place:' . $file . ':' . $line;
            if (!@$counter->allow($place, 1, self::QUIET_SECONDS)) {
                return;
            }
            if (!@$counter->allow('all', self::MAILS_PER_HOUR, 3600)) {
                @$counter->release($place, self::QUIET_SECONDS); // told when the hour is over
                return;
            }

            $context = [
                'class' => $class,
                'place' => (str_starts_with($file, $base . '/') ? substr($file, strlen($base) + 1) : $file) . ':' . $line,
                'path'  => self::path(),
                'when'  => date('d.m.Y, H:i:s'),
            ];
            AfterResponse::run(static function () use ($context): void {
                self::mail($context);
            });
        } catch (\Throwable $e) {
            error_log('ErrorAlarm: no mail — ' . get_class($e) . ': ' . $e->getMessage());
        } finally {
            self::$running = false;
        }
    }

    /** @param array<string, string> $context */
    private static function mail(array $context): void
    {
        self::$running = true;
        try {
            $service = DI::getEmailService();
            $to      = implode(',', $service->formRecipients(self::FORM_KEY)['to']);
            if ($to === '') {
                return;
            }
            if (!function_exists('e')) {
                Bootstrap::loadTemplateHelpers(); // the error came before the routing was done
            }
            $label = InstallationLabel::current();
            $service->send((new EmailMessage())
                ->to($to)
                ->language('de')
                ->subject('Fehler 500' . ($label !== '' ? ' — ' . $label : ''))
                ->template('emails/errorAlarm', 'Z77\\Shared', $context + ['installation' => $label]));
        } finally {
            self::$running = false;
        }
    }

    /** The path without its query; what could be a token or an address is replaced by «…». */
    private static function path(): string
    {
        if (!DI::getInstance()->has('Request')) {
            return '';
        }
        $path = explode('#', explode('?', DI::getRequest()->getRawRequestUri(), 2)[0], 2)[0];
        $path = (string) preg_replace('~[^/]*(?:@|%40)[^/]*|(?=[^/]*\d)[^/]{20,}|[^/]{40,}~i', '…', $path);

        return mb_substr($path, 0, 200);
    }
}
