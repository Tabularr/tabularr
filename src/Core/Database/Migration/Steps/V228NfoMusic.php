<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v227 to v228: what `album.nfo` and `artist.nfo` say beside what the tables hold already. No file of
 * music was read before, so every column arrives empty.
 */
final class V228NfoMusic implements MigrationStep
{
    public function targetVersion(): int
    {
        return 228;
    }

    public function describe(): string
    {
        return 'Keeping what NFO files of music say';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('nfo_titles', 'styles_json', 'TEXT');
        $ddl->addColumnIfMissing('nfo_people', 'join_kind', NfoSchema::JOIN_KIND);
        $ddl->addColumnIfMissing('nfo_people', 'is_winner', NfoSchema::PERSON_WINNER);
        foreach ([NfoSchema::RELEASE_INDEX, NfoSchema::PERSON_WINNER_INDEX] as $index) {
            /* sql-identifier: a constant of NfoSchema */
            if ($db->exec($index) === false) {
                return Result::databaseFailure('Could not index the NFO files of music: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('NFO files of music are kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
