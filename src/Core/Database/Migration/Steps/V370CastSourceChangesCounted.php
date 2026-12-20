<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v369 to v370: counts the changes of Metadata Priority and of the source a person put first for a title.
 *
 * Both decide whose cast a title shows, which People Count, Distinct Role Count, and Credited People
 * count, and a stored count is dropped only when a table it read is counted. One transaction covers the
 * step, so a failure changes nothing, and a second run changes nothing more.
 */
final class V370CastSourceChangesCounted implements MigrationStep
{
    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so a
     * later change to that list is made by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>, inserts: bool, changed: bool, only?: array{string, string}}>
     */
    private const array TABLES = [
        'app_settings' => ['columns' => ['setting_key', 'setting_value', 'deleted_at'], 'inserts' => true, 'changed' => true, 'only' => ['setting_key', 'metadata.source_precedence']],
        'media_title_metadata_choices' => ['columns' => ['media_title_id', 'first_source'], 'inserts' => true, 'changed' => true],
    ];

    public function targetVersion(): int
    {
        return 370;
    }

    public function describe(): string
    {
        return 'Counting the changes that decide whose cast a title shows';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure("Could not begin counting the changes of the cast's source: " . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its SQL from constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure("Could not count the changes of the cast's source: " . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure("Could not count the changes of the cast's source: " . $error)->withCategory($category);
        }

        return Result::success("The changes of the cast's source are counted.", LogLevel::Debug)->withCategory($category);
    }
}
