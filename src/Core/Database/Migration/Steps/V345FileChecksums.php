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
 * v344 to v345: creates `media_file_checksums`, the checksum Record File Checksums reads from
 * each file with the size and modified time the file had then, which Check Files Against
 * Checksums compares a later read with.
 *
 * The table starts empty, because a checksum is only worth keeping from a read of the file, and
 * nothing else of the database changes. See CurrentSchema::mediaFileChecksumsDdl().
 */
final class V345FileChecksums implements MigrationStep
{
    /** The table as this step made it. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS media_file_checksums (
    media_file_id INTEGER PRIMARY KEY,
    kind          TEXT    NOT NULL,
    checksum      TEXT    NOT NULL,
    file_size     INTEGER NOT NULL,
    file_mtime    INTEGER NOT NULL,
    recorded_at   TEXT    NOT NULL,
    checked_at    TEXT,
    FOREIGN KEY (media_file_id) REFERENCES media_files(id)
)
SQL;

    public function targetVersion(): int
    {
        return 345;
    }

    public function describe(): string
    {
        return 'Making the table that keeps the checksums of files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec(self::TABLE)) {
            return Result::databaseFailure('Could not create the file checksum table: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('The file checksum table is ensured.', LogLevel::Debug)->withCategory($category);
    }
}
