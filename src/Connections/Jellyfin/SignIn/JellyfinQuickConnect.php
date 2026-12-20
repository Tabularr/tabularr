<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\SignIn;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInKeyAtSave;
use App\Connections\Registry\SignIn\SignInOutcome;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;

/**
 * Gets a Jellyfin API key through Quick Connect, so nobody copies one.
 *
 * Start asks the server for a Quick Connect code, which the user approves in Jellyfin. Finish
 * signs in with the approval and keeps that session on the server. Saving the connection
 * creates an API key named after the app with the session and signs it out. The key, not the
 * session, is what the connection stores, because a key lasts until someone deletes it under
 * Dashboard → API Keys. Creating a key takes an administrator, so an approval from another
 * account signs out and fails at once. {@see JellyfinFamilyApiKeys} makes the key requests.
 *
 * Jellyfin opens the session, and lists its device, as the code is approved, so abandoning a
 * code signs in with it to reach that session and signs it out.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final readonly class JellyfinQuickConnect implements SignInKeyAtSave
{
    private const string LABEL = 'Jellyfin';

    public function __construct(
        private ConnectionHttp $http,
        private JellyfinFamilyApiKeys $keys,
    ) {}

    public function types(): array
    {
        return ['jellyfin'];
    }

    public function buttonLabel(): string
    {
        return 'Use Quick Connect';
    }

    public function returnsHere(): bool
    {
        return false;
    }

    public function approvalSite(): string
    {
        return '';
    }

    public function needsAddress(): bool
    {
        return true;
    }

    public function start(SignInRequest $request): Result
    {
        if ($request->baseUrl === '') {
            return self::refusal('Enter the address and port of the Jellyfin server first.');
        }

        $sent = $this->http->interactiveSend('POST', $request->baseUrl . '/QuickConnect/Initiate', $this->keys->headers($request, ''), '', self::LABEL);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if (ConnectionHttp::isAuthRefusal($response['status'])) {
            return self::refusal('Quick Connect is off on this Jellyfin server. Turn it on under Dashboard → General, or enter an API key.');
        }
        $answer = ConnectionHttp::decode($response['body']);
        $secret = Cast::toString($answer['Secret'] ?? '');
        $code = Cast::toString($answer['Code'] ?? '');
        if (!$response['ok'] || $secret === '' || preg_match('/\A[A-Za-z0-9]{4,16}\z/', $code) !== 1) {
            return self::failure(sprintf('Jellyfin did not start Quick Connect and answered HTTP %d.', $response['status']));
        }

        $web = rtrim($request->webUrl !== '' ? $request->webUrl : $request->baseUrl, '/');

        return Result::successWithObject(
            new SignInChallenge($code, $web . '/web/#/quickconnect', ['secret' => $secret], 600),
            '',
            LogLevel::Debug,
        );
    }

    public function finish(SignInRequest $request, #[\SensitiveParameter] array $state): Result
    {
        $secret = $state['secret'] ?? '';
        if ($secret === '' || $request->baseUrl === '') {
            return self::refusal('This Quick Connect has no code. Start it again.');
        }

        $sent = $this->http->interactiveSend('GET', $request->baseUrl . '/QuickConnect/Connect?secret=' . rawurlencode($secret), $this->keys->headers($request, ''), null, self::LABEL);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if ($response['status'] === 404) {
            return self::refusal(NameMark::fromStars('The Quick Connect code expired. *Use Quick Connect* again.'));
        }
        if (!Cast::toBool(ConnectionHttp::decode($response['body'])['Authenticated'] ?? false)) {
            return Result::successWithObject(
                SignInOutcome::pending('Jellyfin has not approved the code yet. Enter it under Quick Connect in Jellyfin, then select Continue.'),
                '',
                LogLevel::Debug,
            );
        }

        $session = $this->signIn($request, $secret);
        if ($session->isFailure()) {
            return $session;
        }
        [$sessionToken, $isAdministrator] = $session->getValue();
        if (!$isAdministrator) {
            $this->signOut($request, $sessionToken);
            return self::refusal('Creating an API key takes a Jellyfin administrator. Approve the code with an administrator account, or enter an API key.');
        }

        $parts = parse_url($request->baseUrl);
        $address = new SignInAddress(
            Cast::toString($parts['host'] ?? ''),
            Cast::toInt($parts['port'] ?? 0),
            strtolower(Cast::toString($parts['scheme'] ?? '')) === 'https',
            true,
        );

        return Result::successWithObject(SignInOutcome::finished([new SignInServer('', true, [$address], $sessionToken)]), '', LogLevel::Debug);
    }

    public function abandon(SignInRequest $request, #[\SensitiveParameter] array $state): Result
    {
        $secret = $state['secret'] ?? '';
        if ($secret === '' || $request->baseUrl === '') {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $sent = $this->exchange($request, $secret);
        if ($sent->isFailure()) {
            return $sent;
        }
        // Jellyfin refuses a code nobody approved, which has no session.
        $token = Cast::toString(ConnectionHttp::decode($sent->getValue()['body'])['AccessToken'] ?? '');
        if (!$sent->getValue()['ok'] || $token === '') {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $this->signOut($request, $token);

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    /**
     * The session token the approved code signs in with, and whether its user is an administrator.
     *
     * @return Result<array{string, bool}>
     */
    private function signIn(SignInRequest $request, #[\SensitiveParameter] string $secret): Result
    {
        $sent = $this->exchange($request, $secret);
        if ($sent->isFailure()) {
            return $sent;
        }
        $answer = ConnectionHttp::decode($sent->getValue()['body']);
        $token = Cast::toString($answer['AccessToken'] ?? '');
        if (!$sent->getValue()['ok'] || $token === '') {
            return self::failure(sprintf('Jellyfin did not sign in with the approved code and answered HTTP %d.', $sent->getValue()['status']));
        }
        $user = is_array($answer['User'] ?? null) ? $answer['User'] : [];
        $policy = is_array($user['Policy'] ?? null) ? $user['Policy'] : [];

        return Result::successWithArray([$token, Cast::toBool($policy['IsAdministrator'] ?? false)], '', LogLevel::Debug);
    }

    /** @return Result<HttpResponse> Jellyfin's answer to a sign-in with the code's secret */
    private function exchange(SignInRequest $request, #[\SensitiveParameter] string $secret): Result
    {
        $body = Json::encodeValue(['Secret' => $secret]);
        if ($body === null) {
            return self::failure('The Quick Connect code could not be sent to Jellyfin.');
        }

        return $this->http->interactiveSend('POST', $request->baseUrl . '/Users/AuthenticateWithQuickConnect', [...$this->keys->headers($request, ''), 'Content-Type: application/json'], $body, self::LABEL);
    }

    public function createKey(SignInRequest $request, #[\SensitiveParameter] string $session): Result
    {
        return $this->keys->createKey($request, $session);
    }

    public function deleteKey(SignInRequest $request, #[\SensitiveParameter] string $session, #[\SensitiveParameter] string $key): Result
    {
        return $this->keys->deleteKey($request, $session, $key);
    }

    /** Ends the Quick Connect session, which Jellyfin otherwise lists under Dashboard → Devices. */
    public function signOut(SignInRequest $request, #[\SensitiveParameter] string $session): void
    {
        $this->keys->signOut($request, $session);
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
