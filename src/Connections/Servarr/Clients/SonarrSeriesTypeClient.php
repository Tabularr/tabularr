<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\Model\SonarrSeriesType;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\JsonArrayStream;

/**
 * Reads the type of every series of one Sonarr from `GET /api/v3/series`.
 *
 * The answer holds each series whole, so it is read one series at a time off a stream, and only the
 * ID and the type of each are kept.
 */
class SonarrSeriesTypeClient extends AbstractServarrClient
{
    /** @return Result<array<int, SonarrSeriesType>> Each type by the ID of its series in Sonarr. */
    public function fetchAll(ServarrContext $context): Result
    {
        $failure = ConnectionFailure::Unreadable;
        $stream = $this->getJsonBodyStream(
            $context,
            $context->getApiPrefix() . '/' . $context->getEndpoint(),
            'Error fetching the types of the series',
            onFailure: static function (ConnectionFailure $kind) use (&$failure): void {
                $failure = $kind;
            },
        );
        // The request's failure is logged once where it happened, so the Result for it is a debug line.
        if ($stream === null) {
            return self::notRead($context, $failure);
        }
        $types = [];
        $series = new JsonArrayStream();
        foreach ($series->elements($stream) as $item) {
            $id = is_array($item) ? Cast::toInt($item['id'] ?? 0) : 0;
            $type = is_array($item) ? SonarrSeriesType::of($item['seriesType'] ?? null) : null;
            if ($id > 0 && $type !== null) {
                $types[$id] = $type;
            }
        }
        fclose($stream);
        if ($series->getError() !== null) {
            $this->logger->error('Error fetching the types of the series: ' . $series->getError(), LogCategory::forClass(self::class));
            $this->fetchFailures->recordFailure();

            return self::notRead($context, ConnectionFailure::Unreadable);
        }

        return Result::successWithArray($types, 'Read the types of the series.', LogLevel::Debug);
    }

    /** @return Result<array<int, SonarrSeriesType>> */
    private static function notRead(ServarrContext $context, ConnectionFailure $failure): Result
    {
        /** @var Result<array<int, SonarrSeriesType>> */
        return Result::dependencyFailure('Could not read the types of the series from ' . LogText::name($context->getConnectionName()) . '.', LogLevel::Debug)
            ->withFailureReason($failure)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
