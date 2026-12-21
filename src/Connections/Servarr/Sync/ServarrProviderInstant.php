<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Services\ServarrSyncService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DbClock;

/**
 * Converts an instant a media manager sends, normally ISO-8601 with a `Z`, to the database's
 * canonical naive-UTC form. A malformed value is left out and logged rather than put a second
 * shape into a sortable datetime column.
 */
final class ServarrProviderInstant
{
    public static function normalize(LoggerInterface $logger, ?string $value, string $field): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $timestamp = DbClock::parse($value);
        if ($timestamp === null) {
            $logger->warning(sprintf(
                'Ignoring invalid %s timestamp: %s',
                $field,
                $value,
            ), LogCategory::forClass(ServarrSyncService::class));
            return null;
        }

        return DbClock::fromTimestamp($timestamp);
    }
}
