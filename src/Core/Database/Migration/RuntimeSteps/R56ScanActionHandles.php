<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Gives an event the renamed task's handle, so the Events page shows the events from before the
 * rename under the source the new ones carry. An event's message stays as it was written.
 */
final class R56ScanActionHandles implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    private const array HANDLES = [
        'rescan-in-media-manager'    => 'ask-connections-to-rescan',
        'rescan-in-media-servers'    => 'ask-connections-to-rescan',
        'update-from-media-managers' => 'get-latest-from-media-managers',
        'update-from-plex'           => 'get-latest-from-plex',
        'update-from-jellyfin'       => 'get-latest-from-jellyfin',
        'update-from-emby'           => 'get-latest-from-emby',
        'update-from-tmdb'           => 'get-latest-from-tmdb',
        'update-from-thetvdb'        => 'get-latest-from-thetvdb',
        'update-mediainfo'           => 're-read-mediainfo',
    ];

    public function targetVersion(): int
    {
        return 56;
    }

    public function describe(): string
    {
        return 'Renaming the sources of the events the renamed tasks wrote';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'events', 'source_tag')) {
            return Result::success('There is no event source to rename.', LogLevel::Debug)->withCategory($category);
        }
        $statement = $main->prepare('UPDATE "runtime"."events" SET source_tag = :new WHERE source_tag = :old');
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the event source rename: ' . $main->lastErrorMsg())->withCategory($category);
        }
        foreach (self::HANDLES as $old => $new) {
            $statement->reset();
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $message = $main->lastErrorMsg();
                $statement->close();

                return Result::databaseFailure('Could not rename the event source ' . $old . ': ' . $message)->withCategory($category);
            }
        }
        $statement->close();

        return Result::success('Renamed the event sources of the renamed tasks.', LogLevel::Debug)->withCategory($category);
    }
}
