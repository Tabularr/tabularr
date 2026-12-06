<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\SignIn;

use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Turns a Jellyfin or Emby administrator's session into an API key named after the app, deletes
 * that key again, and signs the session out.
 *
 * Quick Connect and the password sign-in both end here, when the connection is saved. The key,
 * not the session, is what a connection stores, because a key lasts until someone deletes it
 * under API Keys. The headers name the app as a client, and Emby also reads them under
 * `X-Emby-Authorization`.
 */
final readonly class JellyfinFamilyApiKeys
{
    public function __construct(
        private ConnectionHttp $http,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * Creates an API key named after the app, and reads it back as the one key the list did not
     * hold before.
     *
     * A create that got no answer may have made the key, so the list is read either way. A list
     * that cannot be read after the create is asked once more, because a key nobody can name
     * stays on the server.
     *
     * @return Result<string>
     */
    public function createKey(SignInRequest $request, #[\SensitiveParameter] string $session): Result
    {
        $label = ConnectionTypeCatalog::label($request->type);
        $headers = $this->headers($request, $session);
        $before = $this->keys($request, $headers);
        if ($before->isFailure()) {
            return $before;
        }
        $created = $this->http->interactiveSend('POST', $request->baseUrl . '/Auth/Keys?app=' . rawurlencode($request->product), $headers, '', $label);
        if ($created->isSuccess() && !$created->getValue()['ok']) {
            return self::failure(sprintf('%s did not create an API key and answered HTTP %d.', $label, $created->getValue()['status']));
        }
        $after = $this->keys($request, $headers);
        if ($after->isFailure()) {
            $after = $this->keys($request, $headers);
        }
        if ($after->isFailure()) {
            return self::leftBehind($label, $request, $created->isSuccess())->withCause($after);
        }

        $newest = '';
        $key = '';
        foreach ($after->getValue() as $token => $item) {
            if (isset($before->getValue()[$token]) || $item['app'] !== $request->product) {
                continue;
            }
            if ($key === '' || strcmp($item['created'], $newest) > 0) {
                $newest = $item['created'];
                $key = (string) $token;
            }
        }
        if ($key === '' && $created->isFailure()) {
            return $created;
        }
        if ($key === '') {
            return self::leftBehind($label, $request, true);
        }
        $this->logger->info('A sign-in created an API key in ' . LogText::name($label) . ' for the saved connection.', LogCategory::forClass(self::class));

        return Result::successWithString($key, '', LogLevel::Debug);
    }

    /**
     * Deletes a key that {@see createKey()} made, which is the key of a save that was refused, or
     * the key a connection held before a new sign-in replaced it. The caller says what the
     * person does when the server keeps the key, because only it knows which of the two it is.
     *
     * @return Result<bool>
     */
    public function deleteKey(SignInRequest $request, #[\SensitiveParameter] string $session, #[\SensitiveParameter] string $key): Result
    {
        $label = ConnectionTypeCatalog::label($request->type);
        $sent = $this->http->interactiveSend('DELETE', $request->baseUrl . '/Auth/Keys/' . rawurlencode($key), $this->headers($request, $session), null, $label);
        if ($sent->isFailure()) {
            return $sent;
        }
        if (!$sent->getValue()['ok']) {
            return self::failure(sprintf('%s did not delete an API key that %s created, and answered HTTP %d.', $label, $request->product, $sent->getValue()['status']));
        }

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    /**
     * Ends the session, which the server otherwise lists under Devices.
     *
     * Jellyfin drops the device with the session. Emby keeps a device after its session signs
     * out, so there the session deletes its own device by the client id, which ends it too. Emby
     * lets only an administrator do that, so another account's session is signed out and its
     * device stays. A server that no longer accepts the session has nothing to end.
     */
    public function signOut(SignInRequest $request, #[\SensitiveParameter] string $session): void
    {
        $label = ConnectionTypeCatalog::label($request->type);
        $headers = $this->headers($request, $session);
        $logout = fn(): Result => $this->http->interactiveSend('POST', $request->baseUrl . '/Sessions/Logout', $headers, '', $label);
        $sent = $request->type === 'emby'
            ? $this->http->interactiveSend('DELETE', $request->baseUrl . '/Devices?Id=' . rawurlencode($request->clientId), $headers, null, $label)
            : $logout();
        if ($request->type === 'emby' && $sent->isSuccess() && $sent->getValue()['status'] === 403) {
            $sent = $logout();
        }
        $sent->log($this->resultHandler, __METHOD__);
        if ($sent->isSuccess() && ($sent->getValue()['ok'] || $sent->getValue()['status'] === 401)) {
            return;
        }
        $this->logger->warning('The sign-in session was not signed out of ' . LogText::name($label) . ', which lists it under Devices.', LogCategory::forClass(self::class));
    }

    /** @return list<string> the headers that name the app to the server, with the session token once there is one */
    public function headers(SignInRequest $request, #[\SensitiveParameter] string $session): array
    {
        $client = JellyfinFamilyAuth::clientHeader($request->product, $request->clientId, $request->version, $session);
        $headers = ['Accept: application/json', $client];
        if ($request->type === 'emby') {
            $headers[] = 'X-Emby-' . $client;
        }

        return $headers;
    }

    /**
     * The server's API keys, each keyed by its token with its app name and creation time.
     *
     * @param list<string> $headers
     * @return Result<array<string, array{app: string, created: string}>>
     */
    private function keys(SignInRequest $request, array $headers): Result
    {
        $label = ConnectionTypeCatalog::label($request->type);
        $listed = $this->http->interactiveSend('GET', $request->baseUrl . '/Auth/Keys', $headers, null, $label);
        if ($listed->isFailure()) {
            return $listed;
        }
        if (!$listed->getValue()['ok']) {
            return self::failure(sprintf('%s did not list its API keys and answered HTTP %d.', $label, $listed->getValue()['status']));
        }
        $items = ConnectionHttp::decode($listed->getValue()['body'])['Items'] ?? [];
        $keys = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $token = is_array($item) ? Cast::toString($item['AccessToken'] ?? '') : '';
            if ($token !== '' && is_array($item)) {
                $keys[$token] = ['app' => Cast::toString($item['AppName'] ?? ''), 'created' => Cast::toString($item['DateCreated'] ?? '')];
            }
        }

        return Result::successWithArray($keys, '', LogLevel::Debug);
    }

    /** @return Result<never> the failure of a save whose key exists, or may exist, and could not be read back to delete it */
    private static function leftBehind(string $label, SignInRequest $request, bool $created): Result
    {
        $what = $created ? 'created an API key that' : 'may have created an API key, which';

        return self::failure(sprintf('%s %s could not be read back. Delete the newest %s key under %s\'s API Keys, then try again.', $label, $what, $request->product, $label));
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
