<?php

declare(strict_types=1);

namespace App\Connections\Plex\WatchHistory;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHttp;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use Throwable;

/**
 * Asks plex.tv who may use a server, with the access of the server owner.
 *
 * plex.tv gives a server's owner each user's own token for that server. The tokens go to the
 * caller and nowhere else: a failure names the address and the status alone.
 */
class PlexAccountClient
{
    private const string USER_URL = 'https://plex.tv/api/v2/user';
    private const string HOME_USERS_URL = 'https://plex.tv/api/v2/home/users';

    private const string SHARED_URL = 'https://plex.tv/api/servers/%s/shared_servers';

    public function __construct(private readonly HttpClient $httpClient) {}

    /**
     * The plex.tv id of the account the token is of. An answer without one is a failure that may be
     * gone when plex.tv is asked again, as no answer is.
     *
     * @return Result<string>
     */
    public function accountId(#[\SensitiveParameter] string $token, string $clientId): Result
    {
        $body = $this->get(self::USER_URL, $token, $clientId);
        if ($body->isFailure()) {
            return $body;
        }

        // An answer that names no account, such as a page a machine on the way sent in plex.tv's
        // place, tells nothing of whose the token is, so it is no answer and may be asked again.
        $id = Cast::toString(ConnectionHttp::decode($body->getValue())['id'] ?? '');
        if ($id === '' || $id === '0') {
            return self::failure('plex.tv answered without the account this connection signs in as.');
        }

        return Result::successWithString($id, '', LogLevel::Debug);
    }

    /**
     * The users of the Plex Home the token is of, its owner among them.
     *
     * @return Result<list<array{id: string, name: string, owner: bool}>>
     */
    public function homeUsers(#[\SensitiveParameter] string $token, string $clientId): Result
    {
        $body = $this->get(self::HOME_USERS_URL, $token, $clientId);
        if ($body->isFailure()) {
            return $body;
        }
        $users = [];
        foreach (Cast::toList(ConnectionHttp::decode($body->getValue())['users'] ?? null) as $user) {
            $user = Cast::toStringKeyedArray($user);
            $id = Cast::toString($user['id'] ?? '');
            if ($id !== '') {
                $users[] = ['id' => $id, 'name' => ConnectionHttp::reportedName($user['title'] ?? ''), 'owner' => Cast::toBool($user['admin'] ?? false)];
            }
        }

        return Result::successWithArray($users, '', LogLevel::Debug);
    }

    /**
     * Everyone the server is shared with, each with their own token for it. plex.tv answers this
     * list as XML whatever it is asked for, with every fact in an attribute.
     *
     * @return Result<list<array{id: string, name: string, token: string}>>
     */
    public function sharedUsers(#[\SensitiveParameter] string $token, string $clientId, string $machineIdentifier): Result
    {
        $body = $this->get(sprintf(self::SHARED_URL, rawurlencode($machineIdentifier)), $token, $clientId);
        if ($body->isFailure()) {
            return $body;
        }
        if (!str_contains($body->getValue(), '<MediaContainer')) {
            return self::failure('plex.tv answered a list of shared users that does not read.');
        }
        preg_match_all('/<SharedServer\s([^>]*)>/', $body->getValue(), $rows);
        $users = [];
        foreach ($rows[1] as $attributes) {
            preg_match_all('/(\w+)="([^"]*)"/', $attributes, $pairs, PREG_SET_ORDER);
            $row = array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8'), array_column($pairs, 2, 1));
            $id = $row['userID'] ?? '';
            if ($id !== '') {
                $users[] = ['id' => $id, 'name' => ConnectionHttp::reportedName($row['username'] ?? ''), 'token' => $row['accessToken'] ?? ''];
            }
        }

        return Result::successWithArray($users, '', LogLevel::Debug);
    }

    /** @return Result<string> */
    private function get(string $url, #[\SensitiveParameter] string $token, string $clientId): Result
    {
        try {
            $response = $this->httpClient->get($url, [
                'Accept: application/json',
                'X-Plex-Token: ' . $token,
                'X-Plex-Product: ' . AppVersion::NAME,
                'X-Plex-Version: ' . AppVersion::VERSION,
                'X-Plex-Client-Identifier: ' . $clientId,
            ], [
                'connect_timeout' => SettingsRegistry::PLEX_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::PLEX_API_FETCH_TIMEOUT_SECONDS,
                // A failed answer's Result is its one line, so the HTTP client writes none.
                'log_failure'     => false,
            ]);
        } catch (Throwable $e) {
            return Result::dependencyFailure(
                'plex.tv could not be asked who uses this server: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, ['X-Plex-Token: ' . $token]),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($response['status'] === 401 || $response['status'] === 403) {
            // Asking again changes nothing, where the other failures may be gone by then.
            return Result::invalidArgumentFailure('plex.tv lists a server\'s users to its owner alone, and this connection\'s token is not that account\'s.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            // The one line names plex.tv, its address, and why, and is a dependency failure as
            // every other failure here is, which the caller may ask again.
            return ConnectionFailure::resultFor($response, 'plex.tv', 'GET', $url, ['X-Plex-Token: ' . $token], LogCategory::forClass(self::class), 'token')
                ?? self::failure(sprintf('plex.tv did not list the users of this server and answered HTTP %d.', $response['status']));
        }

        return Result::successWithString($response['body'], '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
