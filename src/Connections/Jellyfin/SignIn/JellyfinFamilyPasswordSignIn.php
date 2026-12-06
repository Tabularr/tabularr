<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\SignIn;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\SignIn\ConnectionPasswordSignIn;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Signs in to Jellyfin or Emby with an administrator's username and password.
 *
 * It signs in through `/Users/AuthenticateByName` and keeps that session on the server. Saving
 * the connection creates an API key named after the app with it, through
 * {@see JellyfinFamilyApiKeys} as Quick Connect does, and signs it out. Creating a key takes an
 * administrator, so another account's sign-in signs out and fails at once.
 */
final readonly class JellyfinFamilyPasswordSignIn implements ConnectionPasswordSignIn
{
    public function __construct(
        private ConnectionHttp $http,
        private JellyfinFamilyApiKeys $keys,
    ) {}

    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function signIn(SignInRequest $request, string $username, #[\SensitiveParameter] string $password): Result
    {
        $label = ConnectionTypeCatalog::label($request->type);
        if ($request->baseUrl === '' || trim($username) === '') {
            return self::refusal('Enter the address of the ' . $label . ' server and a username.');
        }

        $body = Json::encodeValue(['Username' => $username, 'Pw' => $password]);
        if ($body === null) {
            return self::refusal('The username or the password could not be sent to ' . $label . '.');
        }
        $sent = $this->http->interactiveSend('POST', $request->baseUrl . '/Users/AuthenticateByName', [...$this->keys->headers($request, ''), 'Content-Type: application/json'], $body, $label);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if (ConnectionHttp::isAuthRefusal($response['status'])) {
            return self::refusal($label . ' did not accept this username and password.');
        }
        $answer = ConnectionHttp::decode($response['body']);
        $session = Cast::toString($answer['AccessToken'] ?? '');
        if (!$response['ok'] || $session === '') {
            return Result::dependencyFailure(sprintf('%s did not sign in and answered HTTP %d.', LogText::name($label), $response['status']), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $user = is_array($answer['User'] ?? null) ? $answer['User'] : [];
        $policy = is_array($user['Policy'] ?? null) ? $user['Policy'] : [];
        if (!Cast::toBool($policy['IsAdministrator'] ?? false)) {
            $this->keys->signOut($request, $session);
            return self::refusal('Creating an API key takes an administrator of ' . $label . '. Sign in with an administrator account, or enter an API key.');
        }

        return Result::successWithString($session, '', LogLevel::Debug);
    }

    public function createKey(SignInRequest $request, #[\SensitiveParameter] string $session): Result
    {
        return $this->keys->createKey($request, $session);
    }

    public function deleteKey(SignInRequest $request, #[\SensitiveParameter] string $session, #[\SensitiveParameter] string $key): Result
    {
        return $this->keys->deleteKey($request, $session, $key);
    }

    public function signOut(SignInRequest $request, #[\SensitiveParameter] string $session): void
    {
        $this->keys->signOut($request, $session);
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
