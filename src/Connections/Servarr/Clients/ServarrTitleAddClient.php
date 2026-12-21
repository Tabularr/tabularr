<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrValidationError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * The calls that add a title to Sonarr, Radarr or Lidarr: its root folders, Lidarr's metadata
 * profiles, a lookup by id and the add itself.
 *
 * Endpoints: GET /rootfolder, GET /metadataprofile, GET /{endpoint}/lookup?term=… and
 * POST /{endpoint}. Nothing is cached, because each run reads a connection once.
 */
class ServarrTitleAddClient extends AbstractServarrClient
{
    /**
     * Every root folder the app holds, with the metadata profile Lidarr gives a new artist
     * there, 0 for Sonarr and Radarr.
     *
     * @return Result<list<array{path: string, metadataProfileId: int}>>
     */
    public function rootFolders(ServarrContext $context): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/rootfolder', 'Error fetching the root folders');
        if ($rows === null) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer its root folders.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $roots = [];
        foreach ($rows as $row) {
            if (is_array($row) && Cast::toString($row['path'] ?? '') !== '') {
                $roots[] = ['path' => Cast::toString($row['path']), 'metadataProfileId' => Cast::toInt($row['defaultMetadataProfileId'] ?? 0)];
            }
        }

        return Result::successWithArray($roots, 'Read ' . CountFormatter::withNoun(count($roots), 'root folder', 'root folders') . '.', LogLevel::Debug);
    }

    /**
     * Lidarr's metadata profile ids, in its order.
     *
     * @return Result<list<int>>
     */
    public function metadataProfileIds(ServarrContext $context): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/metadataprofile', 'Error fetching the metadata profiles');
        if ($rows === null) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer its metadata profiles.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? Cast::toInt($row['id'] ?? 0) : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return Result::successWithArray($ids, 'Read ' . CountFormatter::withNoun(count($ids), 'metadata profile', 'metadata profiles') . '.', LogLevel::Debug);
    }

    /**
     * The records a lookup term answers, such as `tvdb:81189`, held or not. A held record
     * carries the app's own id.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function lookup(ServarrContext $context, string $term): Result
    {
        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/lookup?term=' . rawurlencode($term);
        // The manager asks its metadata service before it answers, so the read keeps the limit of any request.
        $rows = $this->getJsonList($context, $url, 'Error looking up ' . $term, timeoutSeconds: SettingsRegistry::HTTP_TIMEOUT_SECONDS);
        if ($rows === null) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer the lookup of ' . $term . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $records = [];
        foreach ($rows as $row) {
            if (is_array($row) && !array_is_list($row)) {
                /** @var array<string, mixed> $row */
                $records[] = $row;
            }
        }

        return Result::successWithArray($records, 'Looked up ' . $term . '.', LogLevel::Debug);
    }

    /**
     * Adds a record through `POST /{endpoint}` and answers the id the app gave it.
     *
     * A refusal is a failure whose message lists what the app refused.
     *
     * @param array<string, mixed> $record
     * @return Result<int>
     */
    public function create(ServarrContext $context, array $record): Result
    {
        $url = $context->getApiPrefix() . '/' . $context->getEndpoint();
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        $this->logger->debug('create: POST ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));

        // The Result below is the one line about a failed add, so the HTTP client logs none.
        $response = $this->httpClient->post($url, $headers, $record, ['log_failure' => false]);
        if ($response['status'] === 0) {
            [$failure, $line] = $this->failedRequest($context, 'POST', $url, $response);

            return Result::commandFailure($line)->withFailureReason($failure)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$response['ok']) {
            $refusals = array_map(static fn(ServarrValidationError $error): string => $error->message, ServarrValidationError::listFromBody($response['body']));
            $detail = $refusals !== []
                ? implode(' ', array_map(static fn(string $message): string => rtrim($message, '.') . '.', $refusals))
                : self::firstLine($response['body'], $url, $headers);

            return Result::commandFailure(sprintf('%s refused the add (HTTP %d): %s', LogText::name($context->getConnectionName()), $response['status'], $detail))
                ->withCategory(LogCategory::forClass(self::class));
        }

        $answered = Json::decodeArrayOrEmpty($response['body']);
        $id = array_is_list($answered) ? 0 : Cast::toInt($answered['id'] ?? 0);
        if ($id < 1) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' answered the add without an ID.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($id, 'Added ' . $context->getEndpoint() . ' ' . $id . '.', LogLevel::Debug);
    }
}
