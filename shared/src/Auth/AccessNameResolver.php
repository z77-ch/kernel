<?php

namespace Z77\Shared\Auth;

/**
 * Says who an id of the sign-in log is, for the realms whose lines carry the id only
 * ({@see AccessLog}): the module that owns the accounts declares its class in its own config, so
 * the backend screen knows neither module (access-log.md).
 *
 * ```php
 * // module-member: memberConfig.inc.php
 * 'accessLogNames' => ['member' => \Z77\Module\Member\Services\MemberAccessNames::class],
 * ```
 *
 * Built without arguments, asked when the screen is shown, once per id: the name lives in the
 * account, never in the log.
 */
interface AccessNameResolver
{
    /** The module config key: realm => class. */
    public const CONFIG_KEY = 'accessLogNames';

    /** The name as the account holds it now, or null when there is no such account. */
    public function nameOf(string $id): ?string;
}
