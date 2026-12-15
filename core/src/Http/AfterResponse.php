<?php

namespace Z77\Core\Http;

/**
 * Runs a job once the answer is out: a mail must not hold up the person waiting for the page.
 *
 * At shutdown, after the response was handed to the client where the server can do that (PHP-FPM,
 * LiteSpeed); elsewhere the body is out but the connection stays open until the job is done. The
 * session is closed first: a job of some seconds would otherwise block the next request of the
 * same browser on the session's lock.
 *
 * Nothing reaches the caller: a job that throws is one log line. On the CLI there is no response,
 * the job runs at once.
 */
final class AfterResponse
{
    /** PHP-FPM and LiteSpeed can end the response and keep running. */
    public static function canFinishEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /** @param \Closure(): void $job */
    public static function run(\Closure $job): void
    {
        if (PHP_SAPI === 'cli') {
            self::guarded($job);
            return;
        }

        register_shutdown_function(static function () use ($job): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            self::guarded($job);
        });
    }

    private static function guarded(\Closure $job): void
    {
        try {
            $job();
        } catch (\Throwable $e) {
            error_log('AfterResponse: job failed — ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
}
