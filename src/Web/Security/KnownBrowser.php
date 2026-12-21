<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\UserRepository;
use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;

/**
 * A browser that signed in here before, told apart by a cookie only this install can sign.
 *
 * {@see LoginRateLimiter} counts such a browser's failed sign-ins in a bucket of its own, so
 * guesses from its address, or from a proxy it shares, and the ceiling across every address
 * never lock it out. A forged or copied-across-installs cookie fails the signature and counts
 * as an unknown browser. The signing key is a file under the runtime directory, and losing it
 * only turns every browser back into an unknown one.
 *
 * The sign-in reads the cookie, and so does the current password a change on the settings pages
 * asks for, so it is on every path. Under Basic every page can carry the sign-in, so the cookie
 * is SameSite Lax, as the session cookie is, and a link followed from another site still names
 * the browser. Under Forms it is SameSite Strict.
 *
 * The signature covers the account's name and password hash, so it fails once either differs
 * from the ones the browser signed in with. A save, a settings file, a restored backup, and a
 * database put in place by hand all change the account, and each forgets the browsers known
 * before it without a step of its own. The browser that saved a change gets a new cookie.
 */
class KnownBrowser
{
    /** The cookie's name. */
    public const string COOKIE = 'tabularr_known_browser';

    /** The file name of the signing key under the runtime directory. */
    public const string KEY_FILE = AppDataRoot::KNOWN_BROWSER_KEY;

    public function __construct(
        private readonly string         $keyPath,
        private readonly UserRepository $userRepository,
        private readonly ResultHandler  $resultHandler,
    ) {}

    /** The id of the browser this request comes from when its cookie carries this install's signature, or null. */
    public function idFrom(Request $request): ?string
    {
        $values = $request->getCookieValues(self::COOKIE);
        $key = $values === [] ? null : $this->key(false);
        $account = $key === null ? null : $this->account();
        if ($key === null || $account === null) {
            return null;
        }
        // A cookie an older version scoped to /login is sent first there, and one signed for
        // another password must not hide the current one behind it.
        foreach ($values as $value) {
            if (preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{64})\z/', trim($value), $parts) === 1
                && hash_equals(self::signature($parts[1], $account, $key), $parts[2])) {
                return $parts[1];
            }
        }

        return null;
    }

    /**
     * The cookie value for a browser that just signed in, keeping `$id` when it already has one,
     * or null when there is no account or no key can be read or written.
     */
    public function value(?string $id): ?string
    {
        $account = $this->account();
        $key = $account === null ? null : $this->key(true);
        if ($account === null || $key === null) {
            return null;
        }
        $id ??= bin2hex(random_bytes(16));

        return $id . '.' . self::signature($id, $account, $key);
    }

    /** Sets the cookie for a browser that just signed in. Nothing is sent once headers have gone. */
    public function issue(?string $id, bool $https, AuthMethod $method): void
    {
        $value = $this->value($id);
        if ($value === null || headers_sent()) {
            return;
        }

        setcookie(self::COOKIE, $value, self::options($https, $method));
    }

    /**
     * Sets a new cookie for the browser that just changed the account, which keeps `$id` when its
     * cookie was good before the change. While sign-in is off nothing is set.
     */
    public function reissueAfterCredentialChange(?string $id, bool $https, AuthMethod $method): void
    {
        if ($method->isEnabled()) {
            $this->issue($id, $https, $method);
        }
    }

    /**
     * The cookie's attributes for a browser that signed in by `$method`.
     *
     * @return array{expires: int, path: string, domain: string, secure: bool, httponly: true, samesite: 'Lax'|'Strict'}
     */
    public static function options(bool $https, AuthMethod $method): array
    {
        $basic = $method === AuthMethod::Basic;

        return [
            'expires'  => time() + SettingsRegistry::KNOWN_BROWSER_DAYS * 86400,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => $basic ? 'Lax' : 'Strict',
        ];
    }

    /** The signature of browser `$id` for an account, under the install's key. */
    private static function signature(string $id, #[\SensitiveParameter] string $account, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', $id . "\n" . $account, $key);
    }

    /** The account's name and password hash, or null when there is no account or it cannot be read. */
    private function account(): ?string
    {
        $user = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $account = $user->isSuccess() ? $user->getValue() : null;

        return $account === null ? null : $account->username . "\n" . $account->passwordHash;
    }

    /** The signing key, created on first use when `$create`, or null when it cannot be had. */
    private function key(bool $create): ?string
    {
        return (new RuntimeKeyFile($this->keyPath))->key($create);
    }
}
