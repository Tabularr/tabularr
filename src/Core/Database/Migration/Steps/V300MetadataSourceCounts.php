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
 * v299 to v300: adds `media_title_details.metadata_sources_json`, how many of a title's details each
 * source gave in its last merge, which the detail band's Metadata line and the Metadata Sources column
 * read.
 *
 * The column arrives empty. The step owes a merge of the library, which the next scan repays from the
 * rows the sources already wrote, with no request to any of them, so every title has its value. One
 * transaction covers both, so a failure changes nothing, and a second run finds the column and the
 * debt and adds nothing.
 */
final class V300MetadataSourceCounts implements MigrationStep
{
    public function targetVersion(): int
    {
        return 300;
    }

    public function describe(): string
    {
        return 'Adding the sources each title\'s details came from';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $added = $ddl->addColumnIfMissing('media_title_details', 'metadata_sources_json', 'TEXT');
        $owed = $added && $db->exec(
            "INSERT INTO scan_owed_merges (job_id, owed_at)
             SELECT 0, strftime('%Y-%m-%d %H:%M:%S', 'now')
              WHERE EXISTS (SELECT 1 FROM media_titles)
             ON CONFLICT (job_id) DO NOTHING",
        ) !== false;
        if (!$owed) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not add the sources of each title\'s details: ' . $error)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the sources of each title\'s details: ' . $message)->withCategory($category);
        }

        return Result::success('The sources of each title\'s details added.', LogLevel::Debug)->withCategory($category);
    }
}
