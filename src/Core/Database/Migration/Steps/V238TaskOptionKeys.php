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
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v237 to v238: task options are stored under the keys their labels name.
 *
 * Presets, schedules, runs, the presets a run kept, and the defaults a run recorded take each
 * new key in place of the old. `audio_bitrate` text such as `448k` becomes `audio_bitrate_kbps`
 * 448. The shared `force` goes, and on Split Multi-Episode File it becomes
 * `allow_unconfirmed_cuts`. A row that holds an old key and its new one keeps the old value,
 * which is the one its runs read, except Replace Existing Output Files, which is on only when
 * both are, and `force`, which gives way to an `allow_unconfirmed_cuts` the row holds. A
 * settings file and a preset file written before are read through {@see options()} as well.
 */
final class V238TaskOptionKeys implements MigrationStep
{
    /** Old key => new key. */
    public const array RENAMES = [
        'cleanup'                    => 'remove_temp_tracks',
        'rename'                     => 'update_version_tag',
        'logging'                    => 'write_log_file',
        'verbose'                    => 'log_reasoning',
        'delay'                      => 'delay_seconds',
        'include_exts'               => 'include_extensions',
        'exclude_exts'               => 'exclude_extensions',
        'subcleaner'                 => 'clean_first',
        'trim_percentage'            => 'outlier_ratio',
        'black_min_duration'         => 'black_min_seconds',
        'audio_bitrate'              => 'audio_bitrate_kbps',
        'minimum_duration_ms'        => 'min_duration_ms',
        'sub_exts'                   => 'subtitle_extensions',
        'subtitle_types'             => 'subtitle_formats',
        'hidden_subtitles'           => 'hidden_files',
        'overwrite_subtitles'        => 'overwrite_existing',
        'purge_regex_credits'        => 'remove_credits',
        'purge_regex_email'          => 'remove_email',
        'purge_regex_names'          => 'remove_names',
        'purge_regex_phrases'        => 'remove_phrases',
        'purge_regex_release_tags'   => 'remove_release_tags',
        'purge_regex_spam'           => 'remove_spam',
        'purge_regex_websites'       => 'remove_websites',
        'whitelist_regex_companies'  => 'keep_companies',
        'whitelist_regex_phrases'    => 'keep_phrases',
        'whitelist_regex_websites'   => 'keep_websites',
        'warning_regex_credits'      => 'score_credits',
        'warning_regex_names'        => 'score_names',
        'warning_regex_phrases'      => 'score_phrases',
        'warning_regex_release_tags' => 'score_release_tags',
        'warning_regex_spam'         => 'score_spam',
        'warning_regex_symbols'      => 'score_symbols',
        'warning_regex_websites'     => 'score_websites',
        'always_warn_regex_credits'  => 'flag_credits',
        'always_warn_regex_phrases'  => 'flag_phrases',
    ];

    /** The shared option that only Split Multi-Episode File read. */
    public const string FORCE = 'force';

    /** Split Multi-Episode File, which keeps it as an option of its own. */
    public const string SPLIT_TASK = '0dd0c39e';

    public const string ALLOW_UNCONFIRMED_CUTS = 'allow_unconfirmed_cuts';

    /** The new key that is on only when the old and the new both say so. */
    private const string BOTH_ON = 'overwrite_existing';

    /** The tables that store a task key with its options in `options_json`. */
    private const array OPTION_TABLES = ['task_presets', 'schedules', 'jobs', 'job_preset_snapshots'];

    public function targetVersion(): int
    {
        return 238;
    }

    public function describe(): string
    {
        return 'Storing task options under the keys their labels name';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $runner = new SqliteStatementRunner($db, $logger);
        $rewritten = 0;
        foreach (self::OPTION_TABLES as $table) {
            if (!$ddl->columnExists($table, 'options_json') || !$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            /* sql-identifier: $table comes from OPTION_TABLES */
            $done = $this->rewrite($runner, "SELECT rowid AS row_id, task_key, options_json AS stored FROM {$table} WHERE " . self::holdsAnOldKey('options_json'), "UPDATE {$table} SET options_json = :stored WHERE rowid = :id", false);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
            $rewritten += $done->getValue();
        }
        if ($ddl->columnExists('job_settings', 'settings_json')) {
            $done = $this->rewrite(
                $runner,
                'SELECT s.job_id AS row_id, j.task_key, s.settings_json AS stored FROM job_settings s JOIN jobs j ON j.id = s.job_id WHERE ' . self::holdsAnOldKey('s.settings_json'),
                'UPDATE job_settings SET settings_json = :stored WHERE job_id = :id',
                true,
            );
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return $done;
            }
            $rewritten += $done->getValue();
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        $logger->info(sprintf('Stored %d option sets under the new option keys.', $rewritten), $category);

        return Result::success('Task options are stored under their new keys.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * A task's options with each old key under its new one.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    public static function options(string $taskKey, array $options): array
    {
        return self::renamed($taskKey, $options, static fn(mixed $value): mixed => $value, static fn(mixed $old, mixed $value): mixed => $value);
    }

    /**
     * A run's recorded defaults, each an object of its value and the tier it came from, under the new keys.
     *
     * @param array<array-key, mixed> $record
     * @return array<array-key, mixed>
     */
    public static function record(string $taskKey, array $record): array
    {
        return self::renamed(
            $taskKey,
            $record,
            static fn(mixed $entry): mixed => is_array($entry) ? ($entry['value'] ?? null) : $entry,
            static fn(mixed $entry, mixed $value): mixed => is_array($entry) ? ['value' => $value] + $entry : $value,
        );
    }

    /** A bitrate as ffmpeg takes it, such as `448k`, `1.5M` or `384000`, in kbps. 0 is blank or unreadable. */
    public static function kbps(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            return max(0, (int) round($value / 1000));
        }
        if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*([kKmM]?)\s*$/', Cast::toString($value), $match) !== 1) {
            return 0;
        }
        $number = (float) $match[1];

        return max(0, (int) round(match (strtolower($match[2])) {
            'k' => $number,
            'm' => $number * 1000,
            default => $number / 1000,
        }));
    }

    /**
     * @param array<array-key, mixed> $map
     * @param \Closure(mixed): mixed $read The value an entry holds.
     * @param \Closure(mixed, mixed): mixed $write The entry with a new value.
     * @return array<array-key, mixed>
     */
    private static function renamed(string $taskKey, array $map, \Closure $read, \Closure $write): array
    {
        $out = [];
        foreach ($map as $key => $entry) {
            $key = (string) $key;
            if ($key === self::FORCE) {
                if ($taskKey === self::SPLIT_TASK && !array_key_exists(self::ALLOW_UNCONFIRMED_CUTS, $map)) {
                    $out[self::ALLOW_UNCONFIRMED_CUTS] = $write($entry, Cast::toBool($read($entry)));
                }
                continue;
            }
            $new = self::RENAMES[$key] ?? null;
            if ($new === null) {
                if (!array_key_exists($key, $out)) {
                    $out[$key] = $entry;
                }
                continue;
            }
            $value = $read($entry);
            if ($new === 'audio_bitrate_kbps') {
                $value = self::kbps($value);
            }
            if ($new === self::BOTH_ON && array_key_exists($new, $map)) {
                $value = Cast::toBool($value) && Cast::toBool($read($map[$new]));
            }
            $out[$new] = $write($entry, $value);
        }

        return $out;
    }

    /**
     * Rewrites each row the query finds and answers how many changed.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $select, string $update, bool $isRecord): Result
    {
        $category = LogCategory::forClass(self::class);
        $rows = $runner->fetchAll($select, [], 'Read stored task options', $category);
        if ($rows->isFailure()) {
            return $rows;
        }
        $changed = 0;
        foreach ($rows->getValue() as $row) {
            $stored = RowCast::string($row['stored'] ?? null);
            $decoded = Json::decodeStored($stored, $error);
            if ($error !== null || !is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                continue;
            }
            $task = RowCast::string($row['task_key'] ?? null);
            $next = $isRecord ? self::record($task, $decoded) : self::options($task, $decoded);
            $encoded = $next === [] ? '{}' : Json::encodeStored($next);
            if ($encoded === null || $encoded === $stored) {
                continue;
            }
            $saved = $runner->execute($update, [':stored' => [$encoded, SQLITE3_TEXT], ':id' => [RowCast::int($row['row_id'] ?? null), SQLITE3_INTEGER]], 'Store task options under new keys', $category);
            if ($saved->isFailure()) {
                return $saved;
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Rewrote stored task options.', LogLevel::Debug)->withCategory($category);
    }

    /** A condition true of a column whose JSON holds an old key, with instr() first so no other row is parsed. */
    private static function holdsAnOldKey(string $column): string
    {
        $keys = [...array_keys(self::RENAMES), self::FORCE];

        return '(' . implode(' OR ', array_map(static fn(string $key): string => "instr({$column}, '\"{$key}\"') > 0", $keys)) . ')';
    }
}
