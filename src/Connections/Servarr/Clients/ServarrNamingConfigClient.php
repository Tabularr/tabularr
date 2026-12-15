<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\Model\NamingFormat;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrNamingConfig;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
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
        // The request's failure is logged once where it happened, so the Result for it is a
        // debug line and the Events page shows one row for the request.
        if ($body instanceof ConnectionFailure) {
            return $this->unreadConfig($context, $url, $body);
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logger->error(ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), $e->getMessage()), LogCategory::forClass(self::class));
            $this->fetchFailures->recordFailure();

            return Result::invalidJsonFailure(self::unreadMessage($context, UrlRedactor::redact($url)), LogLevel::Debug)
                ->withFailureReason(ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!is_array($decoded)) {
            return $this->unreadConfig($context, $url, $this->unreadable($context, $url, 'the answer was not a JSON object'));
        }

        return Result::successWithObject(new ServarrNamingConfig(
            type: $context->getType(),
            connectionName: $context->getConnectionName(),
            standardEpisodeFormat: Cast::toString($decoded['standardEpisodeFormat'] ?? ''),
            dailyEpisodeFormat: Cast::toString($decoded['dailyEpisodeFormat'] ?? ''),
            animeEpisodeFormat: Cast::toString($decoded['animeEpisodeFormat'] ?? ''),
            standardMovieFormat: Cast::toString($decoded['standardMovieFormat'] ?? ''),
            folderFormats: self::folderFormats($decoded),
            renames: is_bool($decoded['renameEpisodes'] ?? $decoded['renameMovies'] ?? null) ? (bool) ($decoded['renameEpisodes'] ?? $decoded['renameMovies']) : null,
        ));
    }

    /**
     * The folder formats of the answer by their field, such as `seriesFolderFormat`, each that the
     * answer holds.
     *
     * @param array<mixed> $decoded
     * @return array<string, string>
     */
    private static function folderFormats(array $decoded): array
    {
        $formats = [];
        foreach (NamingFormat::cases() as $format) {
            if ($format->namesAFolder() && array_key_exists($format->apiField(), $decoded)) {
                $formats[$format->apiField()] = Cast::toString($decoded[$format->apiField()]);
            }
        }

        return $formats;
    }

    /**
     * The failure of a naming config read whose request was logged already, as a debug line.
     *
     * @return Result<ServarrNamingConfig>
     */
    private function unreadConfig(ServarrContext $context, string $url, ConnectionFailure $failure): Result
    {
        return Result::commandFailure(self::unreadMessage($context, UrlRedactor::redact($url)), LogLevel::Debug)
            ->withFailureReason($failure)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The debug line for a naming config read that failed, from the read's address with its credentials taken out. */
    private static function unreadMessage(ServarrContext $context, string $redactedUrl): string
    {
        return 'Could not read naming config from ' . LogText::name($context->getConnectionName()) . ' (' . $redactedUrl . ').';
    }
}
