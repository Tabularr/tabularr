<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\Library\Rename\SidecarFiles;
use App\MediaInfo\MainVideoStream;
use App\MediaInfo\VideoResolution;
use App\Web\Presenters\NewSubtitleRowText;

/**
 * Reads what one page of New Subtitles rows shows beyond the rows themselves: each row's content
 * hash, and the video each subtitle belongs to with its name, its length, and its frame rate.
 *
 * A subtitle file's video is the live video of the same media item that Mark as Checked pairs it
 * with, and a track's video is the file the track is inside. Two queries serve a whole page however many rows it holds, and
 * neither reads a file.
 */
class NewSubtitleDetailsRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * Each row's content hash and the id of its video, by row id. A subtitle file's video is the
     * live video of its media item whose name the subtitle's name starts with, in the same
     * folder, as Mark as Checked pairs them, so Review and the alerts show the video the check is
     * made on when the item holds two versions of a video. With no such video it is the newest
     * live video of the item, and with none at all it is null. A track's video is the file the
     * track is inside. A subtitle file's `path` and `stamp` are its path and the size and modified
     * time the library holds for it, as `size:mtime`, which the page compares with the file as it
     * is now, and a track's are empty, as is the stamp of a file the library holds no time for.
     *
     * @param list<int> $ids The ids of `media_new_subtitles` rows.
     * @param list<string> $videoExtensions lower case, without dots
     * @return Result<array<int, array{hash: string, videoId: int|null, path: string, stamp: string}>>
     */
    public function rows(array $ids, array $videoExtensions): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($ids)));
        $extensionList = Json::encodeValue(array_values($videoExtensions));
        if ($ids === [] || $idList === null || $extensionList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT n.id, n.subtitle_hash, n.track_number, n.media_file_id, mf.file_path, mf.file_size, mf.file_mtime, v.id AS video_id, v.file_path AS video_path
               FROM media_new_subtitles n
               JOIN media_files mf ON mf.id = n.media_file_id
               LEFT JOIN media_files v ON n.track_number IS NULL AND v.media_item_id = n.media_item_id AND v.deleted_at IS NULL
                    AND lower(v.file_extension) IN (SELECT value FROM json_each(:extensions))
              WHERE n.id IN (SELECT value FROM json_each(:ids))
              ORDER BY n.id, v.id DESC',
            [':ids' => [$idList, SQLITE3_TEXT], ':extensions' => [$extensionList, SQLITE3_TEXT]],
            NameMark::fromStars('Read the hashes and videos of *New Subtitles* rows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byId = [];
        $named = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            if (RowCast::nullableInt($row['track_number'] ?? null) !== null) {
                $byId[$id] = ['hash' => RowCast::string($row['subtitle_hash'] ?? null), 'videoId' => RowCast::int($row['media_file_id'] ?? null), 'path' => '', 'stamp' => ''];
                continue;
            }
            $videoId = RowCast::nullableInt($row['video_id'] ?? null);
            $path = RowCast::string($row['file_path'] ?? null);
            $size = RowCast::nullableInt($row['file_size'] ?? null);
            $mtime = RowCast::nullableInt($row['file_mtime'] ?? null);
            $byId[$id] ??= ['hash' => RowCast::string($row['subtitle_hash'] ?? null), 'videoId' => $videoId, 'path' => $path, 'stamp' => $size === null || $mtime === null || $mtime <= 0 ? '' : $size . ':' . $mtime];
            $videoPath = RowCast::string($row['video_path'] ?? null);
            if ($videoId !== null && !isset($named[$id]) && dirname($videoPath) === dirname($path)
                && str_starts_with(basename($path), SidecarFiles::stem(basename($videoPath)))) {
                $byId[$id]['videoId'] = $videoId;
                $named[$id] = true;
            }
        }

        return Result::successWithArray($byId);
    }

    /**
     * Each video's file name, its length in milliseconds, and its frame rate, from its stored
     * MediaInfo, its size and modified time as the library holds them, and what tells it apart
     * from another video of the same movie, by video id. A length or a frame rate that no scan has
     * read is null.
     *
     * The edition and the quality, such as Extended Cut and Bluray-1080p, are what a Radarr or
     * Sonarr connection that is turned on holds for the file, else what Tabularr read from its name,
     * in the order the rename templates read them. The resolution is the one the name gives, else the one MediaInfo measured of the
     * first video track, as a quality name rates a picture of that size. Each is null when nothing
     * holds it.
     *
     * `group` is the release group, such as TURG, held in the same order, when another live video
     * of the same title that is no episode draws the same edition and release, and null otherwise,
     * so two videos of a movie whose labels are alike still tell themselves apart. The other videos
     * are read in the same statement. `codec` is the video codec as a release name spells it, such
     * as x264 or x265, read from the first video track, when another of those videos draws the same
     * group too, and null otherwise, so two Bluray-1080p NCmt videos read Bluray-1080p NCmt x264 and
     * Bluray-1080p NCmt x265.
     *
     * @param list<int> $videoIds
     * @param list<string> $videoExtensions lower case, without dots
     * @return Result<array<int, array{fileName: string, lengthMs: int|null, fps: float|null, size: int|null, mtime: int|null, edition: string|null, quality: string|null, resolution: int|null, group: string|null, codec: string|null}>>
     */
    public function videos(array $videoIds, array $videoExtensions): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($videoIds)));
        $extensionList = Json::encodeValue(array_values($videoExtensions));
        if ($videoIds === [] || $idList === null || $extensionList === null) {
            return Result::successWithArray([]);
        }
        /* sql-identifier: ConnectionInUseSql and MainVideoStream give static SQL over literal column names */
        $rows = $this->runner->fetchAll(
            "WITH wanted AS (SELECT value AS id FROM json_each(:ids)),
                  others AS (
                      SELECT other.id FROM media_files mf
                        JOIN media_items mi ON mi.id = mf.media_item_id AND mi.kind <> 'companion'
                             AND NOT EXISTS (SELECT 1 FROM media_entry_items ml WHERE ml.media_item_id = mi.id)
                        JOIN media_items oi ON oi.media_title_id = mi.media_title_id AND oi.kind = mi.kind
                             AND NOT EXISTS (SELECT 1 FROM media_entry_items ol WHERE ol.media_item_id = oi.id)
                        JOIN media_files other ON other.media_item_id = oi.id AND other.deleted_at IS NULL
                             AND lower(other.file_extension) IN (SELECT value FROM json_each(:extensions))
                       WHERE mf.id IN (SELECT id FROM wanted))
             SELECT mf.id, mf.filename, mf.file_size, mf.file_mtime, g.duration, mi.media_title_id,
                    CASE WHEN EXISTS (SELECT 1 FROM media_entry_items kl WHERE kl.media_item_id = mi.id) THEN 'linked' ELSE mi.kind END AS item_kind,
                    mf.id IN (SELECT id FROM wanted) AS wanted,
                    vt.frame_rate, vt.width, vt.height, vt.format AS video_format, vt.codec_id, vt.encoded_library_name,
                    r.resolution AS release_resolution,
                    coalesce((SELECT trim(mm.edition) FROM mediamanager_files mm WHERE mm.media_file_id = mf.id AND trim(coalesce(mm.edition, '')) <> '' AND " . ConnectionInUseSql::predicate('mm.connection_id') . " ORDER BY mm.id LIMIT 1),
                             nullif(trim(r.edition), '')) AS edition,
                    coalesce((SELECT trim(mm.quality_name) FROM mediamanager_files mm WHERE mm.media_file_id = mf.id AND trim(coalesce(mm.quality_name, '')) <> '' AND " . ConnectionInUseSql::predicate('mm.connection_id') . " ORDER BY mm.id LIMIT 1),
                             nullif(trim(r.quality_name), '')) AS quality,
                    coalesce((SELECT trim(mm.release_group) FROM mediamanager_files mm WHERE mm.media_file_id = mf.id AND trim(coalesce(mm.release_group, '')) <> '' AND " . ConnectionInUseSql::predicate('mm.connection_id') . " ORDER BY mm.id LIMIT 1),
                             nullif(trim(r.release_group), '')) AS release_group
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               LEFT JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id
               LEFT JOIN media_file_releases r ON r.media_file_id = mf.id
               LEFT JOIN mediainfo_video_tracks vt ON vt.id = (SELECT t.id FROM mediainfo_video_tracks t WHERE t.media_file_id = mf.id AND " . MainVideoStream::sqlCondition('t') . "
                      ORDER BY t.stream_order, t.id LIMIT 1)
              WHERE mf.id IN (SELECT id FROM wanted UNION SELECT id FROM others)",
            [':ids' => [$idList, SQLITE3_TEXT], ':extensions' => [$extensionList, SQLITE3_TEXT]],
            NameMark::fromStars('Read the videos of *New Subtitles* rows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byId = [];
        $labels = [];
        $groups = [];
        $grouped = [];
        $codecs = [];
        foreach ($rows->getValue() as $row) {
            $seconds = RowCast::nullableFloat($row['duration'] ?? null);
            $fps = RowCast::nullableFloat($row['frame_rate'] ?? null);
            $id = RowCast::int($row['id'] ?? null);
            $video = [
                'fileName' => RowCast::string($row['filename'] ?? null),
                'lengthMs' => $seconds === null || $seconds <= 0 ? null : (int) round($seconds * 1000),
                'fps' => $fps === null || $fps <= 0 ? null : $fps,
                'size' => RowCast::nullableInt($row['file_size'] ?? null),
                'mtime' => RowCast::nullableInt($row['file_mtime'] ?? null),
                'edition' => RowCast::nullableString($row['edition'] ?? null),
                'quality' => RowCast::nullableString($row['quality'] ?? null),
                'resolution' => RowCast::nullableInt($row['release_resolution'] ?? null)
                    ?? VideoResolution::lines(VideoResolution::label(RowCast::nullableInt($row['width'] ?? null), RowCast::nullableInt($row['height'] ?? null), $fps) ?? ''),
                'group' => null,
                'codec' => null,
            ];
            $label = trim((string) $video['edition']) . "\n" . NewSubtitleRowText::release($video['quality'], $video['resolution'], fileName: $video['fileName']);
            // A video of a film or an extra is told from its copies by its label, and an episode's by its episode.
            if (RowCast::string($row['item_kind'] ?? null) !== 'linked' && $label !== "\n") {
                $key = RowCast::int($row['media_title_id'] ?? null) . "\n" . RowCast::string($row['item_kind'] ?? null) . "\n" . $label;
                $labels[$key][] = $id;
                $group = RowCast::nullableString($row['release_group'] ?? null);
                $groups[$id] = [$key, $group];
                $grouped[$key . "
" . trim((string) $group)][] = $id;
                $codecs[$id] = [$key . "
" . trim((string) $group), ArrMediaInfoFormatter::videoCodec(
                    RowCast::nullableString($row['video_format'] ?? null),
                    RowCast::nullableString($row['codec_id'] ?? null),
                    RowCast::nullableString($row['encoded_library_name'] ?? null),
                    $video['fileName'],
                )];
            }
            if (RowCast::int($row['wanted'] ?? null) === 1) {
                $byId[$id] = $video;
            }
        }
        foreach ($groups as $id => [$key, $group]) {
            if (isset($byId[$id]) && count($labels[$key]) > 1) {
                $byId[$id]['group'] = $group;
            }
        }
        foreach ($codecs as $id => [$key, $codec]) {
            if (isset($byId[$id]) && count($grouped[$key]) > 1 && $codec !== '') {
                $byId[$id]['codec'] = $codec;
            }
        }

        return Result::successWithArray($byId);
    }

    /**
     * What MediaInfo read for each subtitle track of these videos, by video id and the track's
     * stream order: its length in milliseconds, which runs from its first cue to the end of its
     * last, and how many cues it holds. Either is null when MediaInfo read none.
     *
     * @param list<int> $videoIds
     * @return Result<array<int, array<int, array{lengthMs: int|null, cues: int|null}>>>
     */
    public function trackReadings(array $videoIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($videoIds)));
        if ($videoIds === [] || $idList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT media_file_id, stream_order, duration, coalesce(element_count, frame_count) AS cues FROM mediainfo_text_tracks
              WHERE media_file_id IN (SELECT value FROM json_each(:ids)) AND stream_order IS NOT NULL
              ORDER BY media_file_id, stream_order, id',
            [':ids' => [$idList, SQLITE3_TEXT]],
            NameMark::fromStars('Read the lengths of the subtitle tracks of *New Subtitles* rows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $readings = [];
        foreach ($rows->getValue() as $row) {
            $seconds = RowCast::nullableFloat($row['duration'] ?? null);
            $readings[RowCast::int($row['media_file_id'] ?? null)][RowCast::int($row['stream_order'] ?? null)] ??= [
                'lengthMs' => $seconds === null || $seconds <= 0 ? null : (int) round($seconds * 1000),
                'cues' => RowCast::nullableInt($row['cues'] ?? null),
            ];
        }

        return Result::successWithArray($readings);
    }

    /**
     * The ids of the New Subtitles rows of these subtitle files, which the Delete dialog reads to
     * warn about a subtitle a subtitle manager such as Bazarr may download again.
     *
     * @param list<int> $fileIds `media_files` ids
     * @return Result<list<int>>
     */
    public function rowIdsOfFiles(array $fileIds): Result
    {
        $idList = Json::encodeValue(array_values(array_unique($fileIds)));
        if ($fileIds === [] || $idList === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT id FROM media_new_subtitles
              WHERE media_file_id IN (SELECT value FROM json_each(:ids)) AND track_number IS NULL',
            [':ids' => [$idList, SQLITE3_TEXT]],
            NameMark::fromStars('Find the *New Subtitles* rows of the files to delete'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue()));
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
