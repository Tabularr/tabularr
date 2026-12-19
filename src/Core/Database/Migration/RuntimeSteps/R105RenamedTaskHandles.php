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
 * Gives an event the handle its task took when the main database's step of the same release renamed
 * it, so the Events page shows the events from before the rename under the source the new ones
 * carry. Lock Titles and Summaries and Unlock Titles and Summaries name Media Servers since
 * V310EpisodeOrderGroupRules, and Set Episode Order names them in the same release. An event's
 * message stays as it was written.
 */
final class R105RenamedTaskHandles implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    public const array HANDLES = [
        'lock-titles-and-summaries-in-plex'   => 'lock-titles-and-summaries-in-media-servers',
        'unlock-titles-and-summaries-in-plex' => 'unlock-titles-and-summaries-in-media-servers',
        // Set Episode Order sets the order Jellyfin and Emby show as well as Plex's.
        'set-episode-order-in-plex'           => 'set-episode-order-in-media-servers',
    ];

    public function targetVersion(): int
    {
        return 105;
    }

    public function describe(): string
    {
        return 'Renaming the source of the events the renamed tasks wrote under their former handles';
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
