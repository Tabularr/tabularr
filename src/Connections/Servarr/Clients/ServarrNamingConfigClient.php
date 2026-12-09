<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use JsonException;

/**
 * Reads Sonarr/Radarr's naming config (`GET /api/v3/config/naming`).
 */
class ServarrNamingConfigClient extends AbstractServarrClient
{
    /**
     * @return Result<ServarrNamingConfig>
     */
    public function fetch(ServarrContext $context): Result
    {
        $url = $context->getApiPrefix() . '/config/naming';
        $body = $this->fetchRawJsonBody($context, $url, 'Error fetching naming config');
        if ($body instanceof ConnectionFailure) {
            return Result::commandFailure(
                'Could not read naming config from '
                . LogText::name($context->getConnectionName()) . ' (' . UrlRedactor::redact($url) . ').',
            )->withFailureReason($body)->withCategory(LogCategory::forClass(self::class));
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logger->logThrowable($e);
            return Result::invalidJsonFailure(
                'Naming config from '
                . LogText::name($context->getConnectionName()) . ' was not valid JSON.',
            )->withFailureReason(ConnectionFailure::Unreadable)->withCategory(LogCategory::forClass(self::class));
        }

        if (!is_array($decoded)) {
            return Result::commandFailure(
                'Naming config from '
                . LogText::name($context->getConnectionName()) . ' was not a JSON object.',
            )->withFailureReason(ConnectionFailure::Unreadable)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new ServarrNamingConfig(
            type: $context->getType(),
            connectionName: $context->getConnectionName(),
            standardEpisodeFormat: Cast::toString($decoded['standardEpisodeFormat'] ?? ''),
            dailyEpisodeFormat: Cast::toString($decoded['dailyEpisodeFormat'] ?? ''),
            animeEpisodeFormat: Cast::toString($decoded['animeEpisodeFormat'] ?? ''),
            standardMovieFormat: Cast::toString($decoded['standardMovieFormat'] ?? ''),
        ));
    }
}
