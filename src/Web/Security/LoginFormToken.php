<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;
use App\Web\Http\Request;

/**
 * The sign-in form's CSRF token, which needs no session.
 *
 * A session costs a file, and the sign-in page is the one page anybody can load, so a
 * session per visit let one client fill the disk with them. The page instead sets a random
 * nonce in a cookie scoped to `/login` and puts an HMAC of it in the form. `POST /login`
 * passes when the two match, and the session starts only once the password is right.
 *
 * A pair is not tied to a browser, since anyone who loads the page holds one. A forged post
 * fails because the cookie is SameSite Strict, so a post another site starts carries none,
 * and because {@see CsrfGuard} refuses a post whose `Origin` is not this app before it asks
 * for the pair. A forged sign-in would still need the password.
 */
class LoginFormToken
{
    /** The cookie's name. It is scoped to `/login`, the one path that reads it. */
    public const string COOKIE = 'tabularr_login_form';

    /** The file name of the signing key under the runtime directory. */
    public const string KEY_FILE = AppDataRoot::LOGIN_FORM_KEY;

    private readonly RuntimeKeyFile $keyFile;

    public function __construct(string $keyPath)
    {
        $this->keyFile = new RuntimeKeyFile($keyPath);
    }

    /**
     * Sets a fresh nonce cookie and answers the token the form carries, or '' when no key can
     * be had or the headers have gone.
     */
    public function issue(bool $https): string
    {
        $key = $this->keyFile->key(true);
        if ($key === null || headers_sent()) {
            return '';
        }

        $nonce = bin2hex(random_bytes(16));
        setcookie(self::COOKIE, $nonce, [
            'expires'  => 0,
            'path'     => '/login',
            'domain'   => '',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        return self::sign($nonce, $key);
    }

    /** Whether the request's form token is this install's signature of its nonce cookie. */
    public function validates(Request $request): bool
    {
        $nonce = trim((string) $request->getCookie(self::COOKIE, ''));
        if (preg_match('/\A[a-f0-9]{32}\z/', $nonce) !== 1) {
            return false;
        }
        $provided = trim($request->getStringInput('_csrf'));
        if ($provided === '') {
            return false;
        }
        $key = $this->keyFile->key(false);

        return $key !== null && hash_equals(self::sign($nonce, $key), $provided);
    }

    /** The token for a nonce, under a label of its own so no other signature under the key matches. */
    private static function sign(string $nonce, string $key): string
    {
        return hash_hmac('sha256', 'login-form|' . $nonce, $key);
    }
}
