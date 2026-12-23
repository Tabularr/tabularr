<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\Library\Scanner\FilmFileRole;
use App\Library\Scanner\FilmFileRoleParser;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Fields\FieldValueNames;
use App\Web\Presenters\MediaTrackLabels;

/**
 * Reads the files a comparison table sets side by side: a title's files with their episode or
 * track, size, runtime, tracks and release group.
 *
 * The media panel's Episodes and Tracklist panes and a folder's Files pane read a title's files,
 * and the selection band's Files and Totals panes the selected ones. Only files that carry the
 * media are a title's rows, so a season's artwork and an album's cover are left out, while a
 * selection keeps every file it holds. The
 * tracks are read in batched queries over the file ids rather than per file: Pokémon's 1,417
 * files, the largest title in a copy of a large library on 2026-10-28, read in 15 ms.
 *
 * The folder narrows the title's files in PHP. The title id already selects at most a few
 * thousand rows through its index, so a path range in SQL would buy nothing.
 */
final class MediaComparisonRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $factory,
        LoggerInterface $logger,
        private readonly FilmFileRoleParser $filmFileRoles,
    ) {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * A title's live media files in volume and entry order, in one library when `$libraryId`
     * is set and under one folder when `$folder` is. A film kept loose has its own file as its
     * title path, so a `$folder` that names a file keeps that file.
     *
     * @return Result<list<MediaComparisonFile>>
     */
    public function listTitleFiles(int $titleId, int $libraryId = 0, string $folder = ''): Result
    {
        if ($titleId < 1) {
            return Result::invalidArgumentFailure('A title ID must be positive.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $primary = FileTypeService::primaryMediaExtensions();
        if ($primary === []) {
            return Result::successWithArray([], 'No media extensions are known.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $extensions = SqlFragment::placeholders($primary, new SqlPlaceholderAllocator('ext'), SQLITE3_TEXT);
        $rows = $this->runner->fetchAll(
            "SELECT mf.id, mf.file_path, mf.filename, mf.file_size, mf.file_mtime,
                    mv.number AS volume_number, me.number AS entry_number, COALESCE(me.name, '') AS entry_name,
                    COALESCE(me.release_date, '') AS release_date,
                    CASE WHEN mi.media_title_extra_id IS NOT NULL THEN 'extra' ELSE mi.kind END AS item_kind, COALESCE(mt.title_path, '') AS title_path,
                    COALESCE(mv.edition, '') AS release_edition, COALESCE(mmt.album, '') AS album_tag, COALESCE(mmt.musicbrainz_release_id, '') AS release_id
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_titles mt ON mt.id = mi.media_title_id
               LEFT JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
               LEFT JOIN media_entries me ON me.id = mei.media_entry_id
               LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
               LEFT JOIN mediainfo_music_tags mmt ON mmt.media_file_id = mf.id
              WHERE mi.media_title_id = :title_id
                AND mf.deleted_at IS NULL
                AND (:library_id = 0 OR mf.library_id = :library_id)
                AND (COALESCE(mf.file_extension, '') = '' OR LOWER(mf.file_extension) IN (" . $extensions->sql . "))
              ORDER BY mv.number IS NULL, mv.number, mv.edition, me.number IS NULL, me.number, mf.filename, mf.id, mei.position",
            [':title_id' => [$titleId, SQLITE3_INTEGER], ':library_id' => [max($libraryId, 0), SQLITE3_INTEGER]] + $extensions->bindings,
            'listTitleFiles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return $this->filesFromRows(self::withReleaseNames(array_values(array_filter(
            $rows->getValue(),
            static fn(array $row): bool => self::isAtOrUnder(RowCast::string($row['file_path'] ?? null), $folder),
        ))));
    }

    /**
     * Gives each row of a song on a disc of another release than the album's own the name of that
     * release: the first album tag its songs hold, else the first MusicBrainz release ID, else the key
     * of its discs, so every row of one release carries one name even where a song lacks the tag.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function withReleaseNames(array $rows): array
    {
        $names = [];
        foreach ([['album_tag'], ['release_id'], ['release_edition']] as [$column]) {
            foreach ($rows as $row) {
                $edition = RowCast::string($row['release_edition'] ?? null);
                $value = RowCast::string($row[$column] ?? null);
                if ($edition !== '' && $value !== '' && !isset($names[$edition])) {
                    $names[$edition] = $value;
                }
            }
        }

        return array_map(static fn(array $row): array => ['release' => $names[RowCast::string($row['release_edition'] ?? null)] ?? ''] + $row, $rows);
    }

    /**
     * Every live file of a title under one folder, of any type, in path order, for a folder's
     * Files pane: the media files and the subtitles, artwork and text beside them. It reads
     * what the files are on disk and none of their media facts. A `$folder` that names a file,
     * as a loose film's title path does, keeps that file.
     *
     * @return Result<list<MediaFolderFile>>
     */
    public function listFolderFiles(int $titleId, int $libraryId, string $folder): Result
    {
        if ($titleId < 1) {
            return Result::invalidArgumentFailure('A title ID must be positive.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $this->runner->fetchAll(
            "SELECT mf.id, mf.file_path, mf.filename, COALESCE(mf.file_extension, '') AS file_extension,
                    mf.file_size, mf.file_mtime, COALESCE(mf.created_at, '') AS created_at
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mi.media_title_id = :title_id
                AND mf.deleted_at IS NULL
                AND (:library_id = 0 OR mf.library_id = :library_id)
              ORDER BY mf.file_path, mf.id",
            [':title_id' => [$titleId, SQLITE3_INTEGER], ':library_id' => [max($libraryId, 0), SQLITE3_INTEGER]],
            'listFolderFiles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $files = [];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['file_path'] ?? null);
            if (!self::isAtOrUnder($path, $folder)) {
                continue;
            }
            $files[] = new MediaFolderFile(
                id: RowCast::int($row['id'] ?? 0),
                path: $path,
                filename: RowCast::string($row['filename'] ?? null),
                extension: strtolower(RowCast::string($row['file_extension'] ?? null)),
                size: RowCast::int($row['file_size'] ?? 0),
                mtime: RowCast::int($row['file_mtime'] ?? 0),
                added: RowCast::string($row['created_at'] ?? null),
            );
        }

        return Result::successWithArray($files, 'Folder files loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files of a media table selection, in table order by path, with the title each
     * belongs to. A file the scan has not matched to a title has no title name.
     *
     * @param list<int> $fileIds
     * @return Result<list<MediaComparisonFile>>
     */
    public function listFiles(array $fileIds): Result
    {
        $fileIds = array_values(array_unique(array_filter($fileIds, static fn(int $id): bool => $id > 0)));
        $rows = [];
        foreach (array_chunk($fileIds, SettingsRegistry::MEDIA_COMPARISON_ID_CHUNK) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator('file'), SQLITE3_INTEGER);
            $read = $this->runner->fetchAll(
                "SELECT mf.id, mf.file_path, mf.filename, mf.file_size, mf.file_mtime,
                        mv.number AS volume_number, me.number AS entry_number, COALESCE(me.name, '') AS entry_name,
                        COALESCE(me.release_date, '') AS release_date,
                        COALESCE(mt.title, '') AS title_name, COALESCE(mt.kind, '') AS title_kind,
                        CASE WHEN mi.media_title_extra_id IS NOT NULL THEN 'extra' ELSE COALESCE(mi.kind, '') END AS item_kind, COALESCE(mt.title_path, '') AS title_path
                   FROM media_files mf
                   LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                   LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
                   LEFT JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
                   LEFT JOIN media_entries me ON me.id = mei.media_entry_id
                   LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
                  WHERE mf.id IN (" . $in->sql . ') AND mf.deleted_at IS NULL
                  ORDER BY mf.id, mei.position',
                $in->bindings,
                'listFiles',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            array_push($rows, ...$read->getValue());
        }
        // A stable sort, so a file's entries keep their order.
        usort($rows, static fn(array $a, array $b): int => [RowCast::string($a['file_path'] ?? null), RowCast::int($a['id'] ?? 0)]
            <=> [RowCast::string($b['file_path'] ?? null), RowCast::int($b['id'] ?? 0)]);

        return $this->filesFromRows($rows);
    }

    /**
     * Folds the rows of a file query, one per file and entry, into files with their facts.
     *
     * @param list<array<string, mixed>> $rows in file order
     * @return Result<list<MediaComparisonFile>>
     */
    private function filesFromRows(array $rows): Result
    {
        /** @var array<int, array{row: array<string, mixed>, volume: int|null, entries: list<array{number: int, name: string, volume: int|null}>, aired: string}> $byId */
        $byId = [];
        foreach ($rows as $row) {
            $id = RowCast::int($row['id'] ?? 0);
            if (!isset($byId[$id])) {
                $byId[$id] = ['row' => $row, 'volume' => RowCast::nullableInt($row['volume_number'] ?? null), 'entries' => [], 'aired' => RowCast::string($row['release_date'] ?? null)];
            }
            $number = RowCast::nullableInt($row['entry_number'] ?? null);
            if ($number !== null) {
                $byId[$id]['entries'][] = ['number' => $number, 'name' => RowCast::string($row['entry_name'] ?? null), 'volume' => RowCast::nullableInt($row['volume_number'] ?? null)];
            }
        }
        if ($byId === []) {
            return Result::successWithArray([], 'No files to compare.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $facts = $this->readFacts(array_keys($byId));
        if ($facts->isFailure()) {
            return $facts;
        }
        /** @var array{general: array<int, array{duration: float|null, bitrate: int|null}>, tracks: array<int, list<MediaComparisonTrack>>, groups: array<int, string>, releases: array<int, array{quality: string, service: string, edition: string}>} $read */
        $read = $facts->getValue();

        $files = [];
        foreach ($byId as $id => $file) {
            $files[] = new MediaComparisonFile(
                id: $id,
                path: RowCast::string($file['row']['file_path'] ?? null),
                filename: RowCast::string($file['row']['filename'] ?? null),
                size: RowCast::int($file['row']['file_size'] ?? 0),
                mtime: RowCast::int($file['row']['file_mtime'] ?? 0),
                volume: $file['volume'],
                entries: $file['entries'],
                aired: $file['aired'],
                duration: $read['general'][$id]['duration'] ?? null,
                bitrate: $read['general'][$id]['bitrate'] ?? null,
                releaseGroup: $read['groups'][$id] ?? '',
                tracks: $read['tracks'][$id] ?? [],
                titleName: RowCast::string($file['row']['title_name'] ?? null),
                titleKind: RowCast::string($file['row']['title_kind'] ?? null),
                extra: $this->extraType($file['row']),
                quality: $read['releases'][$id]['quality'] ?? '',
                service: $read['releases'][$id]['service'] ?? '',
                edition: $read['releases'][$id]['edition'] ?? '',
                release: RowCast::string($file['row']['release'] ?? null),
                releaseEdition: RowCast::string($file['row']['release_edition'] ?? null),
            );
        }

        return Result::successWithArray($files, 'Files to compare loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The type of the extra a row's file is, read from its path, or empty when its line is not of
     * an extra, a side file of an extra counting as the extra's. An extra whose name no longer reads as one keeps its item and is an Extra.
     *
     * @param array<string, mixed> $row
     */
    private function extraType(array $row): string
    {
        if (RowCast::string($row['item_kind'] ?? null) !== MediaItemKind::EXTRA) {
            return '';
        }
        $role = $this->filmFileRoles->parse(RowCast::string($row['file_path'] ?? null), RowCast::string($row['title_path'] ?? null));

        return $role->isExtra() ? $role->label() : FilmFileRole::OtherExtra->label();
    }

    /**
     * A volume's merged name and summary, of the title's own edition, or the first media server's in use
     * that has a summary until a merge has filled it. About one season in five has a summary in a large library.
     *
     * @return Result<array{name: string, summary: string}>
     */
    public function volumeText(int $titleId, int $volume): Result
    {
        /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
        $row = $this->runner->fetchOne(
            "SELECT COALESCE(CASE WHEN mv.summary_id IS NULL THEN msv.title END, mv.name, '') AS name, s.value AS summary
               FROM media_volumes mv
               LEFT JOIN mediaserver_volumes msv ON msv.id = (SELECT x.id FROM mediaserver_volumes x
                    WHERE x.media_volume_id = mv.id AND x.summary_id IS NOT NULL" . MediaServerWinningRow::inUsePredicate('x') . " ORDER BY x.id LIMIT 1)" . MediaServerWinningRow::inUsePredicate('msv') . "
               JOIN shared_strings s ON s.id = COALESCE(mv.summary_id, msv.summary_id)
              WHERE mv.media_title_id = :title_id AND mv.number = :volume AND mv.edition = ''",
            [':title_id' => [$titleId, SQLITE3_INTEGER], ':volume' => [$volume, SQLITE3_INTEGER]],
            'volumeText',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithArray([
            'name' => trim(RowCast::string($value['name'] ?? null)),
            'summary' => trim(RowCast::string($value['summary'] ?? null)),
        ]);
    }

    /**
     * The runtime, bitrate, tracks, release group and release facts of each file, read 500
     * files at a time.
     *
     * @param list<int> $ids
     * @return Result<array{general: array<int, array{duration: float|null, bitrate: int|null}>, tracks: array<int, list<MediaComparisonTrack>>, groups: array<int, string>, releases: array<int, array{quality: string, service: string, edition: string}>}>
     */
    private function readFacts(array $ids): Result
    {
        $general = [];
        $video = [];
        $audio = [];
        $text = [];
        $groups = [];
        $fallbackGroups = [];
        $releases = [];
        foreach (array_chunk($ids, SettingsRegistry::MEDIA_COMPARISON_ID_CHUNK) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator('file'), SQLITE3_INTEGER);
            $category = LogCategory::forClass(self::class);
            $results = [
                'general' => $this->runner->fetchAll(
                    'SELECT media_file_id, duration, overall_bit_rate FROM mediainfo_general_tracks WHERE media_file_id IN (' . $in->sql . ')',
                    $in->bindings,
                    'readFacts:general',
                    $category,
                ),
                'video' => $this->runner->fetchAll(
                    'SELECT media_file_id, format, width, height, frame_rate, "default", forced, title, language_normalized
                       FROM mediainfo_video_tracks WHERE media_file_id IN (' . $in->sql . ') ORDER BY media_file_id, stream_order',
                    $in->bindings,
                    'readFacts:video',
                    $category,
                ),
                'audio' => $this->runner->fetchAll(
                    'SELECT media_file_id, format, format_profile, codec_id, format_additional_features, format_commercial_if_any,
                            channels, channel_positions, "default", forced, title, language_normalized
                       FROM mediainfo_audio_tracks WHERE media_file_id IN (' . $in->sql . ') ORDER BY media_file_id, stream_order',
                    $in->bindings,
                    'readFacts:audio',
                    $category,
                ),
                'text' => $this->runner->fetchAll(
                    'SELECT media_file_id, format, codec_id, "default", forced, title, language_normalized
                       FROM mediainfo_text_tracks WHERE media_file_id IN (' . $in->sql . ') ORDER BY media_file_id, stream_order',
                    $in->bindings,
                    'readFacts:text',
                    $category,
                ),
                // The app's own release facts, parsed from the name or edited, come first, and a
                // media manager's release group fills in where the app has none.
                'groups' => $this->runner->fetchAll(
                    'SELECT media_file_id, release_group, quality_name, streaming_service, edition
                       FROM media_file_releases WHERE media_file_id IN (' . $in->sql . ')',
                    $in->bindings,
                    'readFacts:groups',
                    $category,
                ),
                /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
                'fallback' => $this->runner->fetchAll(
                    "SELECT media_file_id, release_group FROM mediamanager_files
                      WHERE media_file_id IN (" . $in->sql . ") AND COALESCE(release_group, '') <> '' AND " . ConnectionInUseSql::predicate('connection_id') . ' ORDER BY id',
                    $in->bindings,
                    'readFacts:fallback',
                    $category,
                ),
            ];
            foreach ($results as $name => $result) {
                if ($result->isFailure()) {
                    return $result;
                }
                foreach ($result->getValue() as $row) {
                    $fileId = RowCast::int($row['media_file_id'] ?? 0);
                    switch ($name) {
                        case 'general':
                            $general[$fileId] = [
                                'duration' => RowCast::nullableFloat($row['duration'] ?? null),
                                'bitrate' => RowCast::nullableInt($row['overall_bit_rate'] ?? null),
                            ];
                            break;
                        case 'video':
                            $video[$fileId][] = self::track(MediaComparisonTrack::VIDEO, $row, MediaTrackLabels::video(
                                RowCast::nullableString($row['format'] ?? null),
                                RowCast::nullableInt($row['width'] ?? null),
                                RowCast::nullableInt($row['height'] ?? null),
                                RowCast::nullableFloat($row['frame_rate'] ?? null),
                            ));
                            break;
                        case 'audio':
                            $audio[$fileId][] = self::track(MediaComparisonTrack::AUDIO, $row, trim(MediaTrackLabels::audio(
                                RowCast::nullableString($row['format'] ?? null),
                                RowCast::nullableString($row['format_profile'] ?? null),
                                RowCast::nullableString($row['codec_id'] ?? null),
                                RowCast::nullableString($row['format_additional_features'] ?? null),
                                RowCast::nullableString($row['format_commercial_if_any'] ?? null),
                            ) . ' ' . ArrMediaInfoFormatter::audioChannels(
                                RowCast::nullableInt($row['channels'] ?? null),
                                RowCast::nullableString($row['channel_positions'] ?? null),
                            )));
                            break;
                        case 'text':
                            $text[$fileId][] = self::track(MediaComparisonTrack::SUBTITLE, $row, MediaTrackLabels::subtitle(
                                RowCast::nullableString($row['format'] ?? null),
                                RowCast::nullableString($row['codec_id'] ?? null),
                            ));
                            break;
                        case 'groups':
                            $group = trim(RowCast::string($row['release_group'] ?? null));
                            if ($group !== '') {
                                $groups[$fileId] = $group;
                            }
                            $releases[$fileId] = [
                                'quality' => trim(RowCast::string($row['quality_name'] ?? null)),
                                'service' => FieldValueNames::nameOf('release.streaming_service', trim(RowCast::string($row['streaming_service'] ?? null))),
                                'edition' => trim(RowCast::string($row['edition'] ?? null)),
                            ];
                            break;
                        default:
                            $fallbackGroups[$fileId] ??= trim(RowCast::string($row['release_group'] ?? null));
                    }
                }
            }
        }

        $tracks = [];
        foreach ($ids as $id) {
            $tracks[$id] = [...$video[$id] ?? [], ...$audio[$id] ?? [], ...$text[$id] ?? []];
        }

        return Result::successWithArray(['general' => $general, 'tracks' => $tracks, 'groups' => $groups + $fallbackGroups, 'releases' => $releases]);
    }

    /** @param array<string, mixed> $row */
    private static function track(string $kind, array $row, string $format): MediaComparisonTrack
    {
        return new MediaComparisonTrack(
            kind: $kind,
            language: strtoupper(trim(RowCast::string($row['language_normalized'] ?? null))),
            format: $format,
            title: trim(RowCast::string($row['title'] ?? null)),
            default: RowCast::int($row['default'] ?? 0) === 1,
            forced: RowCast::int($row['forced'] ?? 0) === 1,
        );
    }

    /**
     * Whether a file stored at $path is the one $folder names or sits under it. An empty
     * $folder keeps every file, and a $folder that is a file, as a loose film's title path is,
     * keeps that file but not one whose name merely starts the same.
     */
    private static function isAtOrUnder(string $path, string $folder): bool
    {
        $folder = rtrim($folder, '/');

        return $folder === '' || $path === $folder || str_starts_with($path, $folder . '/');
    }
}
