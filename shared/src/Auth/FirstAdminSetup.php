<?php

namespace Z77\Shared\Auth;

use Z77\Shared\Repositories\BackendUserRepository;

/**
 * The first-admin setup of a NON-INTERACTIVE install, in one place: where its one-time token
 * lives, where it is redeemed, and when it is still pending (security.md «install / setup model»).
 *
 *   - `Install` writes the token and names it in its closing lines,
 *   - `SetupController` redeems it (and locks once a user exists),
 *   - `LoginController` links to the setup while it is pending (login.md LOGIN-SETUP-HINT-001).
 *
 * Paths are taken relative to the project root the caller passes: the installer has no
 * ABS_BASE_PATH, a request does.
 */
final class FirstAdminSetup
{
    /** Project-relative path of the token file: filesystem only, never under public/. */
    public const TOKEN_FILE = 'data/framework/auth/SETUP_TOKEN';

    /** The setup screen. No friendly alias by design (a bootstrap route stays out of navigation.json). */
    public const URL = '/backend/system/setup/setup';

    public static function tokenPath(string $baseDir): string
    {
        return rtrim(str_replace('\\', '/', $baseDir), '/') . '/' . self::TOKEN_FILE;
    }

    /** Cheap: one is_file(). Says nothing about the token's content. */
    public static function hasToken(string $baseDir): bool
    {
        return is_file(self::tokenPath($baseDir));
    }

    /** The on-disk token, or null when the file is missing or empty (setup not available). */
    public static function readToken(string $baseDir): ?string
    {
        $path = self::tokenPath($baseDir);
        if (!is_file($path)) {
            return null;
        }
        $raw = trim((string) file_get_contents($path));
        return $raw === '' ? null : $raw;
    }

    /**
     * Single use: dropped once any user exists — the token and any claim a request left behind
     * ({@see claimToken}).
     */
    public static function discardToken(string $baseDir): void
    {
        $path = self::tokenPath($baseDir);
        foreach (array_merge([$path], glob($path . '.claimed-*') ?: []) as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Claims the token for ONE redemption (SETUP-RACE-001): the file is renamed to a name only
     * this request knows. `rename()` is atomic within a filesystem, so of two requests carrying
     * the right token at the same moment exactly one gets the file; the other finds none and is
     * refused — it can no longer create a second «first» admin. The claimed file must still hold
     * `$token` (an installer may have written a new one since the form was read); otherwise the
     * claim is given back and null returned. Null too when the token is gone.
     *
     * The holder then either burns the claim ({@see burnClaim}, the admin exists) or gives it
     * back ({@see releaseClaim}, storing failed). A request that dies in between leaves the claim
     * file and no token: the setup is unavailable until the installer issues a new token, and
     * {@see discardToken} sweeps the leftover once a user exists.
     *
     * @return string|null the claim path
     */
    public static function claimToken(string $baseDir, string $token): ?string
    {
        $path  = self::tokenPath($baseDir);
        $claim = $path . '.claimed-' . bin2hex(random_bytes(8));
        if (!is_file($path) || !@rename($path, $claim)) {
            return null;
        }
        $held = trim((string) @file_get_contents($claim));
        if ($held === '' || $token === '' || !hash_equals($held, $token)) {
            self::releaseClaim($baseDir, $claim);
            return null;
        }

        return $claim;
    }

    /** Gives a claimed token back (the admin could not be stored); a newer token on disk wins. */
    public static function releaseClaim(string $baseDir, string $claim): void
    {
        $path = self::tokenPath($baseDir);
        if (is_file($path) || !@rename($claim, $path)) {
            @unlink($claim);
        }
    }

    /** Burns a claimed token: the admin exists, the setup is spent. */
    public static function burnClaim(string $claim): void
    {
        if (is_file($claim)) {
            @unlink($claim);
        }
    }

    /** Once any backend user exists, the setup is locked for good. */
    public static function userExists(BackendUserRepository $users): bool
    {
        return $users->findAll() !== [];
    }

    /**
     * True while the first admin is still to be created: a token on disk and no backend user.
     * The token is checked first, so an installed system pays one is_file() and never loads
     * the user store for this.
     */
    public static function isPending(BackendUserRepository $users, string $baseDir): bool
    {
        return self::hasToken($baseDir) && !self::userExists($users);
    }
}
