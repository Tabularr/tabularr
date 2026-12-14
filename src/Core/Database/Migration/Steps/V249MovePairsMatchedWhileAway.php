<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v248 to v249: a pair of Moved Titles records in `media_title_move_pairs.matched_while_away`
 * that a scan matched every file of the old title to a file of the new one while the old
 * title's storage listed nothing, so the pair is offered after the old library path is removed
 * although the new title was found before that removal.
 *
 * Every existing pair keeps 0, because no scan recorded such a match before, so each is offered
 * or not as it was. Nothing a person made changes.
 */
final class V249MovePairsMatchedWhileAway implements MigrationStep
{
    /** The type of `matched_while_away`, copied from CurrentSchema when the step shipped. */
    private const string MATCHED_WHILE_AWAY = 'INTEGER NOT NULL DEFAULT 0';

    public function targetVersion(): int
    {
        return 249;
    }

    public function describe(): string
    {
        return 'Recording which pairs of Moved Titles a scan matched file by file while the old folder listed nothing';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing('media_title_move_pairs', 'matched_while_away', self::MATCHED_WHILE_AWAY)) {
            return Result::databaseFailure('Could not add media_title_move_pairs.matched_while_away: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Column ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
