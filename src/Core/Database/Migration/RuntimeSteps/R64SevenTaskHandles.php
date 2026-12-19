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
 * Gives an event the handle its task took when seven system tasks were renamed, so the Events page
 * shows the events from before the rename under the source the new ones carry. An event's message
 * stays as it was written.
 */
final class R64SevenTaskHandles implements RuntimeMigrationStep
{
    /** @var array<string, string> */
    public const array HANDLES = [
        'system-maintenance'           => 'prune-history-and-logs',
        'rebuild-canonical-metadata'   => 'rebuild-title-metadata',
        'media-server-follow-up-reads' => 'finish-media-server-reads',
        'restore-completion'           => 'finish-restores',
        'upgrade-replacement-cleanup'  => 'clean-up-after-upgrades',
        'measure-directory-sizes'      => 'measure-folder-sizes',
        'record-trash-volumes'         => 'find-trash-folders',
    ];

    public function targetVersion(): int
    {
        return 64;
    }

    public function describe(): string
    {
        return 'Renaming the sources of the events seven system tasks wrote under their former handles';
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

        return Result::success('Renamed the event sources of the seven renamed tasks.', LogLevel::Debug)->withCategory($category);
    }
}
