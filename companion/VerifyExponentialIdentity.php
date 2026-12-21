<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Companion;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Filter for proxy mode: applies the identity the Exponential platform signed for this request. It
 * has no dependency on the platform's code, so `exponential:kernel:add codeigniter` copies it into
 * the application (app/Filters) and registers it as a global "before" filter.
 *
 * Settings (environment): EXP_MKB_INSTANCE, EXP_MKB_KEYS_FILE (JSON key id => base64 secret) or
 * EXP_MKB_KEYS, EXP_MKB_USERS (platform-master, separate), EXP_MKB_APPLY_ROLES (default 1).
 *
 * The claims are available to the application as `VerifyExponentialIdentity::claims()` (login,
 * roles: the instance's role map, MKB-R14). With CodeIgniter Shield installed and users linked
 * (platform-master), the user is found by username and its groups are set to the asserted roles
 * that exist as Shield groups. Anything unsigned or badly signed is ignored and logged, never
 * believed; a replay is refused across the pool through the application's cache.
 */
final class VerifyExponentialIdentity implements FilterInterface
{
    public const HEADER = 'X-Exp-Kernel-Identity';

    /** @var array{login: string|null, roles: list<string>}|null */
    private static ?array $claims = null;

    /** @return array{login: string|null, roles: list<string>}|null the verified identity of the current request */
    public static function claims(): ?array
    {
        return self::$claims;
    }

    /**
     * @param list<string>|null $arguments
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        self::$claims = null;
        $token = $request->getHeaderLine(self::HEADER);
        $request->removeHeader(self::HEADER);
        unset($_SERVER['HTTP_X_EXP_KERNEL_IDENTITY']);
        if ('' === $token) {
            return null;
        }
        $remember = \function_exists('cache') ? static function (string $nonce, int $until): bool {
            $cache = cache();
            $key = 'exp_mkb_nonce_' . hash('sha256', $nonce);
            if (null !== $cache->get($key)) {
                return false;
            }

            return (bool) $cache->save($key, 1, max(1, $until - time()));
        } : null;
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $body = method_exists($request, 'getBody') ? (string) $request->getBody() : '';
        try {
            $claims = AssertionCheck::verify($token, $request->getMethod(), '' === $path ? '/' : $path, $body, AssertionCheck::keysFromEnvironment(), (string) getenv('EXP_MKB_INSTANCE'), null, $remember);
        } catch (\RuntimeException $e) {
            error_log('exp-mkb-companion: identity refused: ' . $e->getMessage());

            return null;
        }
        $roles = '0' === (string) getenv('EXP_MKB_APPLY_ROLES') ? [] : array_values(array_unique(array_map('strval', (array) ($claims['roles'] ?? []))));
        self::$claims = ['login' => isset($claims['login']) ? (string) $claims['login'] : null, 'roles' => $roles];
        if (null !== self::$claims['login'] && 'separate' !== (getenv('EXP_MKB_USERS') ?: 'platform-master')) {
            self::applyShieldGroups(self::$claims['login'], $roles);
        }

        return null;
    }

    /**
     * @param list<string>|null $arguments
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    /** Shield's groups for the user: the asserted roles that are Shield groups, nothing else (MKB-R14). */
    public static function applyShieldGroups(string $login, array $roles): void
    {
        if (!\function_exists('auth') || !class_exists('Config\\AuthGroups')) {
            return;
        }
        $provider = auth()->getProvider();
        $user = $provider->findByCredentials(['username' => $login]) ?? $provider->findByCredentials(['email' => $login]);
        if (null === $user) {
            return;
        }
        $known = array_change_key_case((array) config('AuthGroups')->groups, \CASE_LOWER);
        $groups = array_values(array_filter(array_map('strtolower', $roles), static fn (string $r): bool => isset($known[$r])));
        $user->syncGroups(...$groups);
    }
}
