<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v321 to v322: each episode match keeps, in `metadataprovider_entry_matches.set_aside_answer_json`,
 * a person's answer for a file that Sonarr manages, because such a file is on the episode Sonarr has
 * it on and the answer counts for nothing while Sonarr lists the file, but it stays, so it counts
 * again once Sonarr no longer lists the file.
 *
 * The column starts empty and the step changes no row: the next build of a series' episode map sets
 * aside the answers of the files Sonarr manages. One transaction covers it, so a failure changes
 * nothing, and a second run finds the column and adds nothing.
 */
final class V322SetAsideEpisodeAnswers implements MigrationStep
{
    public function targetVersion(): int
    {
        return 322;
    }

    public function describe(): string
    {
        return 'Keeping the episode a person chose for a file Sonarr manages beside the episode Sonarr has it on';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if (!$ddl->addColumnIfMissing('metadataprovider_entry_matches', 'set_aside_answer_json', CurrentSchema::SET_ASIDE_ANSWER)) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not add set_aside_answer_json to the episode matches: ' . $error)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the set aside answers of the episode matches: ' . $message)->withCategory($category);
        }

        return Result::success('The episode matches keep the answers that Sonarr\'s placement sets aside.', LogLevel::Debug)->withCategory($category);
    }
}
