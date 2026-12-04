<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrHistoryImports;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;

/**
 * Reads the recent history of one Sonarr, Radarr or Lidarr connection, so a scan can take a new
 * title's id from the record of the import that wrote its files before it downloads the
 * connection's whole catalog.
 *
 * The history is read one page of {@see SettingsRegistry::SERVARR_HISTORY_LOOKUP_PAGE_SIZE}
 * records at a time, newest first, and only while a new folder the scan asks about is not named
 * yet, because Sonarr 4 builds a whole day of 100,000 imports for about 75 seconds before it
 * sends a byte, while a page of its 5,000 newest records arrives in about 5 seconds. The reading
 * stops at a record older than {@see SettingsRegistry::SERVARR_HISTORY_LOOKUP_SECONDS}, at the
 * last page, at a page that fails, or after
 * {@see SettingsRegistry::SERVARR_HISTORY_LOOKUP_MAX_RECORDS} records, and a title the pages read
 * do not name keeps the catalog lookup. Get Recent Changes from Managers and Servers reads the
 * history since its last run with `GET /history/since` instead, because it needs every record.
 */
class ServarrHistoryLookup
{
    public function __construct(
        private readonly ServarrHistoryClient $client,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The ids the connection's recent history names under each folder, read a page at a time as
     * a caller asks about folders the pages read so far do not name.
     */
    public function recentImports(ServarrContext $context): ServarrHistoryImports
    {
        $since = time() - SettingsRegistry::SERVARR_HISTORY_LOOKUP_SECONDS;
        $itemIdField = $context->getEndpoint() . 'Id';
        $page = 0;
        $recordsRead = 0;

        return ServarrHistoryImports::paged($itemIdField, function (ServarrHistoryImports $into) use ($context, $since, $itemIdField, &$page, &$recordsRead): bool {
            $page++;
            // Each record is indexed as it arrives and then let go, and a page's folders join
            // the index only once the page arrived whole, because the records before a failure
            // say nothing of the records after it.
            $onPage = ServarrHistoryImports::indexing($itemIdField);
            $reachedOlder = false;
            $read = $this->client->eachOnPage(
                $context,
                $page,
                SettingsRegistry::SERVARR_HISTORY_LOOKUP_PAGE_SIZE,
                static function (array $record) use ($onPage, $since, &$reachedOlder): void {
                    if (self::isOlderThan($record, $since)) {
                        $reachedOlder = true;

                        return;
                    }
                    $onPage->add($record);
                },
                SettingsRegistry::SERVARR_HISTORY_LOOKUP_MAX_BYTES,
            );
            if ($read->isFailure()) {
                $this->logger->verbose(sprintf(
                    'Page %d of the history of %s could not be read, so its new titles that the pages before it do not name are looked up in its catalog.',
                    $page,
                    self::connectionName($context),
                ), LogCategory::forClass(self::class));

                return false;
            }
            $into->absorb($onPage);
            $recordsRead += $read->getValue();
            $this->logger->verbose(sprintf(
                'Read page %d of the history of %s, %s in all, to find new titles without its catalog.',
                $page,
                self::connectionName($context),
                CountFormatter::withNoun($recordsRead, 'record', 'records'),
            ), LogCategory::forClass(self::class));

            return !$reachedOlder
                && $read->getValue() >= SettingsRegistry::SERVARR_HISTORY_LOOKUP_PAGE_SIZE
                && $recordsRead < SettingsRegistry::SERVARR_HISTORY_LOOKUP_MAX_RECORDS;
        });
    }

    /**
     * Whether a record is older than `$since`. A record without a date the parser reads is taken
     * as recent, so it is indexed rather than ending the reading.
     *
     * @param array<array-key, mixed> $record
     */
    private static function isOlderThan(array $record, int $since): bool
    {
        $date = $record['date'] ?? null;
        $time = is_string($date) ? strtotime($date) : false;

        return $time !== false && $time < $since;
    }

    /** The connection's own name, or its type when it has none. */
    private static function connectionName(ServarrContext $context): string
    {
        return $context->getConnectionName() !== '' ? $context->getConnectionName() : ucfirst($context->getType());
    }
}
