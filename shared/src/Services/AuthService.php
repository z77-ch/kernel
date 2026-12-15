<?php
namespace Z77\Shared\Services;

use Z77\Shared\Auth\AccessLog,
    Z77\Shared\Auth\AuthUser,
    Z77\Shared\Auth\SessionPolicy,
    Z77\Shared\Entities\BackendUser,
    Z77\Shared\Libraries\Convention\Naming,
    Z77\Core\Session\SessionManager,
    Z77\Core\Controller\ControllerHandler,
    Z77\Core\Config\AuthRole,
    Z77\Core\DI
;

class AuthService
{
    private SessionManager $sessionManager;
    private ControllerHandler $controllerHandler;

    /**
     * Session key: why a backend identity was just removed by its clock (SessionPolicy::EXPIRED_*).
     * The login page reads it once, for its one sentence; a new login clears it.
     */
    public const EXPIRED_KEY = 'auth.expired';

    private ?AuthUser  $currentUser  = null;
    private ?BackendUser $verifiedUser = null;
    private bool $secondFactorPassed = false;
    /** What proved the person, for the sign-in log: `password` | `code` | `device`. */
    private string $provenBy = 'password';
    private ?SessionPolicy $sessionPolicy;

    /** @param ?SessionPolicy $sessionPolicy null = the installation's (`config/client/auth.inc.php`), read on first use */
    public function __construct(SessionManager $sessionManager, ControllerHandler $controllerHandler, ?SessionPolicy $sessionPolicy = null)
    {
        $this->sessionManager    = $sessionManager;
        $this->controllerHandler = $controllerHandler;
        $this->sessionPolicy     = $sessionPolicy;
    }

    public static function hasSufficientRole(AuthUser $authUser, string $requiredRole): bool
    {
        $hierarchy   = AuthRole::getRoleHierarchy();
        $userRoles   = $authUser->getRoles();
        $userMax     = 0;

        foreach ($userRoles as $role) {
            if (isset($hierarchy[$role])) {
                $userMax = max($userMax, $hierarchy[$role]);
            }
        }

        $requiredLevel = $hierarchy[$requiredRole] ?? PHP_INT_MAX;

        return $userMax >= $requiredLevel;
    }

    /**
     * The role the current request's controller/action requires — what
     * AccessGuard compares the session against. Delegates to
     * {@see resolveRoleFor()}; the backend menu (ADR-045) asks the same method
     * for every entry, so what a user sees and what he may call cannot differ.
     */
    public function resolveRoleForCurrentController(): string
    {
        // Config keys use the short class name without namespace (e.g. 'LoginController'),
        // nested under the group so base names only need to be unique within a group.
        return $this->resolveRoleFor(
            $this->controllerHandler->getCurrentModule(),
            $this->controllerHandler->getCurrentGroup(),
            Naming::toClassBaseName($this->controllerHandler->getCurrentControllerClassName()),
            $this->controllerHandler->getCurrentActionMethod()
        ) ?? '';  // unknown module: '' is no role → hasSufficientRole() denies everyone
    }

    /**
     * The role an arbitrary target requires, read from that module's config.
     * Null when the module is not installed (there is nothing to reach).
     *
     * @param string $controllerBaseName short class name, e.g. 'ContentController'
     * @param string $actionMethod       method name, e.g. 'listAction'
     */
    public function resolveRoleFor(string $module, string $group, string $controllerBaseName, string $actionMethod): ?string
    {
        $moduleConfig = DI::getModuleManager()->getModuleConfig($module);
        if ($moduleConfig === null) {
            return null;
        }

        return self::requiredRole(
            $moduleConfig->get('moduleRole'),
            $moduleConfig->get('controllers') ?? [],
            $group,
            $controllerBaseName,
            $actionMethod
        );
    }

    /**
     * The access rule itself, pure (config values in, role out) so it can be
     * checked without a running application (tests/backend-access.php).
     *
     * Action role > controller role > module role > GUEST. Config lookup is
     * controllers[$group][$controllerBaseName] (or the group wildcard '*'),
     * then its 'actions'[$actionMethod] (or the action wildcard '*').
     */
    public static function requiredRole(
        ?string $moduleRole,
        array $controllers,
        string $group,
        string $controllerBaseName,
        string $actionMethod
    ): string {
        $defaultRole = $moduleRole ?? AuthRole::GUEST;

        $groupControllers = $controllers[$group] ?? [];
        $controllerConfig = $groupControllers[$controllerBaseName] ?? $groupControllers['*'] ?? null;

        $controllerRole = $defaultRole;
        $actionRole     = null;

        if ($controllerConfig) {
            $controllerRole = $controllerConfig['controllerRole'] ?? $defaultRole;
            $actions        = $controllerConfig['actions'] ?? [];
            $actionRole     = $actions[$actionMethod] ?? $actions['*'] ?? null;
        }

        return $actionRole ?? $controllerRole ?? $defaultRole;
    }

    /**
     * May $user call this route? Takes URL segments as a navigation entry
     * stores them (`backend`, `content`, `meta-data`, `list`); an empty action
     * means the controller's default action, resolved the way the Request does.
     * False for a module that is not installed.
     */
    public function canReach(AuthUser $user, string $module, string $group, string $controller, string $action): bool
    {
        $moduleManager = DI::getModuleManager();
        if ($action === '') {
            $action = $moduleManager->getDefaultActionForController($module, $group, $controller)
                ?? $moduleManager->getDefaultAction($module)
                ?? '';
        }

        $required = $this->resolveRoleFor(
            $module,
            $group,
            Naming::toCamelCase($controller) . 'Controller',
            Naming::toActionMethod($action)
        );

        return $required !== null && self::hasSufficientRole($user, $required);
    }

    public function getCurrentUser(): AuthUser
    {
        if ($this->currentUser !== null) {
            return $this->currentUser;
        }

        $data = $this->sessionManager->get('auth_user', null);

        if ($data && !$this->sessionIsCurrent($data)) {
            $this->sessionManager->remove('auth_user');
            $data = null;
        }
        if ($data) {
            $data = $this->withinSessionClocks($data);
        }

        $this->currentUser = $data
            ? new AuthUser([
                'id'        => $data['id'],
                'user_name' => $data['user_name'],
                'roles'     => $data['roles'] ?? [AuthRole::GUEST],
                'realm'     => $data['realm'] ?? AuthUser::REALM_BACKEND,
            ])
            : new AuthUser([
                'id'        => 0,
                'user_name' => 'guest',
                'roles'     => [AuthRole::GUEST],
            ]);

        return $this->currentUser;
    }

    /**
     * Is this session still valid against the stored user? Backend realm only — a member-realm id
     * lives in another id space, and cron or API identities have no `auth_user` at all. Runs once
     * per request (getCurrentUser() memoizes).
     *
     * A password change raises the user's stamp, which ends the sessions carrying the old one
     * ({@see BackendUser::bumpAuthEpoch()}). A session without a stamp and a user without the field
     * both read 0, so a deploy ends nothing. A user no longer in the store ends the session too:
     * until now his session kept the roles it was started with.
     *
     * A lookup that FAILS (corrupt store, no DI in an offline harness) proves nothing about this
     * session: it stays valid with a log line, as it was before the stamp existed.
     */
    private function sessionIsCurrent(array $data): bool
    {
        if (($data['realm'] ?? AuthUser::REALM_BACKEND) !== AuthUser::REALM_BACKEND) {
            return true;
        }

        try {
            $user = DI::getUnifiedEntityManager()->getRepository(BackendUser::class)->find((int) ($data['id'] ?? 0));
        } catch (\Throwable $e) {
            error_log('AuthService: session stamp not checked — ' . $e->getMessage());
            return true;
        }

        return $user instanceof BackendUser && self::stampMatches($data, $user);
    }

    /**
     * The two clocks of a backend login (LOGIN-SESSION-001): idle and absolute, from timestamps in
     * the slot itself, checked on every request — never left to PHP's session collector. Run out:
     * the identity goes and the reason waits in {@see EXPIRED_KEY} for the login page. Still
     * running: this request is the new «last seen». Returns the slot, or null when it ran out.
     *
     * Backend realm only: the member door has its own idle clock (MemberSession). A slot from
     * before the clocks existed is stamped now and runs from here.
     */
    private function withinSessionClocks(array $data): ?array
    {
        if (($data['realm'] ?? AuthUser::REALM_BACKEND) !== AuthUser::REALM_BACKEND) {
            return $data;
        }

        $now    = time();
        $reason = ($this->sessionPolicy ??= SessionPolicy::fromConfig())->expiryOf($data, $now);
        if ($reason !== null) {
            $this->sessionManager->remove('auth_user');
            $this->sessionManager->set(self::EXPIRED_KEY, $reason);
            return null;
        }

        // A live poll (`X-Z77-Live: 1`, fetch.md FETCH-LIVE-001) is a visible tab asking, not a
        // person at work: it may run out the clocks, it never winds the idle one back (owner
        // decision 2026-11-01, the member's rule; backend since 2026-12-11). A slot without stamps
        // is still stamped, or its clocks would never start.
        if ((int) ($data['login_at'] ?? 0) > 0 && (int) ($data['seen_at'] ?? 0) > 0 && $this->isLivePoll()) {
            return $data;
        }

        $data['login_at'] = (int) ($data['login_at'] ?? 0) ?: $now;
        $data['seen_at']  = $now;
        $this->sessionManager->set('auth_user', $data);

        return $data;
    }

    /** False without a Request in the container (an offline caller): only an HTTP poll is one. */
    private function isLivePoll(): bool
    {
        return DI::getInstance()->has('Request') && DI::getRequest()->isLiveRequest();
    }

    /** The rule itself, pure: a missing stamp reads 0, a mismatch in either direction is stale. */
    public static function stampMatches(array $sessionData, BackendUser $user): bool
    {
        return (int) ($sessionData['auth_epoch'] ?? 0) === $user->getAuthEpoch();
    }

    /**
     * The user changed his OWN password, roles or second factor: he stays signed in here, with his
     * current roles, while his other sessions end. The session id changes too: the same cookie
     * copied elsewhere is one of the sessions that must end. Does nothing for any other session, so
     * the caller need not ask whose account it was.
     */
    public function renewSessionStamp(BackendUser $user): void
    {
        $data = $this->sessionManager->get('auth_user', null);
        if (!is_array($data)
            || ($data['realm'] ?? AuthUser::REALM_BACKEND) !== AuthUser::REALM_BACKEND
            || (int) ($data['id'] ?? 0) !== $user->getId()
        ) {
            return;
        }

        $this->sessionManager->regenerate();
        $data['auth_epoch'] = $user->getAuthEpoch();
        $data['roles']      = $user->getRoles();
        $this->sessionManager->set('auth_user', $data);
        $this->currentUser = null;
    }

    public function canLogin(BackendUser $user, string $password): ?self
    {
        $this->secondFactorPassed = false;
        if (!password_verify($password, $user->getPasswordHash())) {
            return null;
        }
        $this->verifiedUser = $user;
        $this->provenBy     = 'password';
        return $this;
    }

    /**
     * The code page's way to {@see login()}: the password was checked in an earlier request and
     * the code in this one (login.md BACKEND-2FA-001). Only for a caller that has just seen a
     * valid code for exactly this user.
     */
    public function passedSecondFactor(BackendUser $user): self
    {
        $this->verifiedUser       = $user;
        $this->secondFactorPassed = true;
        $this->provenBy           = 'code';
        return $this;
    }

    /**
     * The remembered device's way to {@see login()} (login.md LOGIN-REMEMBER-001): no password in
     * this request, the device presented a token that was issued at the end of a COMPLETE login.
     * Only for a caller that has just redeemed such a token for exactly this user.
     *
     * @param bool $coversSecondFactor the installation lets a remembered device skip the code
     *        (`rememberSkipsSecondFactor`); false leaves login() refusing an account with 2FA
     */
    public function restoredFromDevice(BackendUser $user, bool $coversSecondFactor): self
    {
        $this->verifiedUser       = $user;
        $this->secondFactorPassed = $coversSecondFactor;
        $this->provenBy           = 'device';
        return $this;
    }

    public function login(): void
    {
        if ($this->verifiedUser === null) {
            throw new \LogicException('login() requires a prior successful canLogin()');
        }
        // A password alone never opens an account with 2FA, whoever calls this (a project's own
        // login controller, a future door). Failing loudly beats a silent bypass.
        if ($this->verifiedUser->hasTotp() && !$this->secondFactorPassed) {
            throw new \LogicException('login() requires the second factor for this account');
        }
        $user = $this->verifiedUser;
        $this->verifiedUser       = null;
        $this->secondFactorPassed = false;

        $this->sessionManager->regenerate();
        $now     = time();
        $payload = [
            'id'         => $user->getId(),
            'user_name'  => $user->getUsername(),
            'roles'      => $user->getRoles(),
            'realm'      => AuthUser::REALM_BACKEND,
            'auth_epoch' => $user->getAuthEpoch(),
            // The two clocks of SessionPolicy start here.
            'login_at'   => $now,
            'seen_at'    => $now,
        ];
        $this->currentUser = new AuthUser($payload);
        $this->sessionManager->set('auth_user', $payload);
        $this->sessionManager->remove(self::EXPIRED_KEY);
        // Every backend door passes here, a project's own too (access-log.md).
        AccessLog::write('login', AccessLog::BACKEND, $user->getId(), $user->getUsername(), $this->provenBy);
    }

    public function logout(): void
    {
        $data = $this->sessionManager->get('auth_user', null);
        $this->currentUser = null;
        $this->sessionManager->remove('auth_user');
        if (is_array($data) && ($data['realm'] ?? AuthUser::REALM_BACKEND) === AuthUser::REALM_BACKEND) {
            AccessLog::write('logout', AccessLog::BACKEND, (int) ($data['id'] ?? 0), (string) ($data['user_name'] ?? ''));
        }
    }

    // ── member realm (ADR-029 second decision) ─────────────────────────────
    //
    // The member session (module-member) is the source of truth for WHO is
    // signed in as a customer; these two methods are its per-request
    // projection into the ACL identity, called by the module's AuthBridge
    // BEFORE AccessGuard resolves roles. They never regenerate the session id
    // (fixation defense lives in MemberSession start/end) and they never
    // touch a backend identity: an existing backend login always wins.

    /**
     * Projects a signed-in member account into the ACL identity.
     *
     * ⚠️ The member realm is capped below `member` (ADR-029 amendment 2026-12-12, security.md
     * MEM-REALM-CAP-001): the gate compares levels across realms, so a role at or above
     * {@see AuthRole::MEMBER} on a member account — set by a project's activation hook, say —
     * would open backend routes. Such roles are dropped here, with one log line per projection;
     * a role the hierarchy does not know stays (it counts as level 0 at the gate).
     *
     * @param ?string $language the account's own language (null = none chosen) — rendered by
     *        the kernel where the requested module opts in (`languageFromAccount`, ADR-056)
     */
    public function establishMemberIdentity(string $accountId, string $displayName, array $roles, ?string $language = null): void
    {
        $existing = $this->sessionManager->get('auth_user', null);
        if ($existing !== null && ($existing['realm'] ?? AuthUser::REALM_BACKEND) === AuthUser::REALM_BACKEND) {
            return; // backend session present — never downgrade it
        }

        $hierarchy = AuthRole::getRoleHierarchy();
        $cap       = $hierarchy[AuthRole::MEMBER];
        $kept      = [];
        $dropped   = [];
        foreach ($roles as $role) {
            if (isset($hierarchy[$role]) && $hierarchy[$role] >= $cap) {
                $dropped[] = (string)$role;
                continue;
            }
            $kept[] = $role;
        }
        if ($dropped !== []) {
            error_log('AuthService: member account ' . $accountId . ' carried roles at or above member, dropped from its identity: ' . implode(', ', $dropped));
        }
        $roles = $kept;

        $payload = [
            'id'        => $accountId,
            'user_name' => $displayName,
            'roles'     => $roles,
            'realm'     => AuthUser::REALM_MEMBER,
            'language'  => $language,
        ];
        $this->currentUser = new AuthUser($payload);
        $this->sessionManager->set('auth_user', $payload);
    }

    /** Removes a member-realm identity (sign-out, idle expiry, account gone). */
    public function clearMemberIdentity(): void
    {
        $existing = $this->sessionManager->get('auth_user', null);
        if ($existing === null || ($existing['realm'] ?? AuthUser::REALM_BACKEND) !== AuthUser::REALM_MEMBER) {
            return;
        }
        $this->currentUser = null;
        $this->sessionManager->remove('auth_user');
    }
}
