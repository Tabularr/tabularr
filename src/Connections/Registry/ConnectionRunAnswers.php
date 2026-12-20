<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Http\HttpAnswerListener;
use App\Core\Http\HttpClient;

/**
 * Tells the {@see ConnectionRunWatch} of the open run what each answer of Sonarr, Radarr, Lidarr,
 * Plex, Jellyfin, or Emby says about the service: that it answered one request well, or that it
 * answered with an error of its own or with something Tabularr cannot read.
 *
 * It hears every request from the one HTTP client, so a client class that asks a connection in a
 * new way needs nothing for it. An answer about one title or one file says nothing about the
 * service, so a "not found" and any other refusal of a request that names one is passed over. A
 * "not found" to a request that names none, such as the list of all series, means that nothing at
 * the address knows the request, which is a wrong address or a wrong URL base, and counts as an
 * error. A check of whether the service is up is passed over both ways, because a service can
 * answer it while it answers nothing else. No answer and a refused API key are passed over too,
 * because {@see ConnectionRunWatch::failed()} has those.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final readonly class ConnectionRunAnswers implements HttpAnswerListener
{
    /** The requests that ask only whether the service is up, or who it is, by the end of their path. */
    private const string UP_CHECK = '#/(?:system/status|ping|identity|System/Info|System/Info/Public|System/Ping)$#i';

    /** A path part that is an ID of a title or a file, or several IDs. */
    private const string ID = '#^(?:\d+(?:,\d+)*|[0-9a-f]{32}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$#i';

    /** How much of a streamed answer is read to see whether it is JSON. */
    private const int PEEK_BYTES = 1024;

    public function __construct(
        private ConnectionRunWatch $runWatch,
        private ConnectionNameAt $addresses,
    ) {}

    public function heard(string $method, string $url, #[\SensitiveParameter] array $headers, array $response, $sink = null): void
    {
        if ($this->runWatch->notRead() === null || $response['status'] < 100) {
            return;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match(self::UP_CHECK, $path) === 1) {
            return;
        }
        foreach ($this->asked($url, $headers) as $connection) {
            if ($this->runWatch->answeredWell($connection->id)) {
                continue;
            }
            $failure = self::faultOf($method, $url, $response, $sink);
            if ($failure === false) {
                $this->runWatch->answered($connection->id);
            } elseif ($failure !== null) {
                $this->runWatch->answeredWithError($connection->id, $failure);
            }
        }
    }

    /**
     * The connections the request went to: those at its address, and of several there, those whose
     * key it was sent with.
     *
     * @param array<int, string> $headers
     * @return list<Connection>
     */
    private function asked(string $url, #[\SensitiveParameter] array $headers): array
    {
        $at = array_values(array_filter($this->addresses->at($url), static fn(Connection $connection): bool => in_array(ConnectionRole::forType($connection->type), [ConnectionRole::MediaManager, ConnectionRole::MediaServer], true)));
        if (count($at) < 2) {
            return $at;
        }
        $sent = implode("\n", $headers);
        $withKey = array_values(array_filter($at, static fn(Connection $connection): bool => $connection->apiKey !== '' && str_contains($sent, $connection->apiKey)));

        return $withKey === [] ? $at : $withKey;
    }

    /**
     * The error the answer says the service has, false for an answer that is none, or null for one
     * that says nothing of the service.
     *
     * @param HttpResponse $response
     * @param resource|null $sink
     */
    private static function faultOf(string $method, string $url, array $response, $sink): ConnectionFailure|false|null
    {
        $status = $response['status'];
        if ($status >= 200 && $status < 300) {
            return match (true) {
                // It began well and did not arrive whole, which says nothing of what it would have been.
                !$response['ok'], $response['error'] !== null  => null,
                self::isReadable($method, $url, $response, $sink) => false,
                default                                        => ConnectionFailure::Unreadable,
            };
        }
        if ($status === 401 || $status === 403) {
            return null;
        }
        if (ConnectionFailure::refusesTheRequest($response) && ($status !== 404 || self::namesAnItem($url))) {
            return null;
        }

        return ConnectionFailure::ServiceError;
    }

    /**
     * Whether the body is what these services send: JSON, an image, the XML Plex sends where it is
     * not asked for JSON, or nothing for a request that changes or starts something, which a library
     * scan of Plex is although it is a GET.
     *
     * @param HttpResponse $response
     * @param resource|null $sink
     */
    private static function isReadable(string $method, string $url, array $response, $sink): bool
    {
        if ($sink !== null) {
            $at = ftell($sink);
            rewind($sink);
            $start = ltrim((string) fread($sink, self::PEEK_BYTES));
            fseek($sink, $at === false ? 0 : $at);

            return $start !== '' && ($start[0] === '[' || $start[0] === '{');
        }
        if ($response['body'] === '') {
            return $method !== 'GET' || str_ends_with((string) parse_url($url, PHP_URL_PATH), '/refresh');
        }

        return preg_match('#^(?:image/|(?:text|application)/xml)#i', $response['content_type']) === 1 || json_validate($response['body']);
    }

    /** Whether the request is about one title, file, library, or account, or several it names by their IDs. */
    private static function namesAnItem(string $url): bool
    {
        foreach (explode('/', (string) parse_url($url, PHP_URL_PATH)) as $part) {
            if (preg_match(self::ID, rawurldecode($part)) === 1) {
                return true;
            }
        }

        return preg_match('#(?:^|&)[^=&]*(?:ids?|guid|path)=[^&]#i', (string) parse_url($url, PHP_URL_QUERY)) === 1;
    }
}
