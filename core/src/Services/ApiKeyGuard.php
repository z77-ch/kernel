<?php
namespace Z77\Core\Services;

use Z77\Core\DI,
    Z77\Core\Http\Request,
    Z77\Core\Http\Response\JsonResponse,
    Z77\Core\Http\Response\ResponseInterface,
    Z77\Shared\Api\ApiLog,
    Z77\Shared\Auth\ApiPrincipal,
    Z77\Shared\Auth\DeviceKeyResolverInterface,
    Z77\Shared\Auth\TenantKeyResolverInterface,
    Z77\Shared\Throttle\FileThrottle
;

/**
 * Guard for stateless API routes — a chain of two credentials, no session
 * involved (ADR-057):
 *
 *   1. `Authorization: Bearer <key>` → the tenant resolver (machine channel);
 *      a bearer that does not resolve is a 401, the cookie is not tried. No
 *      tenant resolver declared = the machine channel is off: a bearer answers
 *      the same throttled 401 as an unknown key (API-GUARD-001 — no oracle on
 *      the configuration, and no unthrottled 500 that logs on every call).
 *   2. else the device cookie {@see DEVICE_COOKIE} → the device resolver
 *      (device channel), only when an installation declares one;
 *   3. else 401.
 *
 * The device channel is browser-borne, so it is also a CSRF surface: every
 * cookie request must carry `X-Z77-App: 1` and, where the browser sends an
 * `Origin`, it must name this host; a POST must send one. Otherwise 403 (throttled
 * like a 401). A device cookie named twice in the raw header is a 401.
 *
 * One read passes WITHOUT the header (ADR-057 addendum 2026-12-23): an `<img>` of
 * the app cannot send one. A cookie GET or HEAD whose `Sec-Fetch-Site`, where sent,
 * is `same-origin` (and whose `Origin`, where sent, is this host) passes as
 * HEADER-LESS ({@see isHeaderless()}); the gateway then serves it only from a
 * service that opts in ({@see \Z77\Shared\Api\MediaApiServiceInterface}) and only
 * with a picture — anything else gets {@see refuseHeaderless()}, the 403 this guard
 * gave before. Writes keep the header rule unchanged.
 *
 * One door opens WITHOUT a credential: the code sign-in of an app user
 * (`POST /api/v1/devices/login` and `/verify`, {@see ANONYMOUS_SLUGS}, ADR-058) —
 * it is how a device gets its cookie. Both pass as an anonymous request
 * (principal null) under the same header/Origin rule, and only while a device
 * resolver is declared; module-api throttles them and judges the code. They stay
 * anonymous even when the browser carries a device cookie: a request with a
 * principal passes the idempotency store, which keeps the answer's headers — and
 * verify's `Set-Cookie` carries the plaintext secret.
 *
 * Verification only — key storage, administration, and revocation are behind
 * {@see TenantKeyResolverInterface} (`apiKeyResolver`, project code, at most
 * one) and {@see DeviceKeyResolverInterface} (`apiDeviceResolver`, module-api,
 * at most one).
 *
 * Denials follow the API envelope (docs/03-development/api-envelope-v1):
 * JSON error body, Cache-Control: no-store, 401 with WWW-Authenticate: Bearer.
 * A duplicate or wrongly typed resolver declaration is a config error and
 * throws — fail fast, not open. A MISSING one closes its channel (401).
 */
class ApiKeyGuard implements RequestGuardInterface
{
    /**
     * Unauthenticated attempts per source /64 and hour. Not a guessing risk
     * (keys are 32 random bytes) — a DISK risk: every 401 writes an api.log
     * line, and an unthrottled flood on shared hosting fills the volume
     * (config-split handoff, point 2). Past the limit: 429, and NO log line —
     * the flood itself is what must stop reaching the disk.
     */
    private const UNAUTH_LIMIT_PER_HOUR = 30;

    /** The device cookie (ADR-057): HttpOnly, Secure, SameSite=Strict, path `/api`. */
    public const DEVICE_COOKIE = 'z77_api_device';

    /**
     * The anonymous door (ADR-058): the slugs of `POST /api/v1/devices/login` and
     * `POST /api/v1/devices/verify` — nothing else passes without a credential.
     */
    public const ANONYMOUS_SLUGS = [['v1', 'devices', 'login'], ['v1', 'devices', 'verify']];

    private ?ApiPrincipal $principal = null;
    private bool $passed = false;
    private bool $headerless = false;

    public function __construct(private readonly ModuleManager $moduleManager) {}

    public function enforce(): ?ResponseInterface
    {
        $request = DI::getRequest();

        $key = $request->getBearerToken();
        if ($key !== null) {
            $principal = $this->resolver()?->resolve($key);
            if ($principal === null) {
                // Unknown and revoked keys — and any key while no tenant resolver is declared
                // (the machine channel is off) — answer identically, throttled: no oracle.
                return $this->unauthThrottled() ?? $this->unauthorized('Invalid bearer key.');
            }
            return $this->pass($principal);
        }

        $devices = $this->deviceResolver();
        if ($devices !== null) {
            // The sign-in first: a phone carrying a dead cookie must still be able to sign in anew.
            if (self::isAnonymousRequest($request)) {
                return $this->appOriginDenied($request) ?? $this->pass(null);
            }

            $cookie = $request->getCookie(self::DEVICE_COOKIE);
            if ($cookie !== null) {
                $denied = $this->appOriginDenied($request, true);
                if ($denied !== null) {
                    return $denied;
                }
                // A header-less read whose cookie fails gets the 403 it got before the read
                // exception (the header was checked first then) — not a 401 telling the cookie's fate.
                $headerless = !$request->isAppRequest();
                // The name twice in the raw header: one of them was planted (a sibling host under the
                // parent domain) and PHP silently kept the first — whose is unknown. Refused instead
                // of a `__Host-` cookie (ADR-057 amendment 2026-12-12, API-COOKIE-DUP-001).
                if ($request->countCookie(self::DEVICE_COOKIE) > 1) {
                    return $headerless ? $this->refuseHeaderless() : ($this->unauthThrottled() ?? $this->unauthorized('Invalid device.'));
                }
                $principal = $devices->resolve($cookie);
                if ($principal === null || !$principal->isDevice()) {
                    // Unknown, revoked, expired, app user inactive, person gone — one answer.
                    return $headerless ? $this->refuseHeaderless() : ($this->unauthThrottled() ?? $this->unauthorized('Invalid device.'));
                }
                return $this->pass($principal, $headerless);
            }
        }

        return $this->unauthThrottled() ?? $this->unauthorized('Missing bearer key.');
    }

    /**
     * Who called: the machine or device principal, or null for the anonymous
     * sign-in calls. Only valid after enforce() passed.
     */
    public function getPrincipal(): ?ApiPrincipal
    {
        if (!$this->passed) {
            throw new \LogicException('No principal resolved — enforce() has not passed.');
        }
        return $this->principal;
    }

    /** Tenant of the authenticated request. Only valid after enforce() passed with a principal. */
    public function getTenantId(): string
    {
        return $this->principal()->tenantId;
    }

    /**
     * Connection identity within the tenant, or null when the project resolves
     * tenants only. Opaque — pass through, never interpret (ApiPrincipal).
     * Only valid after enforce() passed with a principal.
     */
    public function getKeyRef(): ?string
    {
        return $this->principal()->keyRef;
    }

    /**
     * True when the request passed as a device read WITHOUT `X-Z77-App` (an `<img>` of the app,
     * ADR-057 addendum 2026-12-23). The gateway serves such a request only from a service that
     * opts in and only with a picture. Only valid after enforce() passed.
     */
    public function isHeaderless(): bool
    {
        if (!$this->passed) {
            throw new \LogicException('No principal resolved — enforce() has not passed.');
        }
        return $this->headerless;
    }

    /**
     * The answer to a header-less request the gateway does not serve: exactly the 403 this guard
     * gave a header-less request before the read exception existed — same body, counted against
     * the same anonymous budget (the unlogged 429 past it), the same log line. A prober learns
     * nothing it did not learn before.
     */
    public function refuseHeaderless(): ResponseInterface
    {
        return $this->unauthThrottled() ?? $this->forbidden('Missing X-Z77-App header.');
    }

    private function pass(?ApiPrincipal $principal, bool $headerless = false): null
    {
        $this->principal  = $principal;
        $this->passed     = true;
        $this->headerless = $headerless;
        return null;
    }

    private function principal(): ApiPrincipal
    {
        if ($this->principal === null) {
            throw new \LogicException('No principal resolved — enforce() has not passed.');
        }
        return $this->principal;
    }

    /** A POST to one of {@see ANONYMOUS_SLUGS}. Public: the gateway asks the same question (second lock). */
    public static function isAnonymousRequest(Request $request): bool
    {
        return $request->getMethod() === 'post' && self::isAnonymousPath($request->getSlugs());
    }

    /** @param list<string> $slugs `[v1, devices, login]` */
    public static function isAnonymousPath(array $slugs): bool
    {
        return in_array($slugs, self::ANONYMOUS_SLUGS, true);
    }

    /**
     * The CSRF rule of the device channel (ADR-057): the app header is mandatory;
     * an Origin, where sent, must be this host; a POST must send one (every
     * current browser does). A 403 envelope when violated, null when fine.
     * GETs from the app may lack an Origin — same-origin GETs do not send one.
     *
     * $deviceRead: the request carries the device cookie. Then a GET or HEAD may lack the
     * header when its `Sec-Fetch-Site`, where sent, is `same-origin` — a picture the app shows
     * with `<img>` (ADR-057 addendum 2026-12-23). `same-site`, `cross-site` and `none` (an
     * address typed or opened in a tab) stay refused. The Origin rule below applies all the
     * same. Whether the gateway serves the request is decided there; this only lets it pass.
     *
     * Every denial counts against the same anonymous budget as a failed credential (30 per /64
     * and hour, API-LOG-ANON-001): past it the answer is the unlogged 429, so a flood of
     * header-less or foreign-origin requests stops reaching the disk like a 401 flood.
     */
    private function appOriginDenied(Request $request, bool $deviceRead = false): ?ResponseInterface
    {
        if (!$request->isAppRequest() && !($deviceRead && self::isHeaderlessRead($request))) {
            return $this->refuseHeaderless();
        }

        $origin = $request->getOrigin();
        if ($origin === null) {
            return $request->isReadMethod() ? null : ($this->unauthThrottled() ?? $this->forbidden('Missing Origin header.'));
        }

        return self::originMatchesHost($origin, $request->getHost())
            ? null
            : ($this->unauthThrottled() ?? $this->forbidden('Foreign origin.'));
    }

    /** A GET or HEAD whose `Sec-Fetch-Site` is absent or `same-origin` — nothing else may lack the header. */
    private static function isHeaderlessRead(Request $request): bool
    {
        $site = $request->getFetchSite();
        return $request->isReadMethod() && ($site === null || $site === 'same-origin');
    }

    /** `https://example.ch[:port]` against the Host header (`example.ch[:port]`). */
    private static function originMatchesHost(string $origin, string $host): bool
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host']) || $host === '') {
            return false;
        }
        $authority = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $authority === $host;
    }

    /**
     * Counts the failed attempt against the caller's /64; the 429 response
     * once the window is exhausted, null while under it. No usable address
     * (CLI, malformed REMOTE_ADDR) counts nothing and stays on the 401 path —
     * refusing there would block a caller for a fault that is not theirs.
     */
    private function unauthThrottled(): ?ResponseInterface
    {
        $ip = FileThrottle::normalizeIp((string) (DI::getRequest()->getClientIp() ?? ''));
        if ($ip === null) {
            return null;
        }

        $throttle = new FileThrottle(
            rtrim(str_replace('\\', '/', ABS_BASE_PATH), '/') . '/var/lib/throttle/api'
        );
        if ($throttle->allow('unauth:' . $ip, self::UNAUTH_LIMIT_PER_HOUR, 3600)) {
            return null;
        }

        return new JsonResponse(
            ['error' => ['code' => 'throttled', 'message' => 'Rate limit exceeded.']],
            429,
            [
                'Retry-After'   => (string) $throttle->retryAfter(3600),
                'Cache-Control' => 'no-store',
            ]
        );
    }

    /**
     * Collects `apiKeyResolver` (FQCN) from the module configs. None = the
     * machine channel is off (an installation with the device channel only —
     * a bearer then answers 401, API-GUARD-001); several, or a wrong type, is
     * a config error.
     */
    private function resolver(): ?TenantKeyResolverInterface
    {
        $fqcns = $this->declared('apiKeyResolver');
        if ($fqcns === []) {
            return null;
        }
        if (count($fqcns) > 1) {
            throw new \LogicException('apiKeyResolver declared by more than one module: ' . implode(', ', $fqcns));
        }

        $resolver = new $fqcns[0]();
        if (!$resolver instanceof TenantKeyResolverInterface) {
            throw new \LogicException($fqcns[0] . ' must implement TenantKeyResolverInterface');
        }
        return $resolver;
    }

    /**
     * Collects `apiDeviceResolver` (FQCN). None = the device channel is off;
     * several, or a wrong type, is a config error.
     */
    private function deviceResolver(): ?DeviceKeyResolverInterface
    {
        $fqcns = $this->declared('apiDeviceResolver');
        if ($fqcns === []) {
            return null;
        }
        if (count($fqcns) > 1) {
            throw new \LogicException('apiDeviceResolver declared by more than one module: ' . implode(', ', $fqcns));
        }

        $resolver = new $fqcns[0]();
        if (!$resolver instanceof DeviceKeyResolverInterface) {
            throw new \LogicException($fqcns[0] . ' must implement DeviceKeyResolverInterface');
        }
        return $resolver;
    }

    /** @return list<string> the non-empty FQCN strings declared under $key across the module configs */
    private function declared(string $key): array
    {
        $fqcns = [];
        foreach ($this->moduleManager->getModuleKeys() as $moduleKey) {
            $fqcn = $this->moduleManager->getModuleConfig($moduleKey)?->get($key);
            if (is_string($fqcn) && $fqcn !== '') {
                $fqcns[] = $fqcn;
            }
        }
        return $fqcns;
    }

    private function unauthorized(string $message): JsonResponse
    {
        // Denials never reach the gateway's log call — log them here, tenant `-`.
        ApiLog::line(null, 401);

        return new JsonResponse(
            ['error' => ['code' => 'unauthorized', 'message' => $message]],
            401,
            ['WWW-Authenticate' => 'Bearer', 'Cache-Control' => 'no-store']
        );
    }

    private function forbidden(string $message): JsonResponse
    {
        ApiLog::line(null, 403);

        return new JsonResponse(
            ['error' => ['code' => 'forbidden', 'message' => $message]],
            403,
            ['Cache-Control' => 'no-store']
        );
    }
}
