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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v323 to v324: every task option whose default keeps or works on English tracks lists `enm`
 * beside `en`, because some release writers tag English tracks `enm`, the ISO 639-2 code of
 * Middle English, and Tabularr never reads that tag as `en`. Remove Subtitles in Other Languages
 * and Remove Audio in Other Languages keep `en`, `enm`, and `mul`, Subtitle Languages to Clean is
 * `en`, `enm`, and `und`, and the track languages of Convert Embedded ASS to SRT, Convert Embedded
 * VTT to SRT, Extract Subtitles, and Trim Subtitles to Video Duration are `en` and `enm`.
 *
 * A preset, a schedule, and a run still waiting in the queue that hold one of the old defaults
 * take the new one, and so does the preset a waiting run kept, because the panel stores every
 * value it shows, so a stored list of exactly an old default's languages, in any order and in any
 * capitals, is the default a person left as it was. Any other list is one a person chose and
 * stays, and so does a list that already holds `enm`. A run that started or finished keeps the
 * list it ran with, so its Run Info still says what it used.
 *
 * One transaction covers it all, so a failure changes nothing, and a second run finds no old
 * default left and changes nothing.
 */
final class V324EnglishDefaultsKeepEnm implements MigrationStep
{
    /**
     * Each task's options whose default moved, by task key, with the default before this version
     * and the default from it. The keys name Remove Subtitles in Other Languages, Remove Audio in
     * Other Languages, Convert Embedded ASS to SRT, Convert Embedded VTT to SRT, Extract Subtitles,
     * Trim Subtitles to Video Duration, Clean Embedded Subtitles, Clean Subtitle Files, Embed
     * Subtitles, Fix Subtitle Files, Fix Embedded Subtitles, Cover Burned-In Subtitles, and Add SRT
     * Track from ASS or VTT, in that order. Fix Embedded Subtitles and Cover Burned-In Subtitles take
     * Fix Subtitle Files' defaults, so they hold its cleaning list, and Add SRT Track from ASS or VTT
     * takes Convert Embedded ASS to SRT's.
     *
     * @var array<string, array<string, array{old: list<string>, new: list<string>}>>
     */
    public const array DEFAULT_LISTS = [
        '5cf91dee' => ['languages_to_keep' => self::KEEP],
        '3bb18fdb' => ['languages_to_keep' => self::KEEP],
        '5ae46524' => ['languages' => self::TRACKS, 'cleaning_languages' => self::CLEANING],
        '4f522198' => ['languages' => self::TRACKS, 'cleaning_languages' => self::CLEANING],
        'df956d14' => ['languages' => self::TRACKS, 'cleaning_languages' => self::CLEANING],
        'bc92b037' => ['languages' => self::TRACKS],
        'd306d14d' => ['cleaning_languages' => self::CLEANING],
        '4b48ea81' => ['cleaning_languages' => self::CLEANING],
        '22da6dcb' => ['cleaning_languages' => self::CLEANING],
        'dca621c0' => ['cleaning_languages' => self::CLEANING],
        '2b024fe0' => ['cleaning_languages' => self::CLEANING],
        '47b73511' => ['cleaning_languages' => self::CLEANING],
        'b8e4abd5' => ['languages' => self::TRACKS, 'cleaning_languages' => self::CLEANING],
    ];

    /** The languages a removal task keeps. */
    private const array KEEP = ['old' => ['en', 'mul'], 'new' => ['en', 'enm', 'mul']];

    /** The subtitle tracks a conversion, an extraction, or a trim works on. */
    private const array TRACKS = ['old' => ['en'], 'new' => ['en', 'enm']];

    /** The subtitles a task cleans. */
    private const array CLEANING = ['old' => ['en', 'und'], 'new' => ['en', 'enm', 'und']];

    /**
     * Each table that stores a task's options in `options_json`, with the rows of it that a later
     * run reads: every preset and schedule, and a run, or the preset it kept, only while the run
     * waits in the queue.
     */
    private const array OPTION_TABLES = [
        'task_presets'         => '1',
        'schedules'            => '1',
        'jobs'                 => "status = 'queued'",
        'job_preset_snapshots' => "job_id IN (SELECT id FROM jobs WHERE status = 'queued')",
    ];

    public function targetVersion(): int
    {
        return 324;
    }

    public function describe(): string
    {
        return 'Adding enm, Middle English, beside en to a saved run that held an English default';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        foreach (self::OPTION_TABLES as $table => $waiting) {
            if (!$ddl->columnExists($table, 'options_json') || !$ddl->columnExists($table, 'task_key') || (str_contains($waiting, 'status') && !$ddl->columnExists('jobs', 'status'))) {
                continue;
            }
            $done = $this->rewrite($runner, $table, $waiting);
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

        return Result::success('A saved run that held an English default lists enm, Middle English, beside en.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * A run's options of a task with each old default list replaced by the new one, and any other
     * list as it was. A list counts as an old default whatever the order and the capitals of its
     * languages.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        foreach (self::DEFAULT_LISTS[$taskKey] ?? [] as $option => $lists) {
            if (self::isList($options[$option] ?? null, $lists['old'])) {
                $options[$option] = $lists['new'];
            }
        }

        return $options;
    }

    /**
     * Whether a stored value is a list of exactly these languages, in any order and capitals.
     *
     * @param list<string> $languages
     */
    private static function isList(mixed $stored, array $languages): bool
    {
        if (!is_array($stored)) {
            return false;
        }
        $held = [];
        foreach ($stored as $language) {
            if (!is_string($language)) {
                return false;
            }
            $held[] = strtolower(trim($language));
        }
        sort($held);
        sort($languages);

        return $held === $languages;
    }

    /** @return Result<null> */
    private function rewrite(SqliteStatementRunner $runner, string $table, string $waiting): Result
    {
        $category = LogCategory::forClass(self::class);
        $keys = [];
        $bindings = [];
        foreach (array_keys(self::DEFAULT_LISTS) as $index => $taskKey) {
            $keys[] = ':key' . $index;
            $bindings[':key' . $index] = [$taskKey, SQLITE3_TEXT];
        }
        $in = implode(', ', $keys);
        /* sql-identifier: $table and $waiting come from OPTION_TABLES, and $in names bound placeholders */
        $rows = $runner->fetchAll("SELECT rowid AS row_id, task_key AS task, options_json AS stored FROM {$table} WHERE task_key IN ({$in}) AND {$waiting}", $bindings, 'Read the stored options of the tasks', $category);
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $stored = RowCast::string($row['stored'] ?? null);
            $decoded = Json::decodeStored($stored, $error);
            if ($error !== null || !is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                continue;
            }
            $next = self::options(RowCast::string($row['task'] ?? null), $decoded);
            // A row the step leaves as it was keeps its own bytes, as a person may have written them by hand.
            $encoded = $next === $decoded ? null : Json::encodeStored($next);
            if ($encoded === null || $encoded === $stored) {
                continue;
            }
            /* sql-identifier: $table comes from OPTION_TABLES */
            $saved = $runner->execute("UPDATE {$table} SET options_json = :stored WHERE rowid = :id", [':stored' => [$encoded, SQLITE3_TEXT], ':id' => [RowCast::int($row['row_id'] ?? null), SQLITE3_INTEGER]], 'Store the options with the new default', $category);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return Result::success('Rewrote the stored options.', LogLevel::Debug)->withCategory($category);
    }
}
