<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Cleanup\TrashLocations;
use App\Library\Files\TrashCopyRepository;
use App\Tasks\TrackEdit\TrackRevertRepository;

/**
 * Builds the two trash record repositories on a fixture's main database, creating their tables
 * when the fixture's schema is hand-written rather than migrated.
 */
final class TrashRecordRepositoryFactory
{
    public static function trashCopies(MainDatabase $main, TrashLocations $locations, LoggerInterface $logger): TrashCopyRepository
    {
        $main->getDb()->exec(CurrentSchema::taskTrashCopiesDdl());

        return new TrashCopyRepository($main, new SqliteRunnerFactory(), $locations, $logger);
    }

    public static function trackReverts(MainDatabase $main, LoggerInterface $logger): TrackRevertRepository
    {
        $main->getDb()->exec(CurrentSchema::taskTrackRevertsDdl());

        return new TrackRevertRepository($main, new SqliteRunnerFactory(), $logger);
    }
}
