<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

use PresetSite\Accounts\SignInTrouble;
use PresetSite\Host\HostConfig;
use PresetSite\Host\SiteLog;
use SensitiveParameter;

/**
 * Asks GitHub who a person is, with the GitHub App's web flow and PKCE.
 *
 * The token GitHub gives is used for one question and then ended, whatever the answer was. It is in
 * no file, no row, and no log. A GitHub App whose user tokens expire, which is GitHub's default for a
 * new App, also gives a refresh token that revoking the access token leaves counting for six months, so
 * the sign-in then deletes the account's grant of the App, which ends both. GitHub asks the person to
 * allow the App again at their next sign-in. An App with expiring tokens turned off gives no refresh
 * token, and then only the access token is revoked.
 */
final readonly class GitHub
{
    private const string WEB = 'https://github.com/login/oauth';

    private const string API = 'https://api.github.com';

    private const array API_HEADERS = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2026-03-10', self::AGENT];

    private const string AGENT = 'User-Agent: presets.tabularr.com';

    /**
     * How long after a sign-in GitHub's message that the person took back their permission is read as
     * the message about the sign-in's own deletion of the grant, so it ends no session that began then.
     */
    public const int OWN_GRANT_SECONDS = 120;

    /** The path GitHub sends a person back to, which the App names as its callback. */
    public const string CALLBACK = '/sign-in/callback';

    public function __construct(
        private HostConfig $config,
        private HttpTransport $http,
        private SiteLog $log,
    ) {}

    /** Where a person allows the sign-in. */
    public function authorizeUrl(string $state, string $challenge): string
    {
        return self::WEB . '/authorize?' . http_build_query([
            'client_id'             => $this->config->clientId,
            'redirect_uri'          => $this->config->url . self::CALLBACK,
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The person a code stands for, or why there is none.
     *
     * @phpstan-impure
     */
    public function identify(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): GitHubUser|SignInTrouble
    {
        $token = $this->token($code, $verifier);
        if ($token instanceof SignInTrouble) {
            return $token;
        }
        try {
            return $this->user($token->text);
        } finally {
            if (!$token->hasRefreshToken || !$this->deleteGrant($token->text)) {
                $this->revoke($token->text);
            }
        }
    }

    private function token(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): UserToken|SignInTrouble
    {
        $reply = $this->http->send('POST', self::WEB . '/access_token', ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded', self::AGENT], http_build_query([
            'client_id'     => $this->config->clientId,
            'client_secret' => $this->config->clientSecret,
            'code'          => $code,
            'redirect_uri'  => $this->config->url . self::CALLBACK,
            'code_verifier' => $verifier,
        ]));
        if ($reply === null || $reply->status !== 200) {
            return $this->down('the code', $reply);
        }
        $data  = $reply->object();
        $token = $data['access_token'] ?? null;
        if (is_string($token) && preg_match('/^[A-Za-z0-9_]{1,255}$/D', $token) === 1) {
            return new UserToken($token, is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '');
        }
        $error = $data['error'] ?? null;
        if ($error === 'bad_verification_code') {
            return SignInTrouble::Expired;
        }
        if ($error === 'unverified_user_email') {
            return SignInTrouble::NoEmail;
        }
        // Only a name GitHub documents is written down, so the log holds no text from outside.
        $this->log->write('GitHub refused the code' . (in_array($error, ['incorrect_client_credentials', 'redirect_uri_mismatch'], true) ? ": {$error}." : '.'));

        return SignInTrouble::GitHubRefused;
    }

    private function user(#[SensitiveParameter] string $token): GitHubUser|SignInTrouble
    {
        $reply = $this->http->send('GET', self::API . '/user', ['Authorization: Bearer ' . $token, ...self::API_HEADERS], '');
        if ($reply === null || $reply->status !== 200) {
            return $this->down('who the person is', $reply);
        }

        return GitHubUser::fromArray($reply->object()) ?? SignInTrouble::NotAPerson;
    }

    /**
     * Deletes the account's grant of the App, which GitHub says ends every token of the App for that
     * account, the refresh token with the access token. False when GitHub did not delete it, and the
     * caller then revokes the access token alone.
     */
    private function deleteGrant(#[SensitiveParameter] string $token): bool
    {
        $status = $this->sendWithToken('grant', $token);
        if ($status !== 204) {
            $this->log->write('GitHub did not delete the grant of a sign-in: ' . ($status ?? 'no answer') . '.');
        }

        return $status === 204;
    }

    /** Ends the token. One that could not be ended ends by itself within eight hours, and nothing holds it. */
    private function revoke(#[SensitiveParameter] string $token): void
    {
        $status = $this->sendWithToken('token', $token);
        if ($status !== 204) {
            $this->log->write('GitHub did not revoke a token: ' . ($status ?? 'no answer') . '.');
        }
    }

    /**
     * Sends GitHub's DELETE of the App's `grant` or `token` for this access token, a second time when the
     * first is not answered with 204, and gives the last status, or null when GitHub did not answer.
     */
    private function sendWithToken(string $what, #[SensitiveParameter] string $token): ?int
    {
        $headers = ['Authorization: Basic ' . base64_encode($this->config->clientId . ':' . $this->config->clientSecret), 'Content-Type: application/json', ...self::API_HEADERS];
        $body    = json_encode(['access_token' => $token], JSON_THROW_ON_ERROR);
        $status  = null;
        for ($try = 0; $try < 2 && $status !== 204; $try++) {
            $status = $this->http->send('DELETE', self::API . '/applications/' . rawurlencode($this->config->clientId) . '/' . $what, $headers, $body)?->status;
        }

        return $status;
    }

    private function down(string $what, ?HttpReply $reply): SignInTrouble
    {
        $this->log->write("GitHub did not answer about {$what}: " . ($reply === null ? 'no answer' : $reply->status) . '.');

        return SignInTrouble::GitHubDown;
    }
}
