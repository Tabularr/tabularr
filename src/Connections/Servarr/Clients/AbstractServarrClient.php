<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use JsonException;
use WeakMap;

/**
 * The shared base for the Servarr HTTP clients. It performs the authenticated GET and the
 * JSON decode, and owns the HTTP and JSON error logging.
 */
abstract class AbstractServarrClient
{
    public function __construct(
        protected readonly LoggerInterface           $logger,
        protected readonly HttpClient                $httpClient,
        protected readonly ServarrFetchFailureTracker $fetchFailures,
    ) {}

    /**
     * The contexts whose app answered `/system/status` as itself. A context lives as long as the
     * run that made it, so a 404 is believed only after the same app answered in that run.
     *
     * @var WeakMap<ServarrContext, true>|null
     */
    private ?WeakMap $answered = null;

    /**
     * An authenticated GET returning the decoded JSON array, or null on a transport, HTTP,
     * JSON or shape failure. It logs the failure once and records it on the shared
     * {@see ServarrFetchFailureTracker}, so a caller tells a server that answered with
     * nothing from a server that did not answer. Callers flatten this null to an empty
     * array, which is otherwise a legitimate result.
     *
     * @param LogLevel $transportFailureLevel the level of a transport or HTTP failure, lower
     *        for a caller that retries the read itself
     * @param int $timeoutSeconds How long the whole read may take. A read of one title or one
     *        setting keeps {@see SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS}, and a lookup the
     *        manager forwards to its metadata service passes the limit of any request.
     * @return array<mixed>|null
     */
    protected function getJsonArray(
        ServarrContext $context,
        string         $url,
        string         $errorContext,
        LogLevel       $transportFailureLevel = LogLevel::Error,
        int            $timeoutSeconds = SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS,
    ): ?array {
        return $this->getJson($context, $url, $errorContext, $transportFailureLevel, false, $timeoutSeconds);
    }

    /**
     * {@see getJsonArray()} for an endpoint that answers a list. A JSON object is a failure like
     * a failed request, because a proxy or an error page answers 200 with one, and an empty list
     * read from it would delete what the list holds.
     *
     * @return list<mixed>|null
     */
    protected function getJsonList(
        ServarrContext $context,
        string         $url,
        string         $errorContext,
        LogLevel       $transportFailureLevel = LogLevel::Error,
        int            $timeoutSeconds = SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS,
    ): ?array {
        $list = $this->getJson($context, $url, $errorContext, $transportFailureLevel, true, $timeoutSeconds);

        return $list === null ? null : array_values($list);
    }

    /** @return array<mixed>|null */
    private function getJson(ServarrContext $context, string $url, string $errorContext, LogLevel $transportFailureLevel, bool $list, int $timeoutSeconds): ?array
    {
        $json = $this->fetchJson($context, $url, $errorContext, $transportFailureLevel, $list, $timeoutSeconds);

        return $json instanceof ConnectionFailure ? null : $json;
    }

    /**
     * {@see getJsonList()} for a caller that tells a person why the read failed: the decoded list,
     * or the kind of failure, which the caller carries as its failure Result's reason.
     *
     * @return list<mixed>|ConnectionFailure
     */
    protected function fetchJsonList(ServarrContext $context, string $url, string $errorContext, LogLevel $transportFailureLevel = LogLevel::Error): array|ConnectionFailure
    {
        $json = $this->fetchJson($context, $url, $errorContext, $transportFailureLevel, true, SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS);

        return $json instanceof ConnectionFailure ? $json : array_values($json);
    }

    /**
     * The decoded answer of an authenticated GET, or the kind of failure, logged and
     * failure-tracked as {@see getJsonArray()} describes. An answer that is not JSON, or not the
     * shape asked for, is {@see ConnectionFailure::Unreadable}.
     *
     * @return array<mixed>|ConnectionFailure
     */
    private function fetchJson(ServarrContext $context, string $url, string $errorContext, LogLevel $transportFailureLevel, bool $list, int $timeoutSeconds): array|ConnectionFailure
    {
        $body = $this->fetchRawJsonBody($context, $url, $errorContext, $transportFailureLevel, $timeoutSeconds);
        if ($body instanceof ConnectionFailure) {
            return $body;
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logger->error(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), $e->getMessage()), $this->clientCategory());
            $this->fetchFailures->recordFailure();

            return ConnectionFailure::Unreadable;
        }

        $listed = !$list || self::isJsonList($body);
        unset($body);

        if (!is_array($decoded)) {
            return $this->unreadable($context, $url, 'the answer was not a JSON array');
        }
        if (!$listed) {
            return $this->unreadable($context, $url, 'the answer was not a JSON list');
        }

        return $decoded;
    }

    /**
     * Logs the one line for a request the manager did not answer, or answered with a failure,
     * and counts it as a failed fetch, so the Events page shows one row for it. The line is
     * {@see ConnectionFailure::requestLine()}, which keeps the method, the address, and the
     * transfer library's words, so the request asks the HTTP client to log nothing of its own.
     *
     * @param array{status: int, ok?: bool, error?: string|null, errno?: int, connected?: bool} $response
     */
    protected function requestFailed(ServarrContext $context, LogLevel $level, string $method, string $url, array $response): ConnectionFailure
    {
        $failure = ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable;
        $detail = UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, ['X-Api-Key: ' . $context->getApiKey()]);
        $this->logger->log($level, $failure->requestLine($this->labelOf($context), $method, UrlRedactor::redact($url), $detail), $this->clientCategory());
        $this->fetchFailures->recordFailure();

        return $failure;
    }

    /**
     * The kind of a failed request and the one line {@see ConnectionFailure::requestLine()}
     * words for it, for a client that returns that line as its failure Result's message, which
     * its caller logs, rather than logging it here. `$detail` replaces the transfer library's
     * or the status's words, such as the first line of a refusal's body, and is redacted already.
     *
     * @param array{status: int, ok?: bool, error?: string|null, errno?: int, connected?: bool} $response
     * @return array{ConnectionFailure, string}
     */
    protected function failedRequest(ServarrContext $context, string $method, string $url, array $response, ?string $detail = null): array
    {
        $failure = ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable;
        $detail ??= UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, ['X-Api-Key: ' . $context->getApiKey()]);

        return [$failure, $failure->requestLine($this->labelOf($context), $method, UrlRedactor::redact($url), $detail)];
    }

    /**
     * {@see requestFailed()} for an answer that arrived and could not be read, such as one that
     * is not JSON or not the shape asked for.
     */
    protected function unreadable(ServarrContext $context, string $url, string $why, string $method = 'GET'): ConnectionFailure
    {
        $this->logger->error(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), $method, UrlRedactor::redact($url), $why), $this->clientCategory());
        $this->fetchFailures->recordFailure();

        return ConnectionFailure::Unreadable;
    }

    /** The name a person knows the manager by, which is the connection's name, or the type's label when it has none. */
    protected function labelOf(ServarrContext $context): string
    {
        return $context->getConnectionName() !== '' ? $context->getConnectionName() : ConnectionTypeCatalog::label($context->getType());
    }

    /**
     * {@see getJsonArray()} for many URLs at once, with several transfers in flight.
     *
     * It applies the single call's decode and shape check per index. The returned array
     * carries the caller's keys, one entry per URL, and a failed index is `null` rather than
     * an absent key. That is the point of the method: the sequential pattern brackets a
     * title's fetches with the global {@see ServarrFetchFailureTracker} counter, which cannot
     * say which of N titles failed. A batch that reported only that some failed would force
     * the caller to withhold freshness stamps for the whole batch or for none, and stamping a
     * title whose fetch failed is the permanent silent gap that tracker exists to prevent.
     *
     * `$lists` holds every answer to a JSON list, as {@see getJsonList()} does.
     *
     * `$trackFailures` is for a speculative caller. A prefetch that fills a cache is an
     * optimization whose failure the per-item fetch that follows absorbs, so counting it
     * would withhold a stamp for a title whose data arrived, and the authoritative fetch does
     * the counting. A caller with no fallback leaves it on.
     *
     * @param array<int, string> $urls
     * @return array<int, array<mixed>|null> The keys of `$urls`, where null means that fetch failed.
     */
    protected function getJsonArrayBatch(
        ServarrContext $context,
        array          $urls,
        string         $errorContext,
        bool           $trackFailures = true,
        bool           $lists = false,
    ): array {
        if ($urls === []) {
            return [];
        }

        $responses = $this->httpClient->getConcurrent($urls, ['X-Api-Key: ' . $context->getApiKey()], self::readOptions());

        /** @var array<int, array<mixed>|null> $decoded */
        $decoded = [];
        foreach ($urls as $index => $url) {
            $response = $responses[$index] ?? null;
            $decoded[$index] = $response === null
                ? $this->recordBatchFailure(ConnectionFailure::NoAnswer->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), 'no response'), $trackFailures)
                : $this->decodeBatchResponse($response, $trackFailures, $context, $url, $lists);
        }

        return $decoded;
    }

    /**
     * One entry of a {@see getJsonArrayBatch()} response, decoded under the rules
     * {@see getJsonArray()} applies. A transport or HTTP failure, malformed JSON and a
     * non-array body are one thing to the caller, which is null, and each logs the one line
     * {@see ConnectionFailure::requestLine()} words.
     *
     * @param array{ok: bool, status: int, body: string, error: ?string, content_type: string, headers?: array<string, string>, errno?: int, connected?: bool} $response
     * @return array<mixed>|null
     */
    private function decodeBatchResponse(array $response, bool $trackFailures, ServarrContext $context, string $url, bool $lists): ?array
    {
        if (!$response['ok']) {
            $failure = ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable;

            return $this->recordBatchFailure(
                $failure->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, ['X-Api-Key: ' . $context->getApiKey()])),
                $trackFailures,
            );
        }

        try {
            $body = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            // Logged here rather than through the shared helper, because an exception handed
            // to a callee reads as swallowed and the catch site is where a reader looks for
            // it.
            $this->logger->error(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), $e->getMessage()), $this->clientCategory());
            if ($trackFailures) {
                $this->fetchFailures->recordFailure();
            }

            return null;
        }

        if (!is_array($body)) {
            return $this->recordBatchFailure(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), 'the answer was not a JSON array'), $trackFailures);
        }
        if ($lists && !self::isJsonList($response['body'])) {
            return $this->recordBatchFailure(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), 'the answer was not a JSON list'), $trackFailures);
        }

        return $body;
    }

    /** Always null, which is the shape a failed batch index takes, logged and optionally counted on the way. */
    private function recordBatchFailure(string $line, bool $trackFailures): null
    {
        $this->logger->error($line, $this->clientCategory());
        if ($trackFailures) {
            $this->fetchFailures->recordFailure();
        }

        return null;
    }

    /**
     * The options of a read of one title or one setting, whose answer is whole in memory and
     * comes within {@see SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS}, so a manager that
     * accepts the connection and never answers costs a task that long for each title and not
     * the limit of any request. The HTTP client logs nothing of a failed read, because the
     * client that sent it logs the one line {@see requestFailed()} words.
     *
     * @return array{max_bytes: int, timeout: int, log_failure: false}
     */
    protected static function readOptions(int $timeoutSeconds = SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS): array
    {
        return ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => $timeoutSeconds, 'log_failure' => false];
    }

    /**
     * The transport half of {@see getJsonArray()}: an authenticated GET returning the raw
     * response body, or null on a transport or HTTP failure, logged and failure-tracked.
     */
    protected function getRawJsonBody(
        ServarrContext $context,
        string         $url,
        string         $errorContext,
        LogLevel       $transportFailureLevel = LogLevel::Error,
        int            $timeoutSeconds = SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS,
    ): ?string {
        $body = $this->fetchRawJsonBody($context, $url, $errorContext, $transportFailureLevel, $timeoutSeconds);

        return $body instanceof ConnectionFailure ? null : $body;
    }

    /**
     * {@see getRawJsonBody()} for a caller that tells a person why the read failed: the body, or
     * the kind of failure {@see ConnectionFailure::fromResponse()} reads from the response.
     */
    protected function fetchRawJsonBody(
        ServarrContext $context,
        string         $url,
        string         $errorContext,
        LogLevel       $transportFailureLevel = LogLevel::Error,
        int            $timeoutSeconds = SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS,
    ): string|ConnectionFailure {
        $response = $this->httpClient->get($url, ['X-Api-Key: ' . $context->getApiKey()], self::readOptions($timeoutSeconds));

        if (!$response['ok']) {
            return $this->requestFailed($context, $transportFailureLevel, 'GET', $url, $response);
        }

        return $response['body'];
    }

    /**
     * The streaming variant, for a caller that decodes incrementally. It is an authenticated
     * GET whose body lands in a rewound `php://temp` stream rather than a PHP string, or null
     * on a transport or HTTP failure, logged and failure-tracked.
     *
     * {@see ServarrBulkClient} and {@see ServarrHistoryClient} are the callers that need it. A
     * catalog response is library-sized, 165.9 MB from a production Radarr, and a history has
     * a record for every file a manager imported since the moment asked for, so a body that
     * large in the heap is half the ingest peak on its own; see
     * {@see \App\Config\SettingsRegistry::SERVARR_BULK_BODY_SPILL_BYTES}. Everything else
     * stays on the whole-body path, where a response is a few KB and a string is simpler.
     *
     * `$onTimeLimit` is called when the manager was connected to and its whole answer did not
     * arrive within the read's time, which a caller that asks for the same answer on every run
     * needs to tell from a manager that could not be reached. A caller that names `$maxBytes`
     * reads something else past it, so an answer stopped at that size is a verbose line and no
     * failed fetch. `$onFailure` hears the kind of any other failed fetch, so a caller that tells
     * a person why the read failed can say it.
     *
     * @param int|null $maxBytes The largest answer to read, or null for the limit of any streamed answer.
     * @param int|null $timeoutSeconds How long the whole read may take, or null for the limit of any request.
     * @param ?\Closure(): void $onTimeLimit
     * @param ?\Closure(ConnectionFailure): void $onFailure
     * @return resource|null The body, rewound and ready to read. The caller must fclose it.
     */
    protected function getJsonBodyStream(ServarrContext $context, string $url, string $errorContext, ?int $maxBytes = null, ?int $timeoutSeconds = null, ?\Closure $onTimeLimit = null, ?\Closure $onFailure = null)
    {
        $sink = fopen('php://temp/maxmemory:' . SettingsRegistry::SERVARR_BULK_BODY_SPILL_BYTES, 'w+b');
        if ($sink === false) {
            $this->logger->error($errorContext . ': could not open a temporary stream for the response body.', $this->clientCategory());
            $this->fetchFailures->recordFailure();
            return null;
        }

        // The one line about a failed read is written below, at the level its cause needs.
        $options = ['log_failure' => false];
        if ($maxBytes !== null) {
            $options['max_bytes'] = $maxBytes;
        }
        if ($timeoutSeconds !== null) {
            $options['timeout'] = $timeoutSeconds;
        }
        $response = $this->httpClient->getToStream($url, $sink, ['X-Api-Key: ' . $context->getApiKey()], $options);

        if (!$response['ok']) {
            fclose($sink);
            // A caller that names its own size limit reads something else past it, so an answer
            // that began and was stopped at that limit is the caller's plan and not a failed fetch.
            if ($maxBytes !== null && $response['errno'] === CURLE_ABORTED_BY_CALLBACK && $response['status'] > 0) {
                $this->logger->verbose($errorContext . ': ' . UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, ['X-Api-Key: ' . $context->getApiKey()]), $this->clientCategory());

                return null;
            }
            $failure = $this->requestFailed($context, LogLevel::Error, 'GET', $url, $response);
            if ($onFailure !== null) {
                $onFailure($failure);
            }
            // A manager that was connected to ran out of time while it prepared or sent its
            // answer, which Sonarr 4 begins only once it is whole: a day of 100,349 records
            // began after 75 seconds and ended after 87 on the lab's guest.
            if ($onTimeLimit !== null && $response['errno'] === CURLE_OPERATION_TIMEDOUT && ($response['connected'] ?? false)) {
                $onTimeLimit();
            }
            return null;
        }

        rewind($sink);
        return $sink;
    }

    /**
     * Authenticated POST or PUT returning the decoded JSON body.
     *
     * The write half of this base class. It returns a `Result` rather than the null
     * {@see getJsonArray()} returns, because a caller that changes remote state has to tell a
     * refusal from an empty answer. A 2xx with no body decodes to an empty array, which is
     * what the bulk editors answer with.
     *
     * @param array<string, mixed> $jsonBody
     * @return Result<array<mixed>>
     */
    protected function writeJson(
        ServarrContext $context,
        string         $method,
        string         $url,
        array          $jsonBody = [],
    ): Result {
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        // The Result below is the one line about a failed write, so the HTTP client logs none.
        $response = $method === 'POST'
            ? $this->httpClient->post($url, $headers, $jsonBody, ['log_failure' => false])
            : $this->httpClient->put($url, $headers, $jsonBody, ['log_failure' => false]);

        if (!$response['ok']) {
            $failure = ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable;
            $detail = $response['status'] > 0
                ? trim('HTTP ' . $response['status'] . ' ' . self::firstLine($response['body'], $url, $headers))
                : UrlRedactor::redactHttpMessage($response['error'] ?? '', $url, $headers);

            return Result::commandFailure($failure->requestLine($this->labelOf($context), $method, UrlRedactor::redact($url), $detail))
                ->withFailureReason($failure)
                ->withCategory($this->clientCategory());
        }

        $body = trim($response['body']);
        if ($body === '') {
            return Result::successWithArray([]);
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return Result::invalidJsonFailure(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), $method, UrlRedactor::redact($url), $e->getMessage()))
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory($this->clientCategory());
        }

        if (!is_array($decoded)) {
            return Result::commandFailure(
                $method . ' ' . UrlRedactor::redact($url) . ' was not a JSON array or object.',
            )->withCategory($this->clientCategory());
        }

        return Result::successWithArray($decoded);
    }

    /**
     * The actionable first line of an error body, redacted and capped at 300 characters.
     *
     * A Servarr refusal carries its whole .NET stack trace in `description`, and the
     * `message` field beside it is the part a log reader acts on. Redaction runs before the
     * cap, so a key cut in half by the cap cannot survive it.
     *
     * @param array<int, string> $headers
     */
    protected static function firstLine(string $body, string $url, #[\SensitiveParameter] array $headers): string
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return '';
        }
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
            $trimmed = $decoded['message'];
        }
        $line = strtok(UrlRedactor::redactHttpMessage($trimmed, $url, $headers), "\n");

        return mb_substr($line === false ? '' : $line, 0, 300);
    }

    /** The concrete client's short class name, through late static binding, used as the log category. */
    private function clientCategory(): string
    {
        return LogCategory::forClass(static::class);
    }

    /**
     * Whether a body is a JSON list rather than an object. Decoded, `{}` and `[]` are the same
     * empty array, so the first character decides.
     */
    public static function isJsonList(string $body): bool
    {
        return str_starts_with(ltrim($body, " \t\n\r\u{FEFF}"), '[');
    }

    /**
     * Whether the app at the context's address answers `GET /system/status` as the context's
     * own type, or, where it names no app as Radarr 3 does, with a Servarr status. A 404 from a URL base that no longer matches, or from a proxy in front, says
     * nothing of the item, and such an address answers no status of the app.
     */
    protected function answersAsItself(ServarrContext $context): bool
    {
        $this->answered ??= new WeakMap();
        if (isset($this->answered[$context])) {
            return true;
        }
        $url = $context->getApiPrefix() . '/system/status';
        $response = $this->httpClient->get($url, ['Accept: application/json', 'X-Api-Key: ' . $context->getApiKey()], self::readOptions());
        $status = $response['ok'] ? Json::decodeValue($response['body'], $error) : null;
        $appName = is_array($status) ? strtolower(Cast::toString($status['appName'] ?? '')) : '';
        // Radarr 3.2.2 names no app in its status, which holds the version and the folders it runs from.
        $unnamed = is_array($status) && $appName === '' && isset($status['version'], $status['startupPath'], $status['urlBase']);
        if ($appName !== $context->getType() && !$unnamed) {
            $this->logger->verbose(sprintf('%s did not answer its status as %s (HTTP %d, appName "%s").', UrlRedactor::redact($url), $context->getType(), $response['status'], LogText::name($appName)), $this->clientCategory());

            return false;
        }
        $this->answered[$context] = true;

        return true;
    }

    /** Why a 404 was not taken as an item that is gone. */
    protected static function unconfirmed(ServarrContext $context, string $label): string
    {
        return sprintf(
            '%s answered that %s is not there, but its address did not answer as %s, so Tabularr does not take it as gone. Check the URL base of the connection and any proxy in front of it.',
            $context->getConnectionName(),
            $label,
            ConnectionTypeCatalog::label($context->getType()),
        );
    }
}
