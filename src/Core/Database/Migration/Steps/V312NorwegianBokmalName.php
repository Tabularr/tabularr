<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v311 to v312: every stored "Norwegian Bokmal" is spelled "Norwegian Bokmål", the name
 * `LanguageUtils` gives the language since it took its ring, so a filter's value list offers one
 * spelling and a filter on it finds every title, where a title stored before kept the old name
 * until Scan & Update fetched it again.
 *
 * The step rewrites each column that holds a language's name rather than its code: a title's
 * original language in `media_title_details`, `mediamanager_titles`, and `metadataprovider_titles`,
 * a media manager's metadata language, the language of an alternate title in `media_title_names`,
 * and a media manager's file languages, a JSON list of names in `mediamanager_files`. The columns
 * of track languages hold what the file's own tags say, and the runtime database's match
 * candidates hold codes, so neither is changed.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds no old name
 * left and changes nothing.
 */
final class V312NorwegianBokmalName implements MigrationStep
{
    /** The name before this version. */
    public const string OLD_NAME = 'Norwegian Bokmal';

    /** The name from this version, `LanguageUtils`' name for `NB` when the step shipped. */
    public const string NEW_NAME = 'Norwegian Bokmål';

    /**
     * Each table and column that holds a language's name.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const array NAME_COLUMNS = [
        ['media_title_details', 'original_language'],
        ['mediamanager_titles', 'original_language'],
        ['mediamanager_titles', 'metadata_language'],
        ['metadataprovider_titles', 'original_language'],
        ['media_title_names', 'language'],
    ];

    public function targetVersion(): int
    {
        return 312;
    }

    public function describe(): string
    {
        return 'Spelling every stored Norwegian Bokmal as Norwegian Bokmål';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $names = [':new' => [self::NEW_NAME, SQLITE3_TEXT], ':old' => [self::OLD_NAME, SQLITE3_TEXT]];
        foreach (self::NAME_COLUMNS as [$table, $column]) {
            if (!$ddl->columnExists($table, $column)) {
                continue;
            }
            /* sql-identifier: a table and column of NAME_COLUMNS */
            $done = $runner->execute("UPDATE {$table} SET {$column} = :new WHERE {$column} = :old", $names, 'Spell Norwegian Bokmål in ' . $table, $category);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
        }
        if ($ddl->columnExists('mediamanager_files', 'languages_json')) {
            // The list is JSON of names, stored with its characters unescaped, so each name is a
            // quoted string inside it and the quotes keep a longer name from matching.
            $done = $runner->execute(
                'UPDATE mediamanager_files SET languages_json = REPLACE(languages_json, :oldQuoted, :newQuoted) WHERE INSTR(languages_json, :oldQuoted) > 0',
                [':oldQuoted' => ['"' . self::OLD_NAME . '"', SQLITE3_TEXT], ':newQuoted' => ['"' . self::NEW_NAME . '"', SQLITE3_TEXT]],
                'Spell Norwegian Bokmål in mediamanager_files',
                $category,
            );
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Every stored Norwegian Bokmal is spelled Norwegian Bokmål.', LogLevel::Debug)->withCategory($category);
    }
}
