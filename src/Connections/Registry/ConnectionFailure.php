<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;

/**
 * Why a request to a connection failed, and the one sentence a person reads for it.
 *
 * Every place that tells a person why a connection did not answer words it here: the Test
 * button, the Settings line that says why the connection monitor holds a connection
 * unavailable, and the message of every task that reads a connection. A client that reads a
 * connection carries the kind as its failure Result's reason, so a task names the cause
 * without reading the transfer library's own words, which only the log keeps.
 *
 * The first five kinds and {@see NoAnswer} mean nothing answered at the address, and the last
 * three mean something answered and its answer was no use.
 */
enum ConnectionFailure: string
{
    /** Nothing at the address accepts connections, which is a stopped service or the wrong port. */
    case Refused = 'refused';

    /** The host name of the address could not be found. */
    case HostNotFound = 'host_not_found';

    /** No connection was accepted before the request ran out of time. */
    case TimedOut = 'timed_out';

    /**
     * The connection was accepted and nothing came back before the request ran out of time,
     * which is another program at the address or a service stuck on other work.
     */
    case Silent = 'silent';

    /** The secure connection failed, such as a certificate that is not trusted. */
    case SecureConnection = 'secure_connection';

    /** Nothing answered, for a reason none of the kinds above names. */
    case NoAnswer = 'no_answer';

    /** The service refused the API key or the sign-in. */
    case CredentialRefused = 'credential_refused';

    /** The service answered with an error status of its own. */
    case ServiceError = 'service_error';

    /** The service answered, and its answer could not be read. */
    case Unreadable = 'unreadable';

    /**
     * The kind of a failed response, or null when the response is a success.
     *
     * A status of 100 or more means something answered, so the status decides, and with no
     * status the transfer library's error number does. Every key but the status is read as
     * optional, because a response a test double builds may leave them out.
     *
     * @param array{status: int, ok?: bool, error?: string|null, errno?: int, connected?: bool} $response
     */
    public static function fromResponse(array $response): ?self
    {
        $status = $response['status'];
        if ($status >= 100) {
            if ($status === 401 || $status === 403) {
                return self::CredentialRefused;
            }
            if ($status < 200 || $status >= 300) {
                return self::ServiceError;
            }

            return ($response['ok'] ?? false) && ($response['error'] ?? null) === null ? null : self::Unreadable;
        }

        return match ($response['errno'] ?? CURLE_OK) {
            CURLE_COULDNT_CONNECT => self::Refused,
            CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY => self::HostNotFound,
            CURLE_OPERATION_TIMEDOUT => ($response['connected'] ?? false) ? self::Silent : self::TimedOut,
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CERTPROBLEM,
            CURLE_SSL_CIPHER, CURLE_SSL_CACERT_BADFILE, CURLE_SSL_ENGINE_NOTFOUND => self::SecureConnection,
            default => self::NoAnswer,
        };
    }

    /**
     * Whether the service refused the request itself, so the same request gets the same answer
     * again: a client error other than 408, 425, and 429, which a later request can get past, as
     * {@see \App\Notifications\NotificationRetryPolicy} reads them too. Jellyfin answers HTTP 400
     * to a listing under a parent ID it does not hold, every time, measured on 10.11.11 and 12.4.0.
     *
     * @param array{status: int} $response
     */
    public static function refusesTheRequest(array $response): bool
    {
        $status = $response['status'];

        return $status >= 400 && $status < 500 && !in_array($status, [408, 425, 429], true);
    }

    /**
     * The kind a failed Result carries as its reason, on itself or on a Result it was
     * translated from, or null when none of them carries one.
     *
     * @param Result<mixed> $result
     */
    public static function of(Result $result): ?self
    {
        for ($at = $result; $at !== null; $at = $at->getCause()) {
            $reason = $at->getFailureReason();
            if ($reason instanceof self) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * The address a person knows a URL by: its host, and its port when the URL names one, such
     * as `127.0.0.1:8989`. A URL with no host gives itself back, redacted.
     */
    public static function address(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            // A sentence and a log line carry it whole, so its query is taken out first.
            return UrlRedactor::redact($url);
        }
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $host . ':' . $port : $host;
    }

    /** The address of a connection, as {@see address()} words it from the connection's base URL. */
    public static function addressOf(Connection $connection): string
    {
        return self::address(ConnectionHttp::baseUrl($connection->toArray()));
    }

    /** The credential a connection of the type sends, as a sentence names it. */
    public static function credentialOf(string $type): string
    {
        return ConnectionTypes::find($type)->credentialName ?? 'API key';
    }

    /** Whether something answered at the address, so the failure is in its answer rather than in reaching it. */
    public function answered(): bool
    {
        return match ($this) {
            self::CredentialRefused, self::ServiceError, self::Unreadable => true,
            default => false,
        };
    }

    /**
     * Whether the connection gave nothing to read: no answer, or a refusal of the API key or the
     * sign-in, which every request to it meets and the connection monitor's own probe meets too. An
     * error of its own and an answer that could not be read are problems of one request.
     */
    public function gaveNothing(): bool
    {
        return !$this->answered() || $this === self::CredentialRefused;
    }

    /**
     * Whether a failed Result says that the connection gave nothing to read, as {@see gaveNothing()}.
     *
     * @param Result<mixed> $result
     */
    public static function saysItGaveNothing(Result $result): bool
    {
        return self::of($result)?->gaveNothing() === true;
    }

    /**
     * The sentence for a failed request to one connection, which names the connection, its
     * address, and why, such as "Sonarr did not answer at 127.0.0.1:8989; nothing is accepting
     * connections there."
     */
    public function sentence(string $label, string $address, string $credential = 'API key'): string
    {
        return match ($this) {
            self::Refused => sprintf('%s did not answer at %s; nothing is accepting connections there.', $label, $address),
            self::HostNotFound => sprintf('%s did not answer at %s; the name %s could not be found.', $label, $address, self::hostOf($address)),
            self::TimedOut => sprintf('%s did not answer at %s; the request ran out of time.', $label, $address),
            self::Silent => sprintf('%s did not answer at %s in time; it accepted the connection and sent nothing back.', $label, $address),
            self::SecureConnection => sprintf('%s did not answer at %s; the secure connection failed.', $label, $address),
            self::NoAnswer => sprintf('%s did not answer at %s.', $label, $address),
            self::CredentialRefused => sprintf('%s at %s refused the %s.', $label, $address, $credential),
            self::ServiceError => sprintf('%s at %s answered with an error of its own.', $label, $address),
            self::Unreadable => sprintf('%s at %s sent an answer Tabularr could not read.', $label, $address),
        };
    }

    /**
     * The sentence for a failed request to one connection without its address, for a line that
     * stands beside the sentence that gives it, such as a row of a task's run that names the
     * connection: "Lab Jellyfin did not answer." when nothing answered, and what the answer was
     * when something did, such as "Lab Plex refused the token."
     */
    public function brief(string $label, string $credential = 'API key'): string
    {
        return match ($this) {
            self::CredentialRefused => sprintf('%s refused the %s.', $label, $credential),
            self::ServiceError => sprintf('%s answered with an error of its own.', $label),
            self::Unreadable => sprintf('%s sent an answer Tabularr could not read.', $label),
            self::Silent => sprintf('%s did not answer in time.', $label),
            default => sprintf('%s did not answer.', $label),
        };
    }

    /**
     * The failure of a read of a connection in words a run's message and a row of the run may hold,
     * which name the connection as the person named it and say what happened, such as "Lab Plex did
     * not answer." The failed read is its cause, so the log folds the request's own line, with the
     * address and the transfer's words, into the same row, and {@see of()} still finds the kind.
     * A read whose failure carries no kind reads as one that did not answer.
     *
     * @template T
     * @param Result<T> $result
     * @return Result<never>
     */
    public static function readFailure(Connection $connection, Result $result, string $category): Result
    {
        $name = $connection->name !== '' ? $connection->name : $connection->id;
        $message = self::of($result)?->brief($name, self::credentialOf($connection->type)) ?? $name . ' did not answer.';

        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory($category)->withCause($result);
    }

    /**
     * The one line a client logs for a request to a connection that failed: the sentence a
     * person reads, then the method, the address the request went to, and the transfer
     * library's or the service's own words, such as "Radarr did not answer at 127.0.0.1:7878;
     * nothing is accepting connections there. GET http://127.0.0.1:7878/api/v3/history: Failed
     * to connect to 127.0.0.1 port 7878". The Logs page then keeps every detail of the request in
     * the line the Events page shows, so the client logs no other line for it and the Result it
     * returns for the same request is a debug line. `$url` and `$detail` are redacted already,
     * as {@see UrlRedactor} redacts them.
     */
    public function requestLine(string $label, string $method, string $url, string $detail, string $credential = 'API key'): string
    {
        $line = $this->sentence($label, self::address($url), $credential) . ' ' . $method . ' ' . $url;

        return trim($detail) === '' ? $line : $line . ': ' . trim($detail);
    }

    /**
     * {@see requestLine()} for a failed response, with the kind read from the response. The words
     * after the address are the transfer library's, or the status and the first line of the
     * service's answer, such as "HTTP 503 Database is locked", both redacted here. A response that
     * is a success has no failure, so it reads as {@see Unreadable}.
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     * @param array<int, string> $headers the request's headers, whose secrets are taken out of the words
     */
    public static function lineFor(array $response, string $label, string $method, string $url, #[\SensitiveParameter] array $headers = [], string $credential = 'API key'): string
    {
        $failure = self::fromResponse($response) ?? self::Unreadable;

        return $failure->sentence($label, self::address($url), $credential) . ' ' . self::requestOf($response, $method, $url, $headers);
    }

    /**
     * The part of {@see lineFor()} after the sentence: the method, the redacted address, and the
     * transfer library's or the service's own words, such as "GET http://127.0.0.1:7878/api/v3/history:
     * Failed to connect to 127.0.0.1 port 7878".
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     * @param array<int, string> $headers
     */
    public static function requestOf(array $response, string $method, string $url, #[\SensitiveParameter] array $headers = []): string
    {
        $error = $response['error'] ?? null;
        // A request that got no status has no answer to quote, only the transfer library's words.
        $detail = match (true) {
            $error !== null && $error !== '' => UrlRedactor::redactHttpMessage($error, $url, $headers),
            $response['status'] < 100 => '',
            default => trim('HTTP ' . $response['status'] . ' ' . self::firstLineOf($response['body'] ?? '', $url, $headers)),
        };
        $line = $method . ' ' . UrlRedactor::redact($url);

        return trim($detail) === '' ? $line : $line . ': ' . trim($detail);
    }

    /**
     * The failure Result of a failed response for a client whose caller logs the Result, or null
     * for a success. Its message is the sentence a person reads, such as "plex.tv did not answer
     * at plex.tv; the request ran out of time.", its reason the kind, and its cause the request,
     * {@see requestOf()}, which the log folds into the same line. The request so writes one row on
     * the Events page with every detail, when the client passes `log_failure => false` so the
     * transfer writes none of its own, and a page or a task message that shows the Result's
     * message shows no address of a request.
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     * @param array<int, string> $headers
     * @return Result<never>|null
     */
    public static function resultFor(array $response, string $label, string $method, string $url, #[\SensitiveParameter] array $headers, string $category, string $credential = 'API key'): ?Result
    {
        $failure = self::fromResponse($response);
        if ($failure === null) {
            return null;
        }

        // Both lines are made before they reach a Result, and requestOf() redacts the address,
        // which it takes whole so that it can take it out of the transfer library's words too.
        $sentence = $failure->sentence($label, self::address(UrlRedactor::redact($url)), $credential);
        $request = self::requestOf($response, $method, $url, $headers);

        return Result::dependencyFailure($sentence, LogLevel::Warning)
            ->withFailureReason($failure)
            ->withCause(Result::dependencyFailure($request, LogLevel::Debug))
            ->withCategory($category);
    }

    /**
     * Writes the one line {@see lineFor()} words for a failed response, for a client that returns
     * no Result to log, and gives its kind, or writes nothing and gives null for a success or for
     * a status in `$answers`, such as a 404 for an image the server does not have, which is an
     * answer rather than a failure. The client passes `log_failure => false`, so the transfer
     * writes no line beside it.
     *
     * @param array{status: int, ok?: bool, body?: string, error?: string|null, errno?: int, connected?: bool} $response
     * @param array<int, string> $headers
     * @param list<int> $answers
     */
    public static function logFor(LoggerInterface $logger, array $response, string $label, string $method, string $url, #[\SensitiveParameter] array $headers, string $category, string $credential = 'API key', array $answers = []): ?self
    {
        $failure = self::fromResponse($response);
        if ($failure === null || in_array($response['status'], $answers, true)) {
            return null;
        }
        // lineFor() redacts the address and the words, as the class says.
        $line = self::lineFor($response, $label, $method, $url, $headers, $credential);
        $logger->notice($line, $category);

        return $failure;
    }

    /**
     * The first line of a service's answer, which is the part a person acts on, redacted and cut
     * at 300 characters. A Servarr refusal carries its whole .NET stack trace in `description`,
     * and its `message` field is the line read. Redaction runs before the cut, so a key cut in
     * half by it cannot survive it.
     *
     * @param array<int, string> $headers
     */
    public static function firstLineOf(string $body, string $url, #[\SensitiveParameter] array $headers = []): string
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return '';
        }
        // A body that is not JSON is read as it is, so the decode's error is not needed.
        $decoded = Json::decodeValue($trimmed, $notJson);
        if (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
            $trimmed = $decoded['message'];
        }
        $line = strtok(UrlRedactor::redactHttpMessage($trimmed, $url, $headers), "\n");

        return mb_substr($line === false ? '' : $line, 0, 300);
    }

    /**
     * The sentence that says why several connections failed in this same way, by their
     * addresses alone, because the sentence before it names the connections, such as
     * "Nothing is accepting connections at 127.0.0.1:8989 or 127.0.0.1:7878."
     *
     * @param non-empty-list<string> $addresses
     */
    public function reasonAt(array $addresses, string $credential = 'API key'): string
    {
        $one = count($addresses) === 1;
        $and = ListWords::joined($addresses);
        $or = ListWords::joined($addresses, 'or');

        return match ($this) {
            self::Refused => sprintf('Nothing is accepting connections at %s.', $or),
            self::HostNotFound => sprintf(
                $one ? 'The name %s could not be found.' : 'The names %s could not be found.',
                ListWords::joined(array_values(array_unique(array_map(self::hostOf(...), $addresses)))),
            ),
            self::TimedOut => sprintf($one ? 'The request to %s ran out of time.' : 'The requests to %s ran out of time.', $and),
            self::Silent => sprintf('%s accepted the connection and sent nothing back in time.', $and),
            self::SecureConnection => sprintf($one ? 'The secure connection to %s failed.' : 'The secure connections to %s failed.', $and),
            self::NoAnswer => sprintf('Tabularr could not connect to %s.', $or),
            self::CredentialRefused => sprintf('The %s was refused at %s.', $credential, $and),
            self::ServiceError => sprintf($one ? 'The service at %s answered with an error of its own.' : 'The services at %s answered with errors of their own.', $and),
            self::Unreadable => sprintf($one ? 'The answer from %s could not be read.' : 'The answers from %s could not be read.', $and),
        };
    }

    /** The host of an address, without its port. */
    private static function hostOf(string $address): string
    {
        $host = parse_url('http://' . $address, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : $address;
    }
}
