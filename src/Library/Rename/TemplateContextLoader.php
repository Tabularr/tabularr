<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\EpisodeTitles;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Identity\MediaItemKind;
use App\Library\Scanner\FilmFileRole;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaPartParser;
use App\MediaManager\MediaManagerLibraryBindingSql;
use App\MediaManager\MediaManagerTitleKinds;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\Repositories\MediaManagerFileCustomFormatSql;
use App\MediaManager\SeriesTypes\SeriesTypeRepository;

/**
 * Builds a TemplateContext for each media_file_id in a fixed number of statements per
 * chunk of {@see SettingsRegistry::TEMPLATE_CONTEXT_ID_CHUNK} ids.
 *
 * The engine does no I/O. This loader owns every display mapping.
 */
final class TemplateContextLoader implements TemplateContextSource
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly FilmFileRoleParser $filmFileRoles,
        private readonly ?TemplateFieldValueSource $templateFieldValueSource = null,
        private readonly MediaPartParser $partParser = new MediaPartParser(),
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * Every core `{group.field}` id {@see buildContext()} sets directly.
     *
     * {@see TemplateFieldValueSource} supplies the remaining column-catalog values.
     *
     * @var list<string>
     */
    public const array SUPPORTED_FIELDS = [
        'title.title', 'title.kind', 'title.release_year', 'title.release_date',
        'title.original_language', 'title.status', 'title.duration', 'title.tvdb_id',
        'title.tmdb_id', 'title.imdb_id', 'title.tvmaze_id', 'title.certification', 'title.studio',
        'volume.number', 'volume.name',
        'entry.number', 'entry.absolute_number', 'entry.name', 'entry.duration',
        'entry.release_date', 'entry.count',
        'file.filename', 'file.file_extension', 'file.file_size', 'file.file_mtime',
        'file.created_at', 'file.library_id', 'file.folder_name',
        'release.source', 'release.resolution', 'release.quality_name',
        'release.streaming_service', 'release.release_group', 'release.edition',
        'release.proper', 'release.repack', 'release.version', 'release.notes', 'release.revision_real',
        'mediamanager_title.original_title', 'mediamanager_title.tvdb_id', 'mediamanager_title.tmdb_id',
        'mediamanager_title.imdb_id', 'mediamanager_title.tvmaze_id',
        'mediamanager_file.quality_name', 'mediamanager_file.release_group', 'mediamanager_file.edition',
        'mediamanager_file.custom_formats',
        'general.format', 'general.duration',
        'video.format', 'video.codec_id', 'video.bit_depth', 'video.hdr_format',
        'video.width', 'video.height', 'video.language',
        'audio.format', 'audio.channels', 'audio.language',
    ];

    /**
     * Only the ids that have a media_files row are returned.
     *
     * A missing id is the caller's signal to skip that file. Synthesizing an empty context
     * for it renders every token blank, which is a rename to the bare extension.
     *
     * The catalog is asked only for `$fieldKeys`, and not at all when that is empty, because
     * reading every catalog field takes seconds for a thousand files.
     *
     * @param list<int> $mediaFileIds
     * @param list<string>|null $fieldKeys
     * @return Result<array<int, TemplateContext>>
     */
    #[\Override]
    public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithArray([], 'No file IDs.', LogLevel::Debug);
        }
        $ids = array_values(array_unique($mediaFileIds));

        $formats = $this->runner->fetchAll(
            'SELECT cf.remote_id, c.type AS service, cf.name, cf.include_when_renaming
               FROM mediamanager_custom_formats cf
               JOIN connections c ON c.id = cf.connection_id',
            [],
            'TemplateContextLoader custom formats',
            LogCategory::forClass(self::class),
        );
        if ($formats->isFailure()) {
            return $formats;
        }
        $formatIndex = self::indexCustomFormats($formats->getValue());

        $fieldValues = [];
        if ($this->templateFieldValueSource !== null && $fieldKeys !== []) {
            $loadedFields = $this->templateFieldValueSource->load($ids, $fieldKeys);
            if ($loadedFields->isFailure()) {
                return $loadedFields;
            }
            $fieldValues = $loadedFields->getValue();
        }

        $contexts = [];
        foreach (array_chunk($ids, SettingsRegistry::TEMPLATE_CONTEXT_ID_CHUNK) as $chunk) {
            $loaded = $this->loadChunk($chunk, $formatIndex);
            if ($loaded->isFailure()) {
                return $loaded;
            }
            foreach ($loaded->getValue() as $fileId => $context) {
                $contexts[$fileId] = TemplateContext::fromArray(
                    [...($fieldValues[$fileId] ?? []), ...$context->values],
                    $context->scope,
                    $context->episodeTitles,
                    $context->episodes,
                );
            }
        }

        return Result::successWithArray($contexts, 'Loaded ' . count($contexts) . ' template contexts.', LogLevel::Debug);
    }

    /**
     * @param non-empty-list<int> $ids
     * @param array<string, array<int, array{name: string, include: bool}>> $formatIndex
     * @return Result<array<int, TemplateContext>>
     */
    private function loadChunk(array $ids, array $formatIndex): Result
    {
        $in = SqlBoundValues::of($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $identitySql = $this->identitySql($in);
        $identity = $this->runner->fetchAll(
            $identitySql->sql,
            $identitySql->bindings,
            'TemplateContextLoader identity',
            LogCategory::forClass(self::class),
        );
        if ($identity->isFailure()) {
            return $identity;
        }

        $entryCounts = $this->runner->fetchAll(
            $this->entriesSql($in)->sql,
            $in->bindings,
            'TemplateContextLoader entries',
            LogCategory::forClass(self::class),
        );
        if ($entryCounts->isFailure()) {
            return $entryCounts;
        }

        $video = $this->runner->fetchAll(
            'SELECT media_file_id, stream_kind_order, stream_order, format, codec_id, encoded_library_name,
                    bit_depth, hdr_format, hdr_format_compatibility, width, height, language, language_normalized
               FROM mediainfo_video_tracks
              WHERE media_file_id IN (' . $in->sql . ')
              ORDER BY media_file_id, stream_kind_order, stream_order',
            $in->bindings,
            'TemplateContextLoader video',
            LogCategory::forClass(self::class),
        );
        if ($video->isFailure()) {
            return $video;
        }

        $audio = $this->runner->fetchAll(
            'SELECT media_file_id, stream_kind_order, stream_order, format, format_profile, codec_id,
                    format_additional_features, format_commercial_if_any, channels, channel_positions,
                    language, language_normalized
               FROM mediainfo_audio_tracks
              WHERE media_file_id IN (' . $in->sql . ')
              ORDER BY media_file_id, stream_kind_order, stream_order',
            $in->bindings,
            'TemplateContextLoader audio',
            LogCategory::forClass(self::class),
        );
        if ($audio->isFailure()) {
            return $audio;
        }

        $text = $this->runner->fetchAll(
            'SELECT media_file_id, language, language_normalized
               FROM mediainfo_text_tracks
              WHERE media_file_id IN (' . $in->sql . ')',
            $in->bindings,
            'TemplateContextLoader text',
            LogCategory::forClass(self::class),
        );
        if ($text->isFailure()) {
            return $text;
        }

        $videoByFile = self::groupByFileId($video->getValue());
        $audioByFile = self::groupByFileId($audio->getValue());
        $textByFile = self::groupByFileId($text->getValue());
        $entriesByFile = self::entriesByFileId($entryCounts->getValue());

        $contexts = [];
        foreach ($identity->getValue() as $row) {
            $fileId = RowCast::int($row['media_file_id'] ?? null);
            $contexts[$fileId] = $this->buildContext(
                $row,
                $videoByFile[$fileId] ?? [],
                $audioByFile[$fileId] ?? [],
                $textByFile[$fileId] ?? [],
                $formatIndex,
                $entriesByFile[$fileId] ?? [],
            );
        }

        return Result::successWithArray($contexts, 'Loaded a chunk of template contexts.', LogLevel::Debug);
    }

    /** One row for each entry of each file in `$in`, in the item's order. */
    private function entriesSql(SqlBoundValues $in): SqlFragment
    {
        return new SqlFragment('SELECT mf.id AS media_file_id, mei.media_entry_id AS entry_id, mev.number AS entry_season, me.number AS entry_number,
                COALESCE(me.absolute_number, mme.absolute_number) AS entry_absolute_number,
                ' . SeriesTypeRepository::absoluteNumberSql('me', 'mme') . ' AS entry_manager_absolute,
                COALESCE(me.name, mme.title) AS entry_name
            FROM media_files mf
            JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
            LEFT JOIN media_entries me ON me.id = mei.media_entry_id
            LEFT JOIN media_volumes mev ON mev.id = me.media_volume_id
            LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
            WHERE mf.id IN (' . $in->sql . ')
            ORDER BY mf.id, mei.position, me.number', $in->bindings);
    }

    /**
     * The identity row of each file in `$in`, with the type and the version of the media manager that
     * holds its title, or of the one that manages its library while none holds it.
     */
    private function identitySql(SqlBoundValues $in): SqlFragment
    {
        $library = MediaManagerLibraryBindingSql::forTitlePath('mt.title_path');

        return new SqlFragment('SELECT
                mf.id AS media_file_id, mmf.id AS mediamanager_file_id,
                mf.filename, mf.file_extension, mf.file_size, mf.file_mtime, mf.created_at, mf.library_id, mf.file_path,
                mt.title AS title_title, mt.kind AS title_kind, mt.release_year AS title_release_year, mt.artist AS title_artist,
                mtd.release_date AS title_release_date, mtd.original_language AS title_original_language,
                mtd.status AS title_status, mtd.duration AS title_duration, mt.tvdb_id AS title_tvdb_id,
                mt.tmdb_id AS title_tmdb_id, mt.imdb_id AS title_imdb_id, mt.tvmaze_id AS title_tvmaze_id,
                mtd.certification AS title_certification,
                mtd.studio AS title_studio, mtd.collection AS title_collection, mt.title_path AS title_title_path,
                mvo.number AS volume_number, mvo.name AS volume_name,
                me.number AS entry_number, me.absolute_number AS entry_absolute_number,
                me.name AS entry_name, me.duration AS entry_duration, me.release_date AS entry_release_date,
                mmf.release_group AS mmf_release_group, mmf.quality_name AS mmf_quality_name,
                mmf.quality_source AS mmf_quality_source, mmf.quality_resolution AS mmf_quality_resolution,
                ' . MediaManagerFileCustomFormatSql::remoteIdsJson('mmf') . ' AS mmf_custom_formats, mmf.edition AS mmf_edition, mmf.languages_json AS mmf_languages,
                mfr.source AS mfr_source, mfr.resolution AS mfr_resolution, mfr.quality_name AS mfr_quality_name,
                mfr.streaming_service AS mfr_streaming_service, mfr.release_group AS mfr_release_group,
                mfr.edition AS mfr_edition, mfr.proper AS mfr_proper, mfr.repack AS mfr_repack, mfr.version AS mfr_version,
                mfr.overrides_json AS mfr_overrides,
                mfr.notes AS mfr_notes, mfr.revision_real AS mfr_revision_real,
                mmt.tvdb_id AS mmt_tvdb_id, mmt.tmdb_id AS mmt_tmdb_id, mmt.imdb_id AS mmt_imdb_id, mmt.tvmaze_id AS mmt_tvmaze_id,
                mmt.original_title AS mmt_original_title, mmt.year AS mmt_year, mmt.certification AS mmt_certification,
                manager.type AS manager_type, manager_version.version AS manager_version,
                mme.title AS mme_title, mme.release_date AS mme_release_date, mme.absolute_number AS mme_absolute_number,
                mg.format AS general_format, mg.duration AS general_duration, mg.file_extension AS general_file_extension,
                mi.kind AS item_kind, mi.media_title_extra_id AS item_extra_id,
                (SELECT COUNT(DISTINCT parts.part_number)
                   FROM media_items parts
                   JOIN media_files pf ON pf.media_item_id = parts.id AND pf.deleted_at IS NULL
                  WHERE parts.media_title_id = mi.media_title_id AND parts.kind = \'' . MediaItemKind::MEDIA . '\') AS title_part_count,
                (SELECT COUNT(DISTINCT eparts.part_number)
                   FROM media_entry_items emei
                   JOIN media_items eparts ON eparts.id = emei.media_item_id
                   JOIN media_files epf ON epf.media_item_id = eparts.id AND epf.deleted_at IS NULL
                  WHERE emei.media_entry_id = me.id) AS entry_part_count
            FROM media_files mf
            LEFT JOIN media_items mi ON mi.id = mf.media_item_id
            LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
            LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id
            LEFT JOIN media_entry_items mei ON mei.media_item_id = mi.id AND mei.position = 1
            LEFT JOIN media_entries me ON me.id = mei.media_entry_id
            LEFT JOIN media_volumes mvo ON mvo.id = me.media_volume_id
            LEFT JOIN mediamanager_files mmf ON mmf.media_file_id = mf.id AND ' . ConnectionInUseSql::predicate('mmf.connection_id') . '
            LEFT JOIN media_file_releases mfr ON mfr.media_file_id = mf.id
            LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id
            LEFT JOIN mediamanager_titles mmt ON mmt.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
            LEFT JOIN connections manager ON manager.id = COALESCE(mmt.connection_id, ' . $library->sql . ')
            LEFT JOIN connection_versions manager_version ON manager_version.connection_config_key = manager.config_key
            LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
            WHERE mf.id IN (' . $in->sql . ')', $in->bindings + $library->bindings);
    }

    /**
     * How many parts the stack holds that the file is in among the other videos of its folder,
     * by Plex's stacking rule, or 1 when it is in none or the folder cannot be listed.
     */
    private function partsOnDisk(?string $path, MediaKind $kind): int
    {
        if ($path === null) {
            return 1;
        }
        $name = PathNormalizer::baseName($path);
        if (!$this->partParser->mayStack($name, $kind)) {
            return 1;
        }
        $entries = @FolderListing::scan(WindowsLongPath::forPhp(dirname($path)));
        if ($entries === false) {
            return 1;
        }
        $siblings = [];
        foreach ($entries as $entry) {
            if ($entry !== $name && SidecarFiles::isVideo($entry) && is_file(WindowsLongPath::forPhp(PathNormalizer::join(dirname($path), $entry)))) {
                $siblings[] = $entry;
            }
        }
        $parts = 1;
        foreach ($this->partParser->stacks($name, $siblings, $kind) as $stack) {
            $parts = max($parts, count($stack->namesByPart));
        }

        return $parts;
    }

    /**
     * What a movie's file is to its film, which the engine reads to leave an extra and a disc's
     * own files their names. A file on an extra's item is an extra even when its name, such as
     * a suffix extra's subtitle, no longer reads as one.
     */
    private function filmRole(?MediaKind $scope, ?string $path, string $titlePath, string $itemKind): FilmFileRole
    {
        $role = $scope === MediaKind::Movie && $path !== null && $titlePath !== ''
            ? $this->filmFileRoles->parse($path, $titlePath)
            : FilmFileRole::Feature;

        return $itemKind === MediaItemKind::EXTRA && !$role->isExtra() ? FilmFileRole::OtherExtra : $role;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $videoRows
     * @param list<array<string, mixed>> $audioRows
     * @param list<array<string, mixed>> $textRows
     * @param array<string, array<int, array{name: string, include: bool}>> $formatIndex
     * @param list<array{season: ?int, number: ?int, absolute: ?int, name: ?string, managerAbsolute: ?int}> $entries The entries the
     *     file's media item covers, in order.
     */
    private function buildContext(
        array $row,
        array $videoRows,
        array $audioRows,
        array $textRows,
        array $formatIndex,
        array $entries,
    ): TemplateContext {
        $values = [];
        $title = RowCast::nullableString($row['title_title'] ?? null) ?? '';
        $kind = RowCast::nullableString($row['title_kind'] ?? null);
        $scope = MediaKind::fromTitleKind($kind);
        $year = RowCast::nullableInt($row['title_release_year'] ?? null) ?? RowCast::nullableInt($row['mmt_year'] ?? null);
        $sceneName = RowCast::string($row['filename'] ?? null);

        $values['title.title'] = $title === '' ? null : $title;
        $values['title.kind'] = $kind;
        $values['title.release_year'] = $year;
        $values['title.release_date'] = RowCast::nullableString($row['title_release_date'] ?? null);
        $values['title.original_language'] = RowCast::nullableString($row['title_original_language'] ?? null);
        $values['title.status'] = RowCast::nullableString($row['title_status'] ?? null);
        $values['title.duration'] = RowCast::nullableFloat($row['title_duration'] ?? null);
        $values['title.tvdb_id'] = RowCast::nullableInt($row['title_tvdb_id'] ?? null);
        $values['title.tmdb_id'] = RowCast::nullableInt($row['title_tmdb_id'] ?? null);
        $values['title.imdb_id'] = RowCast::nullableString($row['title_imdb_id'] ?? null);
        $values['title.tvmaze_id'] = RowCast::nullableInt($row['title_tvmaze_id'] ?? null);
        $values['title.certification'] = RowCast::nullableString($row['title_certification'] ?? null);
        $values['title.studio'] = RowCast::nullableString($row['title_studio'] ?? null);
        $values['volume.number'] = RowCast::nullableInt($row['volume_number'] ?? null);
        $values['volume.name'] = RowCast::nullableString($row['volume_name'] ?? null);
        $values['entry.number'] = RowCast::nullableInt($row['entry_number'] ?? null);
        $values['entry.absolute_number'] = RowCast::nullableInt($row['entry_absolute_number'] ?? null)
            ?? RowCast::nullableInt($row['mme_absolute_number'] ?? null);
        $values['entry.name'] = RowCast::nullableString($row['entry_name'] ?? null)
            ?? RowCast::nullableString($row['mme_title'] ?? null);
        $values['entry.duration'] = RowCast::nullableFloat($row['entry_duration'] ?? null);
        $values['entry.release_date'] = RowCast::nullableString($row['entry_release_date'] ?? null)
            ?? RowCast::nullableString($row['mme_release_date'] ?? null);
        $values['entry.count'] = count($entries);

        $values['file.filename'] = RowCast::nullableString($row['filename'] ?? null);
        $values['file.file_extension'] = RowCast::nullableString($row['file_extension'] ?? null);
        $values['file.file_size'] = RowCast::nullableInt($row['file_size'] ?? null);
        $values['file.file_mtime'] = RowCast::nullableInt($row['file_mtime'] ?? null);
        $values['file.created_at'] = RowCast::nullableString($row['created_at'] ?? null);
        $values['file.library_id'] = RowCast::nullableInt($row['library_id'] ?? null);
        $path = RowCast::nullableString($row['file_path'] ?? null);
        $values['file.folder_name'] = $path === null ? null : basename(dirname(PathNormalizer::toUnix($path)));
        // A side file of an extra is the extra's as its video is.
        $itemKind = ($row['item_extra_id'] ?? null) !== null ? MediaItemKind::EXTRA : RowCast::string($row['item_kind'] ?? null);
        $role = $this->filmRole($scope, $path, RowCast::string($row['title_title_path'] ?? null), $itemKind);
        if ($role !== FilmFileRole::Feature) {
            $values[FilenameTemplateEngine::FILM_ROLE_KEY] = $role->value;
        }
        // A film in parts holds a live video on lines of more than one part number, and an episode
        // in parts holds a live file on lines of more than one part number. Two copies of a film
        // are two lines of one part number, and two lines of one episode and part are a file that
        // also holds the next episode and a file of that episode alone, so neither is parts. A side
        // file of the film counts its parts too, and an extra's does not. The folder's names count
        // too, because a run over files no scan has read registers each file only when it reaches
        // it, so a pt1 comes before the library knows its pt2.
        if ($scope === MediaKind::Movie && $itemKind !== MediaItemKind::EXTRA) {
            $partCount = max(RowCast::int($row['title_part_count'] ?? null), $this->partsOnDisk($path, $scope));
            if ($partCount > 1) {
                $values[FilenameTemplateEngine::FILM_PARTS_KEY] = $partCount;
            }
        }
        if ($scope === MediaKind::Series) {
            $entryPartCount = max(RowCast::int($row['entry_part_count'] ?? null), $this->partsOnDisk($path, $scope));
            if ($entryPartCount > 1) {
                $values[FilenameTemplateEngine::EPISODE_PARTS_KEY] = $entryPartCount;
            }
            if ($entries !== [] && !in_array(null, array_column($entries, 'managerAbsolute'), true)) {
                $values[FilenameTemplateEngine::ABSOLUTE_NUMBERS_KEY] = true;
            }
        }

        $values['release.source'] = RowCast::nullableString($row['mfr_source'] ?? null);
        $values['release.resolution'] = RowCast::nullableInt($row['mfr_resolution'] ?? null);
        $values['release.quality_name'] = RowCast::nullableString($row['mfr_quality_name'] ?? null);
        $values['release.streaming_service'] = RowCast::nullableString($row['mfr_streaming_service'] ?? null);
        $values['release.release_group'] = RowCast::nullableString($row['mfr_release_group'] ?? null);
        $values['release.edition'] = RowCast::nullableString($row['mfr_edition'] ?? null);
        // A `{release.proper}` chip prints the word, because `1` in a filename says
        // nothing. A false flag prints nothing at all rather than `0`.
        $values['release.proper'] = RowCast::bool($row['mfr_proper'] ?? null) ? 'Proper' : null;
        $values['release.repack'] = RowCast::bool($row['mfr_repack'] ?? null) ? 'Repack' : null;
        $values['release.version'] = RowCast::nullableString($row['mfr_version'] ?? null);
        $values['release.notes'] = RowCast::nullableString($row['mfr_notes'] ?? null);
        $values['release.revision_real'] = RowCast::nullableInt($row['mfr_revision_real'] ?? null);

        $overridesJson = RowCast::string($row['mfr_overrides'] ?? '[]');
        $overrides = trim($overridesJson) === '' ? [] : Json::decodeValue($overridesJson, $jsonError);
        if (!is_array($overrides)) {
            $this->logger->warning(StoredJsonProblem::row('media_file_releases', 'overrides_json', RowCast::int($row['media_file_id'] ?? $row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no release overrides'), LogCategory::forClass(self::class));
            $overrides = [];
        }
        $qualityTitle = $this->releaseValue($row, $overrides, 'quality_name');
        $proper = $this->qualityProper($row);
        $releaseGroup = $this->releaseValue($row, $overrides, 'release_group');
        $edition = $this->releaseValue($row, $overrides, 'edition');
        $tvdb = RowCast::nullableInt($row['title_tvdb_id'] ?? null) ?? RowCast::nullableInt($row['mmt_tvdb_id'] ?? null);
        $tmdb = RowCast::nullableInt($row['title_tmdb_id'] ?? null) ?? RowCast::nullableInt($row['mmt_tmdb_id'] ?? null);
        $imdb = RowCast::nullableString($row['title_imdb_id'] ?? null) ?? RowCast::nullableString($row['mmt_imdb_id'] ?? null);
        $tvmaze = RowCast::nullableInt($row['title_tvmaze_id'] ?? null) ?? RowCast::nullableInt($row['mmt_tvmaze_id'] ?? null);
        $cert = RowCast::nullableString($row['title_certification'] ?? null)
            ?? RowCast::nullableString($row['mmt_certification'] ?? null);
        $originalTitle = RowCast::nullableString($row['mmt_original_title'] ?? null);
        // A clean title has the letters its media manager writes, which Sonarr 4 keeps as they are.
        $letters = CleanTitleLetters::of($scope, RowCast::string($row['manager_type'] ?? null), RowCast::string($row['manager_version'] ?? null));
        $names = count($entries) > 1 ? self::entryNames($entries) : [];
        $episodeTitles = ArrNameFormatter::episodeTitles($names);
        $episodeCleanTitles = array_map(static fn(string $episodeTitle): string => ArrNameFormatter::cleanTitle($episodeTitle, $letters), $episodeTitles);
        $episodeName = is_string($values['entry.name']) ? ArrNameFormatter::episodeTitle(trim($values['entry.name'])) : null;
        $airDate = self::airDateSpaces(is_string($values['entry.release_date'] ?? null) ? $values['entry.release_date'] : null);

        $values['seriestitle'] = $title === '' ? null : $title;
        $values['movietitle'] = $values['seriestitle'];
        $values['seriescleantitle'] = $title === '' ? null : ArrNameFormatter::cleanTitle($title, $letters);
        $values['moviecleantitle'] = $values['seriescleantitle'];
        $values['seriestitleyear'] = $title === '' ? null : ArrNameFormatter::titleYear($title, $year);
        $values['seriescleantitleyear'] = $title === '' ? null : ArrNameFormatter::cleanTitle(ArrNameFormatter::titleYear($title, $year), $letters);
        $values['seriestitlewithoutyear'] = $title === '' ? null : ArrNameFormatter::titleWithoutYear($title);
        $values['seriescleantitlewithoutyear'] = $title === '' ? null : ArrNameFormatter::cleanTitle(ArrNameFormatter::titleWithoutYear($title), $letters);
        $values['seriestitlethe'] = $title === '' ? null : ArrNameFormatter::titleThe($title);
        $values['seriescleantitlethe'] = $title === '' ? null : ArrNameFormatter::cleanTitleThe($title, $letters);
        $values['movietitlethe'] = $values['seriestitlethe'];
        $values['moviecleantitlethe'] = $values['seriescleantitlethe'];
        $values['seriestitletheyear'] = $title === '' ? null : ArrNameFormatter::titleYear(ArrNameFormatter::titleThe($title), $year);
        $values['seriescleantitletheyear'] = $title === '' ? null : ArrNameFormatter::cleanTitleThe(ArrNameFormatter::titleYear($title, $year), $letters);
        $values['seriestitlethewithoutyear'] = $title === '' ? null : ArrNameFormatter::titleWithoutYear(ArrNameFormatter::titleThe($title));
        $values['seriescleantitlethewithoutyear'] = $title === '' ? null : ArrNameFormatter::cleanTitleThe(ArrNameFormatter::titleWithoutYear($title), $letters);
        $values['seriestitlefirstcharacter'] = $title === '' ? null : ArrNameFormatter::titleFirstCharacter(ArrNameFormatter::titleThe($title));
        $values['movietitlefirstcharacter'] = $values['seriestitlefirstcharacter'];
        $values['seriesyear'] = $year;
        $values['releaseyear'] = $year;
        $values['season'] = $values['volume.number'];
        $values['episode'] = self::lowest($entries, 'number') ?? $values['entry.number'];
        $values['absolute'] = self::lowest($entries, 'absolute') ?? $values['entry.absolute_number'];
        [$values['lastepisode'], $values['lastabsolute']] = self::lastNumbers($entries);
        $values['airdate'] = $airDate;
        // Sonarr joins the titles of a file of two or more episodes with a plus sign and its clean
        // titles with "and", and it shortens them by the first and the last one.
        $values['episodetitle'] = $episodeTitles === [] ? $episodeName : implode(' + ', $episodeTitles);
        $values['episodecleantitle'] = match (true) {
            $episodeCleanTitles !== [] => implode(' and ', $episodeCleanTitles),
            $episodeName !== null      => ArrNameFormatter::cleanTitle($episodeName, $letters),
            default                    => null,
        };
        if ($episodeTitles !== []) {
            $values['episodetitle:first'] = $episodeTitles[0];
            $values['episodetitle:last'] = $episodeTitles[count($episodeTitles) - 1];
            $values['episodecleantitle:first'] = $episodeCleanTitles[0];
            $values['episodecleantitle:last'] = $episodeCleanTitles[count($episodeCleanTitles) - 1];
        }
        $values['artistname'] = RowCast::nullableString($row['title_artist'] ?? null);
        $values['albumtitle'] = $values['seriestitle'];
        $values['medium'] = $values['volume.number'];
        $values['track'] = $values['entry.number'];
        $values['tracktitle'] = $names === []
            ? $episodeName
            : implode(' and ', array_values(array_unique(array_map(ArrNameFormatter::episodeTitle(...), $names))));
        $values['releasegroup'] = $releaseGroup;
        $values['qualitytitle'] = $qualityTitle;
        $values['qualityproper'] = $proper;
        $values['qualityfull'] = self::joinNonEmpty([$qualityTitle, $proper, null]);
        $values['editiontags'] = $edition === null ? null : self::editionLabel($edition);
        $values['imdbid'] = $imdb;
        $values['tvdbid'] = $tvdb;
        $values['tmdbid'] = $tmdb;
        $values['tvmazeid'] = $tvmaze;
        $values['moviecertification'] = $cert;
        $collection = RowCast::nullableString($row['title_collection'] ?? null);
        $collection = $collection === null || trim($collection) === '' ? null : $collection;
        $values['moviecollection'] = $collection;
        $values['moviecollectionthe'] = $collection === null ? null : ArrNameFormatter::titleThe($collection);
        $values['moviecleancollectionthe'] = $collection === null ? null : ArrNameFormatter::cleanTitleThe($collection, $letters);
        $values['movieoriginaltitle'] = $originalTitle;
        $values['moviecleanoriginaltitle'] = $originalTitle === null ? null : ArrNameFormatter::cleanTitle($originalTitle, $letters);
        $values['mediamanager_title.original_title'] = $originalTitle;
        $values['mediamanager_title.tvdb_id'] = RowCast::nullableInt($row['mmt_tvdb_id'] ?? null);
        $values['mediamanager_title.tmdb_id'] = RowCast::nullableInt($row['mmt_tmdb_id'] ?? null);
        $values['mediamanager_title.imdb_id'] = RowCast::nullableString($row['mmt_imdb_id'] ?? null);
        $values['mediamanager_title.tvmaze_id'] = RowCast::nullableInt($row['mmt_tvmaze_id'] ?? null);
        $values['mediamanager_file.quality_name'] = RowCast::nullableString($row['mmf_quality_name'] ?? null);
        $values['mediamanager_file.release_group'] = RowCast::nullableString($row['mmf_release_group'] ?? null);
        $values['mediamanager_file.edition'] = RowCast::nullableString($row['mmf_edition'] ?? null);
        $values['general.format'] = RowCast::nullableString($row['general_format'] ?? null);
        $values['general.duration'] = RowCast::nullableFloat($row['general_duration'] ?? null);

        $primaryVideo = $videoRows[0] ?? null;
        $primaryAudio = $audioRows[0] ?? null;
        $videoCodec = $primaryVideo === null ? '' : ArrMediaInfoFormatter::videoCodec(
            RowCast::nullableString($primaryVideo['format'] ?? null),
            RowCast::nullableString($primaryVideo['codec_id'] ?? null),
            RowCast::nullableString($primaryVideo['encoded_library_name'] ?? null),
            $sceneName,
        );
        $audioCodec = $primaryAudio === null ? '' : ArrMediaInfoFormatter::audioCodec(
            RowCast::nullableString($primaryAudio['format'] ?? null),
            RowCast::nullableString($primaryAudio['format_profile'] ?? null),
            RowCast::nullableString($primaryAudio['codec_id'] ?? null),
            RowCast::nullableString($primaryAudio['format_additional_features'] ?? null),
            RowCast::nullableString($primaryAudio['format_commercial_if_any'] ?? null),
        );
        $audioChannels = $primaryAudio === null ? '' : ArrMediaInfoFormatter::audioChannels(
            RowCast::nullableInt($primaryAudio['channels'] ?? null),
            RowCast::nullableString($primaryAudio['channel_positions'] ?? null),
        );
        $hdrFormat = $primaryVideo === null ? null : ArrMediaInfoFormatter::hdrFormatWithCompatibility(
            RowCast::nullableString($primaryVideo['hdr_format'] ?? null),
            RowCast::nullableString($primaryVideo['hdr_format_compatibility'] ?? null),
        );
        $hdrType = ArrMediaInfoFormatter::videoDynamicRangeType($hdrFormat);
        $bitDepth = $primaryVideo === null ? '' : ArrMediaInfoFormatter::videoBitDepth(
            RowCast::nullableInt($primaryVideo['bit_depth'] ?? null),
        );
        $values['mediainfovideo'] = $videoCodec === '' ? null : $videoCodec;
        $values['mediainfovideocodec'] = $values['mediainfovideo'];
        $values['mediainfovideobitdepth'] = $bitDepth === '' ? null : $bitDepth;
        $values['mediainfoaudio'] = $audioCodec === '' ? null : $audioCodec;
        $values['mediainfoaudiocodec'] = $values['mediainfoaudio'];
        $values['mediainfoaudiochannels'] = $audioChannels === '' ? null : $audioChannels;
        $values['mediainfovideodynamicrangetype'] = $hdrType === '' ? null : $hdrType;
        $values['mediainfovideodynamicrange'] = $primaryVideo === null
            ? null
            : (ArrMediaInfoFormatter::videoDynamicRange($hdrFormat) ?: null);
        $audioLangs = self::languageCodes($audioRows);
        $textLangs = self::languageCodes($textRows);
        $audioLangToken = ArrMediaInfoFormatter::languageToken($audioLangs, true, true);
        $audioLangAll = ArrMediaInfoFormatter::languageToken($audioLangs, false, true);
        $subLangToken = ArrMediaInfoFormatter::languageToken($textLangs, false, true);
        $values['mediainfoaudiolanguages'] = $audioLangToken === '' ? null : $audioLangToken;
        $values['mediainfoaudiolanguagesall'] = $audioLangAll === '' ? null : $audioLangAll;
        $values['mediainfosubtitlelanguages'] = $subLangToken === '' ? null : $subLangToken;
        $values['mediainfosubtitlelanguagesall'] = $values['mediainfosubtitlelanguages'];
        $simple = self::joinNonEmpty([$videoCodec === '' ? null : $videoCodec, $audioCodec === '' ? null : $audioCodec]);
        $values['mediainfosimple'] = $simple;
        $full = self::joinNonEmpty([
            $videoCodec === '' ? null : $videoCodec,
            $audioCodec === '' ? null : $audioCodec,
            $audioLangToken === '' ? null : $audioLangToken,
            $subLangToken === '' ? null : $subLangToken,
        ]);
        $values['mediainfofull'] = $full;

        if ($primaryVideo !== null) {
            $values['video.format'] = RowCast::nullableString($primaryVideo['format'] ?? null);
            $values['video.codec_id'] = RowCast::nullableString($primaryVideo['codec_id'] ?? null);
            $values['video.bit_depth'] = RowCast::nullableInt($primaryVideo['bit_depth'] ?? null);
            $values['video.hdr_format'] = RowCast::nullableString($primaryVideo['hdr_format'] ?? null);
            $values['video.width'] = RowCast::nullableInt($primaryVideo['width'] ?? null);
            $values['video.height'] = RowCast::nullableInt($primaryVideo['height'] ?? null);
            $values['video.language'] = RowCast::nullableString($primaryVideo['language'] ?? null);
        }
        if ($primaryAudio !== null) {
            $values['audio.format'] = RowCast::nullableString($primaryAudio['format'] ?? null);
            $values['audio.channels'] = RowCast::nullableInt($primaryAudio['channels'] ?? null);
            $values['audio.language'] = RowCast::nullableString($primaryAudio['language'] ?? null);
        }

        $this->putCustomFormats(
            $values,
            RowCast::string($row['mmf_custom_formats'] ?? null),
            $scope,
            $formatIndex,
            RowCast::int($row['mediamanager_file_id'] ?? null),
        );

        return TemplateContext::fromArray($values, $scope, count($episodeTitles) < 2 ? null : new EpisodeTitles($episodeTitles, $episodeCleanTitles), self::episodesOf($entries));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function qualityProper(array $row): ?string
    {
        $version = RowCast::nullableString($row['mfr_version'] ?? null);
        if ($version !== null) {
            return $version;
        }
        if (RowCast::bool($row['mfr_proper'] ?? null)) {
            return 'Proper';
        }

        return null;
    }

    /**
     * Prefers a local override, then the media manager value, then the parsed release value.
     *
     * A cleared override returns null rather than falling through to the remote value.
     *
     * @param array<string, mixed> $row
     * @param array<mixed> $overrides
     */
    private function releaseValue(array $row, array $overrides, string $field): ?string
    {
        if (in_array($field, $overrides, true)) {
            return RowCast::nullableString($row['mfr_' . $field] ?? null);
        }
        return RowCast::nullableString($row['mmf_' . $field] ?? null) ?? RowCast::nullableString($row['mfr_' . $field] ?? null);
    }

    /**
     * @param array<string, bool|float|int|string|null> $values
     * @param array<string, array<int, array{name: string, include: bool}>> $formatIndex
     */
    private function putCustomFormats(array &$values, string $json, ?MediaKind $kind, array $formatIndex, int $fileId): void
    {
        $ids = trim($json) === '' ? [] : Json::decodeValue($json, $jsonError);
        if (!is_array($ids)) {
            $this->logger->warning(StoredJsonProblem::row('mediamanager_files', 'custom_formats_json', $fileId, $jsonError ?? 'Expected an array or object.', 'no custom formats'), LogCategory::forClass(self::class));
            $ids = [];
        }
        $type = $kind === null ? null : (MediaManagerTitleKinds::typesFor($kind)[0] ?? null);
        $names = [];
        foreach ($ids as $id) {
            if (!is_int($id) && !is_numeric($id)) {
                continue;
            }
            $remoteId = (int) $id;
            $row = null;
            if ($type !== null && isset($formatIndex[$type][$remoteId])) {
                $row = $formatIndex[$type][$remoteId];
            } else {
                foreach ($formatIndex as $byId) {
                    if (isset($byId[$remoteId])) {
                        $row = $byId[$remoteId];
                        break;
                    }
                }
            }
            if ($row === null || $row['include'] !== true) {
                continue;
            }
            $names[] = $row['name'];
            $values['customformat:' . $row['name']] = $row['name'];
        }
        sort($names, SORT_STRING);
        $values['customformats'] = $names === [] ? null : implode(' ', $names);
        $values['mediamanager_file.custom_formats'] = $values['customformats'];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private static function groupByFileId(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $id = RowCast::int($row['media_file_id'] ?? null);
            $grouped[$id][] = $row;
        }

        return $grouped;
    }

    /**
     * Each file's entries in order, one per entry however many rows name it.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array{season: ?int, number: ?int, absolute: ?int, name: ?string, managerAbsolute: ?int}>>
     */
    private static function entriesByFileId(array $rows): array
    {
        $entries = [];
        $seen = [];
        foreach ($rows as $row) {
            $fileId = RowCast::int($row['media_file_id'] ?? null);
            $entryId = RowCast::int($row['entry_id'] ?? null);
            if (isset($seen[$fileId][$entryId])) {
                continue;
            }
            $seen[$fileId][$entryId] = true;
            $entries[$fileId][] = [
                'season'   => RowCast::nullableInt($row['entry_season'] ?? null),
                'number'   => RowCast::nullableInt($row['entry_number'] ?? null),
                'absolute' => RowCast::nullableInt($row['entry_absolute_number'] ?? null),
                'name'     => RowCast::nullableString($row['entry_name'] ?? null),
                'managerAbsolute' => RowCast::nullableInt($row['entry_manager_absolute'] ?? null),
            ];
        }

        return $entries;
    }

    /**
     * The last episode and absolute number of a file holding two or more episodes in a row,
     * which the engine writes as a range such as `S01E01-E03`.
     *
     * A number is null for a file of one episode, or when the numbers have a gap or a blank,
     * because no range names episodes 1 and 3 alone.
     *
     * @param list<array{season: ?int, number: ?int, absolute: ?int, name: ?string, managerAbsolute: ?int}> $entries
     * @return array{0: ?int, 1: ?int}
     */
    private static function lastNumbers(array $entries): array
    {
        if (count($entries) < 2) {
            return [null, null];
        }

        return [
            count(array_unique(array_column($entries, 'season'))) === 1 ? self::lastOfARun(array_column($entries, 'number')) : null,
            self::lastOfARun(array_column($entries, 'absolute')),
        ];
    }

    /**
     * The lowest of the file's episode numbers, whatever order its entries are linked in, or
     * null when the file holds one episode or an entry has no number.
     *
     * @param list<array{season: ?int, number: ?int, absolute: ?int, name: ?string, managerAbsolute: ?int}> $entries
     * @param 'number'|'absolute' $key
     */
    private static function lowest(array $entries, string $key): ?int
    {
        $numbers = array_filter(array_column($entries, $key), is_int(...));

        return count($entries) > 1 && count($numbers) === count($entries) ? min($numbers) : null;
    }

    /**
     * Each episode the file holds, as its season and its number, or none where one has no number.
     *
     * @param list<array{season: ?int, number: ?int, absolute: ?int, name: ?string, managerAbsolute: ?int}> $entries
     * @return list<array{int, int}>
     */
    private static function episodesOf(array $entries): array
    {
        $episodes = [];
        foreach ($entries as $entry) {
            if ($entry['season'] === null || $entry['number'] === null) {
                return [];
            }
            $episodes[] = [$entry['season'], $entry['number']];
        }

        return $episodes;
    }

    /** @param list<?int> $numbers */
    private static function lastOfARun(array $numbers): ?int
    {
        if (in_array(null, $numbers, true)) {
            return null;
        }
        /** @var list<int> $numbers */
        $sorted = $numbers;
        sort($sorted);
        foreach ($sorted as $index => $number) {
            if ($number !== $sorted[0] + $index) {
                return null;
            }
        }

        return $sorted[count($sorted) - 1];
    }

    /**
     * The stored titles of the file's episodes, in order, without the ones that have none.
     *
     * @param list<array{season: ?int, number: ?int, absolute: ?int, name: ?string, managerAbsolute: ?int}> $entries
     * @return list<string>
     */
    private static function entryNames(array $entries): array
    {
        return array_values(array_filter(
            array_map(static fn(array $entry): string => trim($entry['name'] ?? ''), $entries),
            static fn(string $name): bool => $name !== '',
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<int, array{name: string, include: bool}>>
     */
    private static function indexCustomFormats(array $rows): array
    {
        $index = [];
        foreach ($rows as $row) {
            $type = RowCast::string($row['service'] ?? null);
            $id = RowCast::int($row['remote_id'] ?? null);
            $index[$type][$id] = [
                'name' => RowCast::string($row['name'] ?? null),
                'include' => RowCast::int($row['include_when_renaming'] ?? null) === 1,
            ];
        }

        return $index;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function languageCodes(array $rows): array
    {
        $codes = [];
        foreach ($rows as $row) {
            $code = RowCast::nullableString($row['language_normalized'] ?? null)
                ?? RowCast::nullableString($row['language'] ?? null);
            if ($code !== null) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private static function airDateSpaces(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $match) === 1) {
            return $match[1] . ' ' . $match[2] . ' ' . $match[3];
        }

        return $date;
    }

    private static function editionLabel(string $edition): string
    {
        $label = ucwords(strtolower($edition));
        $replaced = preg_replace_callback(
            '/\b(IMAX|3D|SDR|HDR|DV)\b/i',
            static fn(array $m): string => strtoupper($m[1]),
            $label,
        );

        return is_string($replaced) ? $replaced : $edition;
    }

    /**
     * @param list<?string> $parts
     */
    private static function joinNonEmpty(array $parts): ?string
    {
        $kept = [];
        foreach ($parts as $part) {
            if ($part !== null && trim($part) !== '') {
                $kept[] = trim($part);
            }
        }

        return $kept === [] ? null : implode(' ', $kept);
    }
}
