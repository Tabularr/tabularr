<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Config\Cli\RunOptions;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\ScriptTaskApi;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;

/**
 * The search query of a query-mode task: the live files under the run's paths, with an
 * extension the run accepts, that meet the task's condition on `mf`.
 *
 * A task's per-file check stays the authority, so its condition keeps every file the check
 * would match. A file no scan has read has no MediaInfo rows, so no condition on them selects it.
 */
#[ScriptTaskApi('A query-mode task\'s search query, scoped to the run\'s paths and extensions.')]
final readonly class LiveFileQuery
{
    /**
     * The characters PHP's `trim()` strips, less NUL. A stored MediaInfo string is read back
     * through `RowCast::nullableString()`, which trims it, and SQLite's one-argument `TRIM()`
     * strips spaces alone.
     */
    private const string TRIMMED = 'char(32, 9, 10, 13, 11)';

    /** The stored extension, which the scan writes as the path's own, read as `FileFilter` reads it. */
    private const string EXTENSION = "LOWER(COALESCE(mf.file_extension, ''))";

    /**
     * A start MediaInfo rounds to the millisecond reads at most half a millisecond under
     * mkvmerge's. The margin stays under 1 ms, so a whole-millisecond start below the
     * threshold is still left out.
     */
    public const float START_MARGIN_SECONDS = 0.0005;

    public function __construct(
        private RunOptions $runOptions,
        private QueryPathFilter $queryPathFilter,
    ) {}

    /** The live files in the run's scope that meet `$condition`, which `$allocator` built. */
    public function select(SqlFragment $condition, SqlPlaceholderAllocator $allocator): BuiltQuery
    {
        $parts = [SqlFragment::raw('mf.deleted_at IS NULL')];
        $include = self::extensions($this->runOptions->getIncludeExtensions());
        if ($include !== []) {
            $parts[] = SqlFragment::inList(self::EXTENSION, $include, $allocator);
        }
        $exclude = self::extensions($this->runOptions->getExcludeExtensions());
        if ($exclude !== []) {
            $parts[] = self::wrapped('NOT (', SqlFragment::inList(self::EXTENSION, $exclude, $allocator));
        }
        $pathFilter = $this->queryPathFilter->buildPathFilterClause($this->runOptions, $allocator);
        if ($pathFilter !== null) {
            $parts[] = self::wrapped('(', $pathFilter->where);
        }
        $parts[] = self::wrapped('(', $condition);
        $where = SqlFragment::merge("\n  AND ", ...$parts);
        $hint = $pathFilter === null ? '' : $pathFilter->mediaFilesIndexHint;

        return new BuiltQuery(<<<SQL
            SELECT mf.file_path
            FROM media_files mf{$hint}
            WHERE {$where->sql}
            ORDER BY mf.file_path
            SQL, $where->bindings);
    }

    /**
     * Whether the first video track of `mf` meets `$condition`, written over the alias `mv`.
     * The first is the one with the lowest row id, which is `videoTracks[0]` of the record.
     */
    public static function firstVideoTrack(SqlFragment $condition): SqlFragment
    {
        return SqlFragment::merge(
            '',
            SqlFragment::raw('EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id AND '),
            $condition,
            SqlFragment::raw(' AND mv.id = (SELECT MIN(first.id) FROM mediainfo_video_tracks first WHERE first.media_file_id = mf.id))'),
        );
    }

    /**
     * Whether `mf` has a row of `$table`, aliased `$alias`, that meets `$condition`, which
     * names that alias alone. A run whose folders seek the path index asks the table about
     * each of its files, and any other run lists the matching rows once. Each form is the
     * faster one for its run: 0.5 ms against 459 ms for one show folder, 345 ms against
     * 537 ms for a whole large library.
     */
    public function hasTrack(string $table, string $alias, SqlFragment $condition): SqlFragment
    {
        $pathFilter = $this->queryPathFilter->buildPathFilterClause($this->runOptions);
        $open = $pathFilter !== null && $pathFilter->mediaFilesIndexHint !== ''
            ? "EXISTS (SELECT 1 FROM {$table} {$alias} WHERE {$alias}.media_file_id = mf.id AND ("
            : "mf.id IN (SELECT {$alias}.media_file_id FROM {$table} {$alias} WHERE (";

        return SqlFragment::merge('', SqlFragment::raw($open), $condition, SqlFragment::raw('))'));
    }

    /**
     * Whether `mf` has an audio track that may start at or after `$startSeconds`, by its
     * stored delay. A task that reads the start with mkvmerge keeps its own check.
     */
    public function audioMayStartAt(float $startSeconds, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return $this->mayStartAt('mediainfo_audio_tracks', $startSeconds, $allocator);
    }

    /** Whether `mf` has a video track that may start at or after `$startSeconds`, by its stored delay. */
    public function videoMayStartAt(float $startSeconds, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return $this->mayStartAt('mediainfo_video_tracks', $startSeconds, $allocator);
    }

    /** `$column` trimmed as the record's string fields are, for a test of the whole value. */
    public static function trimmed(string $column): string
    {
        return 'TRIM(' . $column . ', ' . self::TRIMMED . ')';
    }

    /**
     * Whether a language column reads as untagged to a check that trims and lowercases the
     * record's tag: NULL, blank, `null` or `und`.
     */
    public static function untaggedLanguage(string $column): string
    {
        return 'LOWER(COALESCE(' . self::trimmed($column) . ", '')) IN ('', 'null', 'und')";
    }

    /**
     * A track whose stored delay is over 0 and at or over the start less START_MARGIN_SECONDS,
     * or a track with no stored delay in a file with video. MediaInfo stores no delay for the
     * audio of an MP3 or FLAC file, and the library holds about 296,000 of them. mkvmerge's
     * `minimum_timestamp` equals the stored delay on all 2,207 tracks of 990 library files
     * sampled on 2026-11-21.
     *
     * @param 'mediainfo_audio_tracks'|'mediainfo_video_tracks' $table
     */
    private function mayStartAt(string $table, float $startSeconds, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $start = SqlFragment::placeholders([$startSeconds - self::START_MARGIN_SECONDS], $allocator, SQLITE3_FLOAT);

        return $this->hasTrack($table, 'mt', new SqlFragment(<<<SQL
            (mt.delay > 0 AND mt.delay >= {$start->sql})
               OR (
                mt.delay IS NULL
                AND EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mt.media_file_id)
               )
            SQL, $start->bindings));
    }

    private static function wrapped(string $open, SqlFragment $fragment): SqlFragment
    {
        return SqlFragment::merge('', SqlFragment::raw($open), $fragment, SqlFragment::raw(')'));
    }

    /**
     * The extensions as `FileFilter` compares them with the lowercased extension. A group token
     * such as `@video` left unexpanded, or a blank, drops the list, and the per-path filter decides.
     *
     * @param string[] $configured
     * @return list<string>
     */
    private static function extensions(array $configured): array
    {
        $extensions = [];
        foreach ($configured as $extension) {
            if ($extension === '' || str_starts_with($extension, '@')) {
                return [];
            }
            $extensions[] = $extension;
        }

        return $extensions;
    }
}
