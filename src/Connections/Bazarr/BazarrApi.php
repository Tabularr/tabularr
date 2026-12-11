<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHttp;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRefusal;
use Throwable;

/**
 * Sends one request to Bazarr's API under `/api/`, with the connection's key in the
 * `X-API-KEY` header, which every route of Bazarr 1.5.4 to 1.6 takes (`api/utils.py`,
 * `authenticate`).
 *
 * The key travels only in the header, so no URL this class logs or fails with names it, and a
 * settings answer, which holds the keys of the Sonarr and the Radarr Bazarr follows, is never
 * logged.
 */
final readonly class BazarrApi
{
    public function __construct(
        private HttpClient $http,
        private LoggerInterface $logger,
    ) {}

    /**
     * A GET of an API route, decoded.
     *
     * @param array<string, string|int> $query
     * @return Result<array<mixed>>
     */
    public function get(Connection $connection, string $route, array $query = []): Result
    {
        $url = self::url($connection, $route, $query);
        if ($url === null) {
            return ConnectionHttp::invalidUrl('Bazarr');
        }
        try {
            $response = $this->http->get($url, self::headers($connection), self::options());
        } catch (Throwable $exception) {
            return Result::dependencyFailure($this->unansweredMessage($connection, UrlRedactor::redact($url), UrlRedactor::redactHttpMessage($exception->getMessage(), $url, self::headers($connection))), LogLevel::Warning)->withCategory(self::category());
        }
        if ($response['status'] < 100) {
            return self::unanswered($connection, 'GET', $url, $response);
        }
        if (!$response['ok'] || $response['error'] !== null) {
            return $this->refused($connection, $url, $response['status'], $response['error']);
        }
        $decoded = Json::decodeValue($response['body'], $error);
        if (!is_array($decoded)) {
            return Result::dependencyFailure(sprintf('%s answered %s with something that is not JSON.', LogText::name($connection->name), UrlRedactor::redact($url)), LogLevel::Warning)
                ->withCategory(self::category());
        }

        return Result::successWithArray($decoded, '', LogLevel::Debug);
    }

    /**
     * A POST of form fields to an API route, as Bazarr's own settings page sends them.
     *
     * @param array<string, string> $fields
     * @return Result<null>
     */
    public function postForm(Connection $connection, string $route, #[\SensitiveParameter] array $fields): Result
    {
        return $this->sendForm('POST', $connection, $route, $fields, 'Bazarr saved the settings.');
    }

    /**
     * A request with form fields to an API route, as Bazarr's own pages send their actions, such as
     * a blacklist entry or a sync. A refusal carries Bazarr's own short answer, such as "Subtitles
     * file not found or permission issue.", because it says why.
     *
     * @param 'POST'|'PATCH'|'DELETE' $method
     * @param array<string, string> $fields
     * @param int|null $timeoutSeconds how long to wait for the answer, when a route works inside the request for longer than the usual timeout
     * @return Result<null>
     */
    public function sendForm(string $method, Connection $connection, string $route, #[\SensitiveParameter] array $fields, string $done, ?int $timeoutSeconds = null): Result
    {
        $url = self::url($connection, $route, []);
        if ($url === null) {
            return ConnectionHttp::invalidUrl('Bazarr');
        }
        $headers = [...self::headers($connection), 'Content-Type: application/x-www-form-urlencoded'];
        $options = self::options();
        if ($timeoutSeconds !== null) {
            $options['timeout'] = $timeoutSeconds;
        }
        try {
            $response = $this->http->request($method, $url, $headers, http_build_query($fields, '', '&', PHP_QUERY_RFC3986), $options);
        } catch (Throwable $exception) {
            return Result::dependencyFailure($this->unansweredMessage($connection, UrlRedactor::redact($url), UrlRedactor::redactHttpMessage($exception->getMessage(), $url, self::headers($connection))), LogLevel::Warning)->withCategory(self::category());
        }
        if ($response['status'] < 100) {
            return self::unanswered($connection, $method, $url, $response);
        }
        if (!$response['ok'] || $response['error'] !== null) {
            return $this->refused($connection, $url, $response['status'], $response['error'], $response['body'], $fields);
        }

        return Result::success($done, LogLevel::Debug);
    }

    /**
     * The URL of a route under the connection's address and URL base, or null for a connection
     * with no address.
     *
     * @param array<string, string|int> $query
     */
    public static function url(Connection $connection, string $route, array $query): ?string
    {
        $base = ConnectionHttp::baseUrl($connection->toArray());
        if ($base === '') {
            return null;
        }

        return $base . '/api/' . ltrim($route, '/') . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /** @return list<string> */
    public static function headers(Connection $connection): array
    {
        return ['Accept: application/json', 'X-API-KEY: ' . $connection->apiKey];
    }

    /**
     * The options of every request, which ask the HTTP client to log nothing of a failure,
     * because the Result a request returns is its one line.
     *
     * @return array{connect_timeout: int, timeout: int, log_failure: false}
     */
    private static function options(): array
    {
        return ['connect_timeout' => SettingsRegistry::BAZARR_API_CONNECT_TIMEOUT_SECONDS, 'timeout' => SettingsRegistry::BAZARR_API_TIMEOUT_SECONDS, 'log_failure' => false];
    }

    /**
     * The failure of a request Bazarr did not answer, whose message is the one line
     * {@see ConnectionFailure::lineFor()} words: Bazarr's name, its address, and why, then the
     * request and the transfer library's words, and whose reason is the kind of failure.
     *
     * @param array{status: int, error?: string|null, errno?: int, connected?: bool} $response
     * @return Result<never>
     */
    private static function unanswered(Connection $connection, string $method, string $url, array $response): Result
    {
        $line = ConnectionFailure::lineFor($response, $connection->name !== '' ? $connection->name : 'Bazarr', $method, $url, self::headers($connection));

        return Result::dependencyFailure($line, LogLevel::Warning)
            ->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::NoAnswer)
            ->withCategory(self::category());
    }

    /** Why a request got no answer, from an address and an error with every credential taken out, logged for a developer. */
    private function unansweredMessage(Connection $connection, string $redactedUrl, string $redactedError): string
    {
        $message = sprintf('%s did not answer %s: %s', $connection->name, $redactedUrl, $redactedError);
        $this->logger->debug($message, self::category());

        return $message;
    }

    /**
     * @param array<string, string> $fields the form fields the request carried
     * @return Result<never>
     */
    private function refused(Connection $connection, string $url, int $status, ?string $error, string $body = '', #[\SensitiveParameter] array $fields = []): Result
    {
        $reason = match (true) {
            ConnectionHttp::isAuthRefusal($status) => sprintf('%s refused the API key (HTTP %d).', $connection->name, $status),
            // Bazarr refuses a setting it cannot take with 406 and its validator's words.
            $status === 406 && trim($body) !== '' && strlen($body) < 300 => sprintf('%s refused the settings (HTTP 406): %s', $connection->name, self::withoutCredentials(trim(strip_tags($body)), $connection, $url, $fields)),
            // Bazarr answers an action it cannot take with a short sentence, such as "Subtitles file not found or permission issue.", as a JSON string.
            $status >= 400 && self::answerWords($body) !== '' => sprintf('%s answered %s with HTTP %d: %s', $connection->name, UrlRedactor::redact($url), $status, self::withoutCredentials(self::answerWords($body), $connection, $url, $fields)),
            default => sprintf('%s answered %s with HTTP %d.', $connection->name, UrlRedactor::redact($url), $status),
        };
        // A person reads what Bazarr answered in plain words, and the log keeps the full answer
        // with its address and status as the failure's cause, which the log line appends.
        $full = null;
        if (!ConnectionHttp::isAuthRefusal($status) && $status !== 406 && $status >= 400) {
            $full = Result::dependencyFailure($reason, LogLevel::Warning)->withCategory(self::category());
            $reason = self::plainAnswer($connection->name, self::withoutCredentials(self::answerWords($body), $connection, $url, $fields));
        }
        // An action Bazarr declines with its own sentence is its answer, not a fault, which
        // Ask the Subtitle Manager counts as a warning. A crash answers a page, not a JSON string.
        $declined = !ConnectionHttp::isAuthRefusal($status) && $status >= 400 && self::isOwnSentence($body);

        return match (true) {
            $declined => self::withFull(Result::dependencyFailure($reason, LogLevel::Warning)->withFailureReason(SubtitleManagerRefusal::Declined)->withCategory(self::category()), $full),
            // An error status other than a refused key belongs to this request, so a caller that
            // asks about many subtitles can go on with the next one.
            !ConnectionHttp::isAuthRefusal($status) && $status >= 400 => self::withFull(Result::dependencyFailure($reason, LogLevel::Warning)->withFailureReason(SubtitleManagerRefusal::Errored)->withCategory(self::category()), $full),
            // A refused key refuses every request, so a caller names Bazarr once rather than for each.
            ConnectionHttp::isAuthRefusal($status) => Result::dependencyFailure($reason, LogLevel::Warning)->withFailureReason(ConnectionFailure::CredentialRefused)->withCategory(self::category()),
            default => Result::dependencyFailure($reason, LogLevel::Warning)->withCategory(self::category()),
        };
    }

    /**
     * Bazarr's answer to an action it did not take, as a person reads it: its known sentences in
     * plain words, any other words quoted as Bazarr wrote them, and an answer with no words as an
     * error with no reason.
     */
    private static function plainAnswer(string $name, string $words): string
    {
        return match (true) {
            $words === '' => $name . ' answered with an error and gave no reason.',
            // Bazarr's blacklist and sync answer this when it has no file of the subtitle in its own list, or cannot open it.
            strcasecmp(rtrim($words, '.'), 'Subtitles file not found or permission issue') === 0 => $name . ' answered that it cannot find the subtitle file or is not allowed to change it.',
            default => $name . ' answered "' . $words . '"' . (preg_match('/[.!?]$/', $words) === 1 ? '' : '.'),
        };
    }

    /**
     * @param Result<never> $failure
     * @param Result<never>|null $full
     * @return Result<never>
     */
    private static function withFull(Result $failure, ?Result $full): Result
    {
        return $full === null ? $failure : $failure->withCause($full);
    }

    /** Whether an answer's body is one short JSON string, which is how Bazarr says why it declines an action. */
    private static function isOwnSentence(string $body): bool
    {
        $decoded = Json::decodeValue(trim($body), $error);

        return is_string($decoded) && trim($decoded) !== '' && strlen($decoded) < 300;
    }

    /** Bazarr's short answer to a refused action, without its JSON quotes or markup, or '' when it is long or empty. */
    private static function answerWords(string $body): string
    {
        $words = trim(trim(strip_tags(trim($body))), '"');

        return strlen($words) < 300 ? $words : '';
    }

    /**
     * An answer's words with every credential the request carried taken out, because whatever answers at
     * the connection's address may repeat the request: the key in its header, and a form field that
     * holds a password, a key, or a token, such as the webhook's password.
     *
     * @param array<string, string> $fields
     */
    private static function withoutCredentials(string $words, Connection $connection, string $url, #[\SensitiveParameter] array $fields): string
    {
        $sent = [];
        foreach ($fields as $name => $value) {
            if ($value !== '' && preg_match('/passw|api_?key|token|secret/i', (string) $name) === 1) {
                $sent[] = $value;
            }
        }

        return UrlRedactor::redactText(UrlRedactor::redactHttpMessage($words, $url, self::headers($connection)), ...$sent);
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
