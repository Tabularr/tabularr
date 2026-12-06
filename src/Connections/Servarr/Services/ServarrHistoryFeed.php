<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Models\ServarrHistoryRecord;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeFeed;
use App\Library\RecentChanges\ConnectionChangePage;
use App\Library\RecentChanges\ConnectionChangeQuery;

/**
 * The change feed of Sonarr, Radarr and Lidarr, read from their history.
 *
 * Every record is a change keyed by its id, with the files {@see ServarrHistoryRecord} reads
 * from it. A grab or a failed download names no library file, so it moves the cursor and
 * reads nothing.
 */
final class ServarrHistoryFeed implements ConnectionChangeFeed
{
    /** @param int $readLimitSeconds how long the read of the history may take, which a test sets low */
    public function __construct(
        private readonly ServarrConnectionContextFactory $contextFactory,
        private readonly ServarrHistoryClient $client,
        private readonly int $readLimitSeconds = SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function changesSince(Connection $connection, ConnectionChangeQuery $query): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' has no address to read its history from.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        // The history since the last read is asked for whole, because a media manager takes only
        // the moment to start from, so a read that fails keeps that moment and every later run
        // asks for the same records and more. Each record is therefore turned into its change as
        // it arrives, the answer may be of any size, and the read may take as long as the read of
        // one connection may. A read that runs out of that time fails with the reason
        // TransferFailure::TimeLimit, which tells Get Recent Changes that asking again takes as long.
        $changes = [];
        $read = $this->client->eachSince(
            $context,
            $query->since,
            static function (array $record) use (&$changes): void {
                $change = self::change($record);
                if ($change !== null) {
                    $changes[] = $change;
                }
            },
            timeoutSeconds: $this->readLimitSeconds,
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithObject(new ConnectionChangePage($changes), 'History read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<array-key, mixed> $record */
    private static function change(array $record): ?ConnectionChange
    {
        $id = Cast::toInt($record['id'] ?? 0);
        if ($id < 1) {
            return null;
        }

        return new ConnectionChange(
            (string) $id,
            DbClock::parse(Cast::toString($record['date'] ?? '')),
            ServarrHistoryRecord::presentPaths($record),
            ServarrHistoryRecord::gonePaths($record),
        );
    }
}
