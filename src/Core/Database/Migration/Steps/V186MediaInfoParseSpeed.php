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
 * v185 to v186: a MediaInfo row records the level mediainfo read the file at.
 *
 * Every row mediainfo wrote before this step was read at mediainfo's default, so it is
 * stamped `0.5`. A row ffprobe wrote carries ffprobe's version and stays null, and so does a
 * row with no version, which no reader described.
 */
final class V186MediaInfoParseSpeed implements MigrationStep
{
    public function targetVersion(): int
    {
        return 186;
    }

    public function describe(): string
    {
        return 'Recording the level mediainfo read each file at';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediainfo_general_tracks', 'parse_speed', CurrentSchema::MEDIAINFO_PARSE_SPEED);

        $statement = $db->prepare(
            "UPDATE mediainfo_general_tracks SET parse_speed = :speed
              WHERE parse_speed IS NULL
                AND mediainfo_version IS NOT NULL
                AND mediainfo_version NOT LIKE 'ffprobe%'",
        );
        if ($statement === false) {
            return Result::databaseFailure('Failed preparing the parse speed stamp: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        // The value of `MediaInfoParseSpeed::Standard` on the day of this step, which never changes.
        $statement->bindValue(':speed', '0.5', SQLITE3_TEXT);
        if ($statement->execute() === false) {
            return Result::databaseFailure('Failed stamping the MediaInfo parse speed: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('MediaInfo parse speed recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
