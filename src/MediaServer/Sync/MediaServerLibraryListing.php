<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * The check every media server's list of libraries passes before a sync reads it. A library of a
 * kind Tabularr reads that comes with no ID cannot be walked, searched, or told apart from the
 * others, so the list counts as a failed page, which keeps every first-fill record of the server
 * as it was, as docs/LIBRARY_SCAN_CONTRACT.md "A connection added after a library's first scan"
 * says of a failed list of libraries. Jellyfin 12.4 listed every library with no ID on guest 676
 * of FABLE-SCAN, and a scan then read nothing from it and still recorded every library as filled.
 * A library of a kind Tabularr does not read, such as photos, is passed over with or without an ID.
 */
final class MediaServerLibraryListing
{
    /**
     * The libraries, or a failure that names the server and each library of a kind Tabularr reads
     * that came with no ID.
     *
     * @param list<MediaServerLibrary> $libraries
     * @return Result<list<MediaServerLibrary>>
     */
    public static function identified(MediaServerSyncRun $run, array $libraries, string $message): Result
    {
        $unidentified = array_values(array_filter(
            $libraries,
            static fn(MediaServerLibrary $library): bool => $library->id === '' && $library->kind !== null,
        ));
        if ($unidentified === []) {
            return Result::successWithArray($libraries, $message, LogLevel::Debug);
        }
        $names = array_map(static fn(MediaServerLibrary $library): string => '"' . $library->name . '"', $unidentified);

        return Result::unexpectedValueFailure(sprintf(
            '%s listed %s with no ID: %s. Tabularr cannot read a library that has no ID, so it counts this list of libraries as unfinished, and it reads that server again at the next scan.',
            ConnectionTypeCatalog::displayName($run->connection->name, $run->connection->type),
            CountFormatter::withNoun(count($unidentified), 'library', 'libraries'),
            implode(', ', array_map(LogText::name(...), $names)),
        ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
