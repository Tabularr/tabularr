<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use FeedbackSite\Host\FeedbackConfig;
use SensitiveParameter;

/**
 * Asks GitHub which account signed in, with the GitHub App's web flow and PKCE.
 *
 * The token GitHub gives is used for one question and then ended, whatever the answer was. It is in
 * no file, no row, and no log. A GitHub App whose user tokens expire, which is GitHub's default for a new
 * App, also gives a refresh token that revoking the access token leaves counting for six months, so the
 * sign-in then deletes the account's grant of the App, which ends both. GitHub asks the operator to allow
 * the App again at the next sign-in. An App with expiring tokens turned off gives no refresh token, and
 * then only the access token is revoked. The README's "Signing in" says which setting that is.
 */
final readonly class GitHub
{
    private const string WEB = 'https://github.com/login/oauth';

    private const string API = 'https://api.github.com';

    private const string AGENT = 'User-Agent: feedback.tabularr.com';

    private const array API_HEADERS = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2026-03-10', self::AGENT];

    public function __construct(
        private FeedbackConfig $config,
        private HttpTransport $http,
    ) {}

    /** Where the operator allows the sign-in. GitHub sends the browser back to the Inbox itself. */
    public function authorizeUrl(string $state, string $challenge): string
    {
        return self::WEB . '/authorize?' . http_build_query([
            'client_id'             => $this->config->clientId,
            'redirect_uri'          => $this->config->inbox(),
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** The numeric id of the account a code stands for, or why there is none. */
    public function identify(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): int|SignInTrouble
    {
        $given = $this->token($code, $verifier);
        if ($given instanceof SignInTrouble) {
            return $given;
        }
        [$token, $hasRefreshToken] = $given;
        try {
            return $this->account($token);
        } finally {
            if (!$hasRefreshToken || !$this->deleteGrant($token)) {
                $this->revoke($token);
            }
        }
    }

    /**
     * The access token a code is exchanged for, with whether GitHub gave a refresh token beside it.
     *
     * @return array{string, bool}|SignInTrouble
     */
    private function token(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array|SignInTrouble
    {
        $reply = $this->http->send('POST', self::WEB . '/access_token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded', self::AGENT], http_build_query([
            'client_id'     => $this->config->clientId,
            'client_secret' => $this->config->clientSecret,
            'code'          => $code,
            'redirect_uri'  => $this->config->inbox(),
            'code_verifier' => $verifier,
        ]));
        if ($reply === null || $reply->status !== 200) {
            return SignInTrouble::GitHubDown;
        }
        $data  = $reply->object();
        $token = $data['access_token'] ?? null;
        if (is_string($token) && preg_match('/^[A-Za-z0-9_]{1,255}$/D', $token) === 1) {
            return [$token, is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== ''];
        }

        return ($data['error'] ?? null) === 'bad_verification_code' ? SignInTrouble::Expired : SignInTrouble::GitHubRefused;
    }

    private function account(#[SensitiveParameter] string $token): int|SignInTrouble
    {
        $reply = $this->http->send('GET', self::API . '/user', ['Authorization: Bearer ' . $token, ...self::API_HEADERS], '');
        if ($reply === null || $reply->status !== 200) {
            return SignInTrouble::GitHubDown;
        }
        $data = $reply->object();
        $id   = $data['id'] ?? null;

        return is_int($id) && $id > 0 && ($data['type'] ?? null) === 'User' ? $id : SignInTrouble::NotTheOperator;
    }

    /**
     * Deletes the account's grant of the App, which GitHub says ends every token of the App for that
     * account, the refresh token with the access token. False when GitHub did not delete it, and the
     * caller then revokes the access token alone.
     */
    private function deleteGrant(#[SensitiveParameter] string $token): bool
    {
        return $this->sendWithToken('grant', $token);
    }

    /** Ends the token. One that could not be ended ends by itself within eight hours, and nothing holds it. */
    private function revoke(#[SensitiveParameter] string $token): void
    {
        $this->sendWithToken('token', $token);
    }

    /**
     * Sends GitHub's DELETE of the App's `grant` or `token` for this access token, a second time when the
     * first is not answered with 204, and says whether it was.
     */
    private function sendWithToken(string $what, #[SensitiveParameter] string $token): bool
    {
        $headers = ['Authorization: Basic ' . base64_encode($this->config->clientId . ':' . $this->config->clientSecret), 'Content-Type: application/json', ...self::API_HEADERS];
        $body    = json_encode(['access_token' => $token], JSON_THROW_ON_ERROR);
        $status  = null;
        for ($try = 0; $try < 2 && $status !== 204; $try++) {
            $status = $this->http->send('DELETE', self::API . '/applications/' . rawurlencode($this->config->clientId) . '/' . $what, $headers, $body)?->status;
        }

        return $status === 204;
    }
}
