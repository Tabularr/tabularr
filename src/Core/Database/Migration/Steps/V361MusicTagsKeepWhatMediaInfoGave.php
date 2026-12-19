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
 * v360 to v361: a song's music row keeps the music tags MediaInfo gave in `given_json`, so the music
 * values Tabularr works out of them are part of {@see \App\MediaInfo\MediaInfoDerivation}, and a fix of
 * their rule is a new version that the background runner's MediaInfoDerivationDuty works out for
 * every stored song without a read.
 *
 * A row stored before holds no tags MediaInfo gave, so the duty works its values out from the values
 * it holds, as it does for the other values of a file read before Tabularr kept MediaInfo's own. The
 * column is added and nothing else is written, so the step takes as long on a large library as on a
 * small one, and a second run finds the column and changes nothing.
 */
final class V361MusicTagsKeepWhatMediaInfoGave implements MigrationStep
{
    public function targetVersion(): int
    {
        return 361;
    }

    public function describe(): string
    {
        return 'Keeping the music tags MediaInfo gave beside the values Tabularr works out of them';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($ddl->columnExists('mediainfo_music_tags', 'given_json')) {
            return Result::success('The music rows keep the tags MediaInfo gave already.', LogLevel::Debug)->withCategory($category);
        }
        if ($db->exec('ALTER TABLE mediainfo_music_tags ADD COLUMN given_json TEXT') === false) {
            return Result::databaseFailure('Could not keep the music tags MediaInfo gave: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The music rows keep the tags MediaInfo gave.', LogLevel::Debug)->withCategory($category);
    }
}
