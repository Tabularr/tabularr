<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The table `mediainfo_track_figures`, which holds for each file the figures the media table sorts
 * and filters by that are worked out from all of the file's tracks: the size of its tracks, which
 * Container Overhead takes from the size of the file, the number of languages of its audio and
 * subtitle tracks, and its counts of commentary, forced, and SDH tracks.
 *
 * Working one out for every file of a large library reads every track of it, which took a sort by one
 * 1.1 to 2.2 seconds, and the sort of the stored figures 0.2 to 0.4 seconds.
 *
 * A file has a row while it has a general MediaInfo row, and {@see writeSql()} is the one statement
 * that writes it, from the track rows as they are. `App\MediaInfo\Database\MediaInfoRepository`,
 * which alone writes those rows, runs it in the transaction of each write that can change a figure,
 * so the journal of changed files names the file beside every change of a figure, as
 * {@see \App\Core\Database\Schema\MediaChangeJournal::FOLLOWS_A_FILES_MEDIAINFO} says. A file's
 * row goes with its MediaInfo and with the file.
 */
final class MediaInfoTrackFigures
{
    public const string TABLE = 'mediainfo_track_figures';

    /**
     * What each column holds, as a scalar expression over `{file}`, the ID of the file, and
     * `{none}`, which is 0 for a file MediaInfo read and empty for one no reader could read, whose
     * tracks are unknown. A file none of whose tracks has a size has no size of its tracks.
     *
     * @var array<string, string>
     */
    public const array FIGURES = [
        'stream_size_total' => '(SELECT SUM(stream_size) FROM (SELECT stream_size FROM mediainfo_video_tracks WHERE media_file_id = {file}
            UNION ALL SELECT stream_size FROM mediainfo_audio_tracks WHERE media_file_id = {file}
            UNION ALL SELECT stream_size FROM mediainfo_text_tracks WHERE media_file_id = {file}))',
        'language_count' => 'COALESCE(NULLIF((SELECT COUNT(*) FROM (
            SELECT language_normalized FROM mediainfo_audio_tracks WHERE media_file_id = {file} AND language_normalized IS NOT NULL
            UNION SELECT language_normalized FROM mediainfo_text_tracks WHERE media_file_id = {file} AND language_normalized IS NOT NULL)), 0), {none})',
        'commentary_count' => "COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_audio_tracks
            WHERE media_file_id = {file} AND LOWER(COALESCE(title, '')) LIKE '%commentary%'), 0), {none})",
        'forced_audio_count' => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_audio_tracks WHERE media_file_id = {file} AND "forced" = 1), 0), {none})',
        'forced_text_count' => 'COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_text_tracks WHERE media_file_id = {file} AND "forced" = 1), 0), {none})',
        'sdh_count' => "COALESCE(NULLIF((SELECT COUNT(*) FROM mediainfo_text_tracks
            WHERE media_file_id = {file} AND (LOWER(COALESCE(title, '')) LIKE '%sdh%' OR LOWER(COALESCE(title, '')) LIKE '%hearing%')), 0), {none})",
    ];

    public const string DDL = 'CREATE TABLE IF NOT EXISTS mediainfo_track_figures (
                media_file_id      INTEGER PRIMARY KEY,
                stream_size_total  INTEGER,
                language_count     INTEGER,
                commentary_count   INTEGER,
                forced_audio_count INTEGER,
                forced_text_count  INTEGER,
                sdh_count          INTEGER,
                FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
            )';

    private function __construct() {}

    /**
     * The statement that writes the figures of the files whose general MediaInfo row, `g`, meets
     * `$condition`, and changes only a row that holds another figure.
     */
    public static function writeSql(string $condition): string
    {
        $columns = array_keys(self::FIGURES);
        $values = array_map(static fn(string $sql): string => self::over($sql, 'g.media_file_id', 'CASE WHEN g.video_count IS NOT NULL THEN 0 END'), self::FIGURES);

        return 'INSERT INTO ' . self::TABLE . ' (media_file_id, ' . implode(', ', $columns) . ')
             SELECT g.media_file_id, ' . implode(', ', $values) . ' FROM mediainfo_general_tracks g WHERE ' . $condition . '
             ON CONFLICT(media_file_id) DO UPDATE SET ' . implode(', ', array_map(static fn(string $column): string => $column . ' = excluded.' . $column, $columns)) . '
             WHERE ' . implode(' OR ', array_map(static fn(string $column): string => self::TABLE . '.' . $column . ' IS NOT excluded.' . $column, $columns));
    }

    /** What the column `$figure` is worked out from, for the file `$file` names, as the store holds it. */
    public static function definition(string $figure, string $file): string
    {
        return self::over(self::FIGURES[$figure], $file, '(SELECT 0 FROM mediainfo_general_tracks WHERE media_file_id = ' . $file . ' AND video_count IS NOT NULL)');
    }

    private static function over(string $sql, string $file, string $none): string
    {
        return strtr($sql, ['{file}' => $file, '{none}' => $none]);
    }
}
