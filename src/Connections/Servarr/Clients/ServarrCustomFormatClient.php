<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use JsonException;

/**
 * Lists, creates, and updates Servarr custom formats.
 *
 * Sonarr v3 has no custom-format API. A 404 is a clean failure, not a retry.
 */
class ServarrCustomFormatClient
{
    public function __construct(
        private readonly HttpClient      $httpClient,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return Result<list<array<string, mixed>>>
     */
    public function list(ServarrContext $context): Result
    {
        $url = $context->getApiPrefix() . '/customformat';
        $decoded = $this->requestJson($context, 'GET', $url, null);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        $value = $decoded->getValue();
        if (!array_is_list($value)) {
            return Result::commandFailure(
                'Custom format list from '
                . LogText::name($context->getConnectionName()) . ' was not a JSON array.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var list<array<string, mixed>> $formats */
        $formats = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }
            $named = [];
            foreach ($row as $key => $field) {
                $named[Cast::toString($key)] = $field;
            }
            $formats[] = $named;
        }

        return Result::successWithArray($formats);
    }

    /**
     * @param array<string, mixed> $body
     * @return Result<array<mixed>>
     */
    public function create(ServarrContext $context, array $body): Result
    {
        return $this->write($context, 'POST', $context->getApiPrefix() . '/customformat', $body);
    }

    /**
     * Full-object PUT. The *arr replaces the resource, so send the GET body with the one
     * flag flipped, never a partial object.
     *
     * @param array<string, mixed> $body
     * @return Result<array<mixed>>
     */
    public function update(ServarrContext $context, int $id, array $body): Result
    {
        return $this->write(
            $context,
            'PUT',
            $context->getApiPrefix() . '/customformat/' . $id,
            $body,
        );
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @return Result<array<mixed>>
     */
    private function write(ServarrContext $context, string $method, string $url, ?array $jsonBody): Result
    {
        $decoded = $this->requestJson($context, $method, $url, $jsonBody);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        $value = $decoded->getValue();
        if ($value === [] || array_is_list($value)) {
            return Result::commandFailure(
                $method . ' ' . UrlRedactor::redact($url)
                . ' did not return a custom format object.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $named = [];
        foreach ($value as $key => $field) {
            $named[Cast::toString($key)] = $field;
        }

        return Result::successWithArray($named);
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @return Result<array<mixed>>
     */
    private function requestJson(ServarrContext $context, string $method, string $url, ?array $jsonBody): Result
    {
        $headers = ['X-Api-Key: ' . $context->getApiKey()];

        // HttpClient never throws. A malformed body comes back as a failure response,
        // which the status checks below turn into a Result.
        // The Result below is the one line about a failed request, so the HTTP client logs none.
        $response = match ($method) {
            'POST' => $this->httpClient->post($url, $headers, $jsonBody ?? [], ['log_failure' => false]),
            'PUT'  => $this->httpClient->put($url, $headers, $jsonBody ?? [], ['log_failure' => false]),
            default => $this->httpClient->get($url, $headers, ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]),
        };

        if ($response['status'] === 404) {
            return Result::commandFailure(
                'Sonarr v4 is required to create custom formats ('
                . LogText::name($context->getConnectionName()) . ').',
            );
        }

        if (!$response['ok']) {
            // The line redacts the address and the key, as ConnectionFailure::lineFor() does.
            $line = ConnectionFailure::lineFor($response, $context->getConnectionName(), $method, $url, $headers);

            return Result::commandFailure($line)
                ->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }

        try {
            $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            // The request's one line is logged here, so the Result for it is a debug line.
            $this->logger->error(ConnectionFailure::Unreadable->requestLine($context->getConnectionName(), $method, UrlRedactor::redact($url), $e->getMessage()), LogCategory::forClass(self::class));

            return Result::invalidJsonFailure($method . ' ' . UrlRedactor::redact($url) . ' returned invalid JSON.', LogLevel::Debug)
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!is_array($decoded)) {
            return Result::commandFailure(ConnectionFailure::Unreadable->requestLine($context->getConnectionName(), $method, UrlRedactor::redact($url), 'the answer was not a JSON array or object'))
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($decoded);
    }
}
