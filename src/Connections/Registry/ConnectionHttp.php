<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use Throwable;

/**
 * The URL and response helpers every adapter's tester, root folder reader and web identity
 * check share, so an adapter writes only its own request and its own reading of the answer.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final readonly class ConnectionHttp
{
    private const string UNREACHABLE_WEB_URL = 'Could not check this URL from the server. That is fine if it only resolves on your own network.';

    private const string AUTH_REFUSED_WEB_URL = 'Something answers here and asks for a credential, which a proxied URL often does.';

    public function __construct(
        private HttpClient $httpClient,
        private LoggerInterface $logger,
    ) {}

    /**
     * The name a test's failure sentence gives the connection: its own name, or the type's label
     * when it has none yet, such as a connection a person tests before naming it. The sentence is
     * the reason the connection monitor keeps too, which a task's message quotes after naming the
     * connection, so two connections of one type, such as Sonarr and Sonarr 4K, are told apart.
     *
     * @param array<string, mixed> $connection
     */
    public static function nameOf(array $connection, string $type): string
    {
        $name = trim(Cast::toString($connection['name'] ?? ''));

        return $name !== '' ? $name : ConnectionTypeCatalog::label($type);
    }

    /**
     * The base URL the raw fields of a connection form describe: the type's fixed base URL, else
     * the address, or '' when the address is blank.
     *
     * @param array<string, mixed> $connection
     */
    public static function baseUrl(array $connection): string
    {
        $fixedBaseUrl = ConnectionTypes::find(strtolower(trim(Cast::toString($connection['type'] ?? ''))))?->fixedBaseUrl;
        if ($fixedBaseUrl !== null) {
            return $fixedBaseUrl;
        }

        $address = trim(Cast::toString($connection['address'] ?? ''));
        if ($address === '') {
            return '';
        }

        $ssl = (bool) ($connection['ssl'] ?? false);
        $scheme = $ssl ? 'https' : 'http';

        $port = Cast::toInt($connection['port'] ?? 0);
        $portSuffix = ($port > 0) ? ':' . $port : '';

        // The fields of a dialog that was not saved yet hold the URL Base as it was typed.
        return $scheme . '://' . $address . $portSuffix . ConfigNormalizer::normalizeBaseUrlPath(Cast::toString($connection['base_url'] ?? ''));
    }

    /** @return Result<never> */
    public static function invalidUrl(string $label): Result
    {
        return Result::invalidArgumentFailure(
            sprintf('Invalid %s URL.', LogText::name($label)),
            LogLevel::Warning,
        )->withCategory(LogChannel::CONNECTION_TESTER);
    }

    /**
     * One GET of a connection test. A transport exception becomes the failure the Test button shows.
     *
     * @param list<string> $headers
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<HttpResponse>
     */
    public function testGet(string $url, #[\SensitiveParameter] array $headers, array $httpOptions): Result
    {
        try {
            // The test's Result is its one line, so the HTTP client writes none of its own.
            $response = $this->httpClient->get($url, $headers, [...$httpOptions, 'log_failure' => false]);
        } catch (Throwable $e) {
            return Result::invalidArgumentFailure(
                sprintf('Request to %s failed: %s', UrlRedactor::redact($url), $e->getMessage()),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        return Result::successWithArray($response, '', LogLevel::Debug);
    }

    /**
     * One POST of a connection test, with the same failure as {@see testGet()}.
     *
     * @param list<string> $headers
     * @param array<string, mixed> $body
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<HttpResponse>
     */
    public function testPost(string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] array $body, array $httpOptions): Result
    {
        try {
            $response = $this->httpClient->post($url, $headers, $body, [...$httpOptions, 'log_failure' => false]);
        } catch (Throwable $e) {
            return Result::invalidArgumentFailure(
                sprintf('Request to %s failed: %s', UrlRedactor::redact($url), $e->getMessage()),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        return Result::successWithArray($response, '', LogLevel::Debug);
    }

    /**
     * The failure a test response means, or null when the service answered with a success.
     *
     * A 401 or 403 is about the credential: `$missing`, a format taking the label and the status,
     * when none was sent, and {@see ConnectionFailure::CredentialRefused} when one was. A 429 says
     * the service throttles the app, which answered and so is reachable. A 3xx is a redirect,
     * which no API answers a test with. Every other failure is the sentence
     * {@see ConnectionFailure} words for it at the address of `$url`, which the Settings line of a
     * connection the monitor holds unavailable shows too, so the Test button, that line, and a
     * task's message say the same thing. A 4xx other than those adds where to look, because it
     * usually means the address reaches another program.
     *
     * @param HttpResponse $response
     * @return Result<never>|null
     */
    public static function testFailure(array $response, string $label, string $url, bool $sentCredential, string $missing, string $credential = 'API key'): ?Result
    {
        if ($response['status'] >= 300 && $response['status'] < 400 && $response['error'] === null) {
            return Result::invalidArgumentFailure(
                sprintf('%s answered HTTP %d, a redirect, so this address does not reach its API. Check the address, the port, and the URL base.', LogText::name($label), $response['status']),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        $kind = ConnectionFailure::fromResponse($response);
        if ($kind === null) {
            return null;
        }

        if (self::isAuthRefusal($response['status']) && !$sentCredential) {
            return Result::invalidArgumentFailure(
                sprintf($missing, LogText::name($label), $response['status']),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        if ($response['status'] === 429) {
            return Result::invalidArgumentFailure(
                sprintf('%s is throttling requests and answered HTTP 429 Too Many Requests. Test again in a few minutes.', LogText::name($label)),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        $sentence = $kind->sentence($label, ConnectionFailure::address($url), $credential);
        if ($kind === ConnectionFailure::ServiceError && $response['status'] < 500) {
            $sentence .= ' Check the address, the port, and the URL base.';
        }

        return Result::invalidArgumentFailure($sentence, LogLevel::Warning)
            ->withFailureReason($kind)
            ->withCategory(LogChannel::CONNECTION_TESTER);
    }

    /** A server answered with an error status. A 5xx is the server's own fault, and a 4xx is usually the address. */
    private static function answeredWith(string $label, int $status): string
    {
        return sprintf('%s answered HTTP %d. ', $label, $status) . ($status >= 500
            ? 'The error is on its side or in a proxy in front of it.'
            : 'Check the address, the port, and the URL base.');
    }

    /**
     * One GET a waiting dialog makes, with the interactive timeouts.
     *
     * Null means nothing answered: a transport exception, logged at debug under `$category`,
     * or a response with no HTTP status. Any status, even an error, means something listens.
     *
     * @param list<string> $headers
     * @return HttpResponse|null
     */
    public function interactiveGet(string $url, #[\SensitiveParameter] array $headers, string $category): ?array
    {
        try {
            // Someone is waiting on a dialog for this. See
            // SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS. Giving up early
            // lands on an answer the dialog shows as a note rather than a fault.
            // No answer is an answer here, which the caller words, so the HTTP client writes no line.
            $response = $this->httpClient->get($url, $headers, [
                'connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
                'log_failure'     => false,
            ]);
        } catch (Throwable $exception) {
            $this->logger->debug(UrlRedactor::redact($url) . ' failed: ' . UrlRedactor::redactHttpMessage($exception->getMessage(), $url, $headers), $category);
            return null;
        }

        if ($response['status'] < 100) {
            return null;
        }

        return $response;
    }

    /**
     * One request of a sign-in the dialog waits on, with the interactive timeouts.
     *
     * A transport exception becomes a failure naming `$label`. Any status is a success, which the
     * caller reads, and a request that got no answer is a failure.
     *
     * @param list<string> $headers
     * @param string|null $body sent as it is, or null for none
     * @return Result<HttpResponse>
     */
    public function interactiveSend(string $method, string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $body, string $label): Result
    {
        try {
            $response = $this->httpClient->request($method, $url, $headers, $body, [
                'connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
                'log_failure'     => false,
            ]);
        } catch (Throwable $exception) {
            return Result::dependencyFailure(
                sprintf('%s could not be reached: %s', LogText::name($label), UrlRedactor::redactHttpMessage($exception->getMessage(), $url, $headers)),
                LogLevel::Warning,
            );
        }

        if ($response['status'] < 100) {
            // The dialog shows the sentence, which names the service, its address, and why, and
            // the caller logs it with the request as the request's one line.
            return ConnectionFailure::resultFor($response, $label, $method, $url, $headers, LogChannel::CONNECTION_TESTER)
                ?? Result::dependencyFailure(sprintf('%s could not be reached.', LogText::name($label)), LogLevel::Warning);
        }

        return Result::successWithArray($response, '', LogLevel::Debug);
    }

    /**
     * Several GETs a waiting dialog makes, all in flight at once, each read as
     * {@see interactiveGet()} reads its answer. A redirect is followed when `$followRedirects`
     * is true, under the redirect rules of every request.
     *
     * @param list<array{url: string, headers: list<string>}> $requests
     * @return list<HttpResponse|null> one answer per request, in the same order, null when nothing answered
     */
    public function interactiveGetEach(#[\SensitiveParameter] array $requests, int $connectTimeoutSeconds, string $category, bool $followRedirects = false): array
    {
        try {
            $responses = $this->httpClient->getEach($requests, [
                'connect_timeout' => $connectTimeoutSeconds,
                'timeout'         => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
                'log_failure'     => false,
                'follow_location' => $followRedirects,
            ]);
        } catch (Throwable $exception) {
            $this->logger->debug('Requests failed: ' . $exception->getMessage(), $category);
            $responses = [];
        }

        $answers = [];
        foreach (array_keys($requests) as $index) {
            $response = $responses[$index] ?? null;
            $answers[] = $response !== null && $response['status'] >= 100 ? $response : null;
        }

        return $answers;
    }

    /**
     * The folders `$reader` finds through one GET, with the interactive timeouts.
     *
     * Every failure is a sentence naming the request's label, which the path mapping editor
     * shows beside its rows.
     *
     * @return Result<list<string>>
     */
    public function rootsFor(ConnectionRootFolders $reader, RootFolderRequest $request): Result
    {
        $response = $this->interactiveGet($request->url, $request->headers, LogChannel::CONNECTION_ROOT_FOLDER_PROBE);

        return self::readRootFolders($reader, $request, $response);
    }

    /**
     * The folders each reader finds, with every GET in flight at once.
     *
     * The wait is the slowest service rather than the sum of them, which matters when one
     * of several servers is off and waits out its connect timeout. Each answer is read as
     * {@see rootsFor()} reads it.
     *
     * A read no page waits on, such as the scan's read of the media managers' root folders, passes
     * `$logFailures`, so each request that failed writes the one line every connection's failed
     * request writes, naming the request's label, which no page would otherwise show.
     *
     * @param list<array{ConnectionRootFolders, RootFolderRequest}> $reads
     * @return list<Result<list<string>>> one answer per read, in the same order
     */
    public function rootsForEach(array $reads, int $connectTimeoutSeconds, bool $logFailures = false): array
    {
        $answers = [];
        foreach ($this->sendRootFolderReads($reads, $connectTimeoutSeconds, $logFailures) as $index => $response) {
            [$reader, $request] = $reads[$index];
            $answers[] = self::readRootFolders($reader, $request, $response);
        }

        return $answers;
    }

    /**
     * The libraries each reader finds, with every GET in flight at once, as
     * {@see rootsForEach()} sends them. Each answer is the reader's
     * {@see ConnectionRootFolders::libraries()} of the same response.
     *
     * @param list<array{ConnectionRootFolders, RootFolderRequest}> $reads
     * @return list<Result<list<HeldLibrary>>> one answer per read, in the same order
     */
    public function librariesForEach(array $reads, int $connectTimeoutSeconds): array
    {
        $answers = [];
        foreach ($this->sendRootFolderReads($reads, $connectTimeoutSeconds) as $index => $response) {
            [$reader, $request] = $reads[$index];
            $decoded = self::decodedRootFolderAnswer($request, $response);
            $answers[] = $decoded instanceof Result ? $decoded : $reader->libraries($decoded);
        }

        return $answers;
    }

    /**
     * The libraries a reader found, each with its folders trimmed, without blanks and
     * duplicates, and without a library left with no folder.
     *
     * @param list<HeldLibrary> $libraries
     * @return Result<list<HeldLibrary>>
     */
    public static function heldLibraries(array $libraries, string $message): Result
    {
        $out = [];
        foreach ($libraries as $library) {
            $folders = self::rootFolders($library->folders, '')->getValue();
            if ($folders !== []) {
                $out[] = new HeldLibrary(trim($library->name), $library->kind, $folders);
            }
        }

        return Result::successWithArray($out, $message, LogLevel::Debug)->withCategory(LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
    }

    /**
     * Every root folder GET in flight at once, with the interactive timeouts.
     *
     * @param list<array{ConnectionRootFolders, RootFolderRequest}> $reads
     * @return list<HttpResponse|null> one answer per read, in the same order, null when nothing answered
     */
    private function sendRootFolderReads(array $reads, int $connectTimeoutSeconds, bool $logFailures = false): array
    {
        $requests = array_map(
            static fn(array $read): array => ['url' => $read[1]->url, 'headers' => $read[1]->headers],
            $reads,
        );
        try {
            // A server that did not answer is shown on the page that asked, so the HTTP client writes no line.
            $responses = $this->httpClient->getEach($requests, [
                'connect_timeout' => $connectTimeoutSeconds,
                'timeout'         => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
                'log_failure'     => false,
            ]);
        } catch (Throwable $exception) {
            $message = $exception->getMessage();
            foreach ($requests as $request) {
                $message = UrlRedactor::redactHttpMessage($message, $request['url'], $request['headers']);
            }
            $this->logger->debug('Root folder requests failed: ' . $message, LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
            $responses = [];
        }

        $answers = [];
        foreach (array_keys($reads) as $index) {
            $response = $responses[$index] ?? null;
            if ($logFailures && $response !== null) {
                ConnectionFailure::logFor($this->logger, $response, $reads[$index][1]->label, 'GET', $requests[$index]['url'], $requests[$index]['headers'], LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
            }
            // A status below 100 is no answer at all, as interactiveGet() reads it.
            $answers[] = $response !== null && $response['status'] >= 100 ? $response : null;
        }

        return $answers;
    }

    /**
     * The folders a reader found, trimmed, without blanks and duplicates, in their order.
     *
     * @param list<string> $roots
     * @return Result<list<string>>
     */
    public static function rootFolders(array $roots, string $message): Result
    {
        $out = [];
        foreach ($roots as $root) {
            $trimmed = trim($root);
            if ($trimmed !== '' && !in_array($trimmed, $out, true)) {
                $out[] = $trimmed;
            }
        }

        return Result::successWithArray($out, $message, LogLevel::Debug)->withCategory(LogChannel::CONNECTION_ROOT_FOLDER_PROBE);
    }

    /**
     * The answer to a root folder GET, read by `$reader`, or the failure sentence it means.
     *
     * @param HttpResponse|null $response null when nothing answered
     * @return Result<list<string>>
     */
    private static function readRootFolders(ConnectionRootFolders $reader, RootFolderRequest $request, ?array $response): Result
    {
        $decoded = self::decodedRootFolderAnswer($request, $response);

        return $decoded instanceof Result ? $decoded : $reader->read($decoded);
    }

    /**
     * The decoded body of a root folder GET, or the failure sentence its answer means.
     *
     * @param HttpResponse|null $response null when nothing answered
     * @return array<array-key, mixed>|Result<never>
     */
    private static function decodedRootFolderAnswer(RootFolderRequest $request, ?array $response): array|Result
    {
        if ($response === null) {
            return self::rootFoldersUnavailable($request->label . ' could not be reached.');
        }

        if (!$response['ok'] || $response['error'] !== null) {
            return self::rootFoldersUnavailable(match (true) {
                self::isAuthRefusal($response['status']) => $request->label . ' rejected the API key.',
                $response['status'] >= 400 => self::answeredWith($request->label, $response['status']),
                default => $request->label . ' could not be reached.',
            });
        }

        $decoded = Json::decodeValue($response['body'], $jsonError);
        if (!is_array($decoded)) {
            return self::rootFoldersUnavailable($request->label . ' returned an unreadable response.');
        }

        return $decoded;
    }

    /** @return Result<never> */
    private static function rootFoldersUnavailable(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning);
    }

    /**
     * A version a test answer reported, or '' when the field holds no version.
     *
     * The Test button shows it, so only a version's characters reach the page, never other text
     * from whatever answered.
     */
    public static function reportedVersion(mixed $value): string
    {
        $version = trim(Cast::toString($value));

        return preg_match('/\A[0-9][0-9A-Za-z.+_~-]{0,39}\z/', $version) === 1 ? $version : '';
    }

    /** A server name a test answer reported, when it is 1 to 64 printable characters, else ''. */
    public static function reportedName(mixed $value): string
    {
        $name = trim(Cast::toString($value));

        return preg_match('/\A[^\p{C}]{1,64}\z/u', $name) === 1 ? $name : '';
    }

    public static function isAuthRefusal(int $status): bool
    {
        return $status === 401 || $status === 403;
    }

    /**
     * The verdict for a Web URL that gave no answer. It may resolve only on the user's own
     * network, so this is a note rather than a fault.
     *
     * @return array{verdict: WebUrlIdentityVerdict, message: string}
     */
    public static function unreachableWebUrl(): array
    {
        return self::unknown(self::UNREACHABLE_WEB_URL);
    }

    /**
     * The verdict for a Web URL that asked for a credential. A proxy in front of the service
     * often does, so the service counts as reached.
     *
     * @return array{verdict: WebUrlIdentityVerdict, message: string}
     */
    public static function authRefusedWebUrl(): array
    {
        return self::confirmed(self::AUTH_REFUSED_WEB_URL);
    }

    /** @return array<array-key, mixed> the decoded JSON object or list, else an empty array */
    public static function decode(string $body): array
    {
        $decoded = Json::decodeValue($body, $jsonError);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array{verdict: WebUrlIdentityVerdict, message: string} */
    public static function confirmed(string $message): array
    {
        return ['verdict' => WebUrlIdentityVerdict::Confirmed, 'message' => $message];
    }

    /** @return array{verdict: WebUrlIdentityVerdict, message: string} */
    public static function unknown(string $message): array
    {
        return ['verdict' => WebUrlIdentityVerdict::Unknown, 'message' => $message];
    }

    /** @return array{verdict: WebUrlIdentityVerdict, message: string} */
    public static function mismatch(string $found, string $expected): array
    {
        return [
            'verdict' => WebUrlIdentityVerdict::Mismatch,
            'message' => 'This URL answers as ' . $found . ', not ' . $expected
                . '. Links from this connection would open the wrong service.',
        ];
    }
}
