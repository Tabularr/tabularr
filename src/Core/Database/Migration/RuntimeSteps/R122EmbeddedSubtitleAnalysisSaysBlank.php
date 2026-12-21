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
use App\Core\Utils\CountFormatter;

/**
 * Renames `placeholder` to `blank` in every embedded subtitle analysis an earlier version saved,
 * because an analysis now says whether its track is blank, and one without `blank` is read as no
 * analysis at all. The Track Editor would then call each track an earlier version read a track
 * that could not be read, since the extracted text behind the analysis is already gone. An earlier
 * version set `placeholder` only for a track holding Tabularr's own blank cue exactly, so a track
 * that is blank in another way keeps saying it is not blank until its file changes and it is read
 * again.
 */
final class R122EmbeddedSubtitleAnalysisSaysBlank implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 122;
    }

    public function describe(): string
    {
        return 'Naming the blank subtitle tracks in each saved embedded subtitle analysis';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'cache_embedded_subtitle_analyses', 'payload_json')) {
            return Result::success('There is no saved embedded subtitle analysis.', LogLevel::Debug)->withCategory($category);
        }
        // One statement, so an analysis is either renamed or left as it was. A payload json_valid()
        // refuses stays, and reading it is a cache miss as before.
        $renamed = $main->exec(
            "UPDATE \"runtime\".\"cache_embedded_subtitle_analyses\"
                SET payload_json = json_set(json_remove(payload_json, '$.placeholder'), '$.blank',
                    json(CASE WHEN json_extract(payload_json, '$.placeholder') = 1 THEN 'true' ELSE 'false' END))
              WHERE json_valid(payload_json) AND json_type(payload_json, '$.blank') IS NULL",
        );
        if (!$renamed) {
            return Result::databaseFailure('Could not name the blank tracks in each saved embedded subtitle analysis: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Each saved embedded subtitle analysis now says whether its tracks are blank, in ' . CountFormatter::withNoun($main->changes(), 'changed row', 'changed rows') . '.', LogLevel::Info)->withCategory($category);
    }
}
