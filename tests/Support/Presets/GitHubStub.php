<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

/**
 * Answers the calls the preset website makes as GitHub's documentation says GitHub does, refusals
 * included.
 *
 * A test asks it directly. The lab's server asks it over HTTPS, under GitHub's own names.
 */
final class GitHubStub
{
    public const string CLIENT_ID = 'Iv23liExample';

    public const string CLIENT_SECRET = 'example-client-secret-0123456789abcdef01';

    public const string WEBHOOK_SECRET = 'example-webhook-secret-0123456789';

    /** A code counts for ten minutes. */
    private const int CODE_SECONDS = 600;

    /** The accounts of the stub, by login. GitHub's own answer holds many more fields, and a few stand for them. */
    public const array USERS = [
        'operator-example'   => ['id' => 1001, 'type' => 'User', 'created_at' => '2015-03-04T05:06:07Z', 'verified' => true],
        'stranger'        => ['id' => 2002, 'type' => 'User', 'created_at' => '2019-11-12T13:14:15Z', 'verified' => true],
        'newcomer'        => ['id' => 3003, 'type' => 'User', 'created_at' => '2026-11-20T00:00:00Z', 'verified' => true],
        'no-email'        => ['id' => 4004, 'type' => 'User', 'created_at' => '2020-01-01T00:00:00Z', 'verified' => false],
        'a-bot'           => ['id' => 5005, 'type' => 'Bot', 'created_at' => '2020-01-01T00:00:00Z', 'verified' => true],
    ];

    /** @var array<string, array{login: string, challenge: string, redirect: string, at: int}> The codes that were given and not used. */
    public array $codes = [];

    /** @var array<string, string> The tokens that count, with their account's login. */
    public array $tokens = [];

    /** @var list<string> Every token that was ever given. */
    public array $given = [];

    /** @var array<string, string> The refresh tokens that count, with their account's login. */
    public array $refreshTokens = [];

    /**
     * Whether the App's user tokens expire, which GitHub App settings turn on by default. GitHub then
     * gives a refresh token with each access token, which revoking the access token leaves counting.
     */
    public bool $expiresTokens = true;

    public bool $refusesToDeleteGrant = false;

    /** @var list<string> Each call, as its method and path. */
    public array $calls = [];

    public bool $isDown = false;

    public bool $refusesToRevoke = false;

    /**
     * @param string $callback The address the App names as its callback.
     */
    public function __construct(
        private readonly string $callback,
    ) {}

    /**
     * Lets a person allow or refuse the sign-in, and answers where GitHub sends the browser.
     *
     * @param array<array-key, mixed> $query The query string of the authorize address.
     */
    public function authorize(array $query, string $login, int $now, bool $isAllowed = true): string
    {
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $back  = fn(array $values): string => $this->callback . '?' . http_build_query($values + ['state' => $state]);
        if (($query['redirect_uri'] ?? $this->callback) !== $this->callback) {
            return $back(['error' => 'redirect_uri_mismatch', 'error_description' => 'The redirect_uri MUST match the registered callback URL for this application.']);
        }
        $challenge = is_string($query['code_challenge'] ?? null) ? $query['code_challenge'] : '';
        if (($query['client_id'] ?? '') !== self::CLIENT_ID || ($challenge !== '' && (strlen($challenge) !== 43 || ($query['code_challenge_method'] ?? '') !== 'S256'))) {
            return 'https://github.com/404';
        }
        if (!$isAllowed) {
            return $back(['error' => 'access_denied', 'error_description' => 'The user has denied your application access.']);
        }
        $code = bin2hex(random_bytes(10));
        $this->codes[$code] = ['login' => $login, 'challenge' => $challenge, 'redirect' => $this->callback, 'at' => $now];

        return $back(['code' => $code]);
    }

    /**
     * Answers a call to github.com or api.github.com.
     *
     * @param array<string, string> $headers By lowercase name.
     * @return array{int, string} The status and the body.
     */
    public function answer(string $method, string $url, array $headers, string $body, int $now): array
    {
        $parts = parse_url($url);
        $host  = is_array($parts) ? $parts['host'] ?? '' : '';
        $path  = is_array($parts) ? $parts['path'] ?? '' : '';
        $this->calls[] = $method . ' ' . $path;

        return match (true) {
            $this->isDown                                                      => [503, 'Service unavailable'],
            ($headers['user-agent'] ?? '') === ''                              => [403, 'Request forbidden by administrative rules. Please make sure your request has a User-Agent header.'],
            $method . ' ' . $host . $path === 'POST github.com/login/oauth/access_token' => $this->accessToken($body, $now),
            $method . ' ' . $host . $path === 'GET api.github.com/user'        => $this->user($headers),
            $method . ' ' . $host . $path === 'GET api.github.com/zen'         => [200, 'Keep it logically awesome.'],
            $method . ' ' . $host . $path === 'DELETE api.github.com/applications/' . self::CLIENT_ID . '/token' => $this->deleteToken($headers, $body),
            $method . ' ' . $host . $path === 'DELETE api.github.com/applications/' . self::CLIENT_ID . '/grant' => $this->deleteGrant($headers, $body),
            default                                                            => self::json(404, ['message' => 'Not Found']),
        };
    }

    /**
     * Takes an account's permission back, as its settings page does, and answers the message GitHub
     * then sends, with the signature of its body.
     *
     * @return array{body: string, signature: string}
     */
    public function revoke(string $login): array
    {
        $this->tokens = array_filter($this->tokens, static fn(string $operator): bool => $operator !== $login);
        $this->refreshTokens = array_filter($this->refreshTokens, static fn(string $operator): bool => $operator !== $login);
        $body = json_encode(['action' => 'revoked', 'sender' => self::describe($login)], JSON_THROW_ON_ERROR);

        return ['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, self::WEBHOOK_SECRET)];
    }

    /**
     * @return array{int, string}
     */
    private function accessToken(string $body, int $now): array
    {
        parse_str($body, $fields);
        if (($fields['client_id'] ?? '') !== self::CLIENT_ID || ($fields['client_secret'] ?? '') !== self::CLIENT_SECRET) {
            return self::json(200, ['error' => 'incorrect_client_credentials', 'error_description' => 'The client_id and/or client_secret passed are incorrect.']);
        }
        $name = is_string($fields['code'] ?? null) ? $fields['code'] : '';
        $code = $this->codes[$name] ?? null;
        unset($this->codes[$name]);
        $verifier = is_string($fields['code_verifier'] ?? null) ? $fields['code_verifier'] : '';
        if ($code === null || $now - $code['at'] > self::CODE_SECONDS || ($code['challenge'] !== '' && $code['challenge'] !== rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))) {
            return self::json(200, ['error' => 'bad_verification_code', 'error_description' => 'The code passed is incorrect or expired.']);
        }
        if (($fields['redirect_uri'] ?? $this->callback) !== $code['redirect']) {
            return self::json(200, ['error' => 'redirect_uri_mismatch', 'error_description' => 'The redirect_uri MUST match the registered callback URL for this application.']);
        }
        if (!self::USERS[$code['login']]['verified']) {
            return self::json(200, ['error' => 'unverified_user_email', 'error_description' => 'The user must have a verified primary email.']);
        }
        $token = 'ghu_' . substr(base64_encode(hash('sha512', random_bytes(16))), 0, 36);
        $this->tokens[$token] = $code['login'];
        $this->given[]        = $token;
        if (!$this->expiresTokens) {
            return self::json(200, ['access_token' => $token, 'scope' => '', 'token_type' => 'bearer']);
        }
        $refresh = 'ghr_' . bin2hex(random_bytes(38));
        $this->refreshTokens[$refresh] = $code['login'];

        return self::json(200, ['access_token' => $token, 'expires_in' => 28_800, 'refresh_token' => $refresh, 'refresh_token_expires_in' => 15_897_600, 'scope' => '', 'token_type' => 'bearer']);
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string}
     */
    private function user(array $headers): array
    {
        $login = $this->tokens[(string) preg_replace('/^Bearer /', '', $headers['authorization'] ?? '')] ?? null;

        return $login === null ? self::json(401, ['message' => 'Bad credentials']) : self::json(200, self::describe($login));
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string}
     */
    private function deleteToken(array $headers, string $body): array
    {
        if (($headers['authorization'] ?? '') !== 'Basic ' . base64_encode(self::CLIENT_ID . ':' . self::CLIENT_SECRET)) {
            return self::json(401, ['message' => 'Requires authentication']);
        }
        $data  = json_decode($body, true);
        $token = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        if ($this->refusesToRevoke || !isset($this->tokens[$token])) {
            return self::json(422, ['message' => 'Validation Failed']);
        }
        unset($this->tokens[$token]);

        return [204, ''];
    }

    /**
     * Ends the account's grant of the App, which GitHub says deletes every token of the App for
     * that account, its refresh tokens with them. The access token in the body names the grant.
     *
     * @param array<string, string> $headers
     * @return array{int, string}
     */
    private function deleteGrant(array $headers, string $body): array
    {
        if (($headers['authorization'] ?? '') !== 'Basic ' . base64_encode(self::CLIENT_ID . ':' . self::CLIENT_SECRET)) {
            return self::json(401, ['message' => 'Requires authentication']);
        }
        $data  = json_decode($body, true);
        $token = is_array($data) && is_string($data['access_token'] ?? null) ? $data['access_token'] : '';
        $login = $this->tokens[$token] ?? null;
        if ($this->refusesToDeleteGrant || $login === null) {
            return self::json(422, ['message' => 'Validation Failed']);
        }
        $this->tokens        = array_filter($this->tokens, static fn(string $owner): bool => $owner !== $login);
        $this->refreshTokens = array_filter($this->refreshTokens, static fn(string $owner): bool => $owner !== $login);

        return [204, ''];
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(string $login): array
    {
        $user = self::USERS[$login];
        unset($user['verified']);

        return ['login' => $login, 'node_id' => 'MDQ6VXNlcjE=', 'avatar_url' => 'https://avatars.githubusercontent.com/u/1', 'name' => 'A Real Name', 'email' => 'person@example.com', 'location' => 'Somewhere'] + $user;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{int, string}
     */
    private static function json(int $status, array $data): array
    {
        return [$status, json_encode($data, JSON_THROW_ON_ERROR)];
    }
}
