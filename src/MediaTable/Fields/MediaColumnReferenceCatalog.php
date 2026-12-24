<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Connections\Registry\ConnectionInUseSql;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\SharedStrings;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\VisibleText;
use App\Library\Extensions\FileTypeName;
use App\Library\Files\LibraryOfPathSql;
use App\Library\TitleNames\TitleNameKind;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\MainVideoStream;
use App\MediaInfo\VideoResolution;
use App\MediaManager\Repositories\MediaManagerFileCustomFormatSql;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerCalendarDay;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Presets\ColumnShowsFor;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Nfo\Source\NfoColumnGroups;

class MediaColumnReferenceCatalog
{
    /**
     * Memoized {@see columns()}. That method's docblock says why holding it for the whole
     * process is correct.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $columnsMemo = null;

    /** @var array<string, string>|null the key of the first column of each sort key, by the sort key */
    private static ?array $sortedColumnsMemo = null;

    /**
     * Memoized {@see sqlSelectExpressions()} (the whole-catalog projection).
     *
     * @var string[]|null
     */
    private static ?array $sqlSelectExpressionsMemo = null;

    /**
     * Memoized {@see groupedBuilderOptions()}.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private static ?array $groupedBuilderOptionsMemo = null;

    /**
     * Memoized group maps whose media-server half is generated from
     * {@see MediaServerColumnGroups} rather than spelled out. Same purity argument as
     * {@see columns()}: the generator folds over enum cases and class constants only.
     *
     * @var array<string, string>|null
     */
    private static ?array $groupTablesMemo = null;

    /** @var array<string, string>|null */
    private static ?array $groupAliasesMemo = null;

    /** @var array<string, string>|null */
    private static ?array $groupLabelsMemo = null;

    /** @var array<string, string[]>|null */
    private static ?array $groupColumnsMemo = null;

    /** @var array<string, array{0: string, 1: string}>|null */
    private static ?array $groupHeaderTagsMemo = null;

    /**
     * The condition a row of the group's track table under `$alias` meets to be one of the
     * group's tracks, joined after a leading ` AND `, or '' for a group that takes every row. The
     * Video section takes a file's video streams and never a cover image stored as a video track,
     * {@see MainVideoStream}, so every column, filter, style, and count of the section reads the
     * picture a person watches.
     */
    public static function trackRowCondition(string $group, string $alias): string
    {
        return $group === 'video' ? ' AND ' . MainVideoStream::sqlCondition($alias) : '';
    }

    /**
     * Groups whose backing table is fixed. The media-server groups, meaning the unified
     * `mediaserver_*` group plus one subgroup per service, are not here. They are
     * generated from {@see MediaServerColumnGroups}, so a new service adds itself. Read
     * the complete map through {@see groupTables()} rather than this constant.
     *
     * @var array<string, string>
     */
    private const array BASE_GROUP_TABLES = [
        'file'           => 'media_files',
        'general'        => 'mediainfo_general_tracks',
        'video'          => 'mediainfo_video_tracks',
        'audio'          => 'mediainfo_audio_tracks',
        'text'           => 'mediainfo_text_tracks',
        'title'          => 'media_titles',
        'mediamanager_title'  => 'mediamanager_titles',
        'volume'         => 'media_volumes',
        'entry'          => 'media_entries',
        'mediamanager_volume' => 'mediamanager_volumes',
        'mediamanager_entry'  => 'mediamanager_entries',
        'mediamanager_file'   => 'mediamanager_files',
        'release'        => 'media_file_releases',
        'music'          => 'mediainfo_music_tags',
        // A presence proxy only. Every people column is a derived union over
        // media_title_people and media_entry_people. See unifiedPeopleConcatExpression.
        'people'         => 'media_title_people',
    ];

    /**
     * Aliases for the fixed groups. Media-server aliases are generated, so read the
     * complete map through {@see groupAliases()}.
     *
     * @var array<string, string>
     */
    private const array BASE_GROUP_ALIASES = [
        'file'           => 'mf',
        'general'        => 'mg',
        'video'          => 'mv',
        'audio'          => 'ma',
        'text'           => 'mx',
        'title'          => 'mt',
        'mediamanager_title'  => 'mmt',
        'volume'         => 'mvo',
        'entry'          => 'me',
        'mediamanager_volume' => 'mmv',
        'mediamanager_entry'  => 'mme',
        'mediamanager_file'   => 'mmf',
        'release'        => 'mfr',
        'music'          => 'mm',
        'people'         => 'mtp',
    ];

    /** @var array<string, true> */
    private const array MULTI_TRACK_GROUPS = [
        'video' => true,
        'audio' => true,
        'text'  => true,
    ];

    /**
     * The display types a multi-track sort reads as the first track's number. Boolean is
     * absent, because its stored 0 and 1 already sort correctly as joined text.
     *
     * @var list<string>
     */
    private const array NUMERIC_TRACK_SORT_TYPES = [
        'bytes', 'seconds', 'fps', 'unix_timestamp', 'ratio', 'bitrate', 'decimal', 'integer',
    ];

    /**
     * Human labels for the column-builder group headings. They stay in step with the
     * filter-builder group labels in
     * {@see \App\MediaTable\Fields\MediaTableMetadata::filterBuilderCatalog()}, and a
     * consistency test asserts the two equal so no raw group key reaches the UI.
     *
     * Media-server headings are generated from {@see MediaServerColumnGroups::label()}, so
     * both builders and every service stay in step. Read the complete map through
     * {@see groupLabels()}.
     *
     * @var array<string, string>
     */
    private const array BASE_GROUP_LABELS = [
        'file'           => 'File',
        'title'          => 'Title',
        'volume'         => 'Season / Disc',
        'entry'          => 'Episode / Track',
        'general'        => 'Container',
        'video'          => 'Video',
        'audio'          => 'Audio',
        'text'           => 'Text',
        'mediamanager_file'   => 'Media Manager File',
        'release'        => 'Release',
        'mediamanager_title'  => 'Media Manager Title',
        'mediamanager_volume' => 'Media Manager Season / Disc',
        'mediamanager_entry'  => 'Media Manager Episode / Track',
        'music'          => 'Music Tags',
        'people'         => 'People',
    ];

    /** Human label for a column or filter group key, falling back to a title-cased key. */
    public static function groupLabel(string $group): string
    {
        return self::groupLabels()[$group]
            ?? CalculatedFieldCatalog::subgroups()[$group]
            ?? ucwords(str_replace('_', ' ', $group));
    }

    /**
     * The complete group-to-heading map: the fixed groups plus one entry per media-server
     * group. It is memoized for the reason given on {@see columns()}, because it is the
     * same pure fold over compile-time declarations.
     *
     * @return array<string, string>
     */
    public static function groupLabels(): array
    {
        if (self::$groupLabelsMemo !== null) {
            return self::$groupLabelsMemo;
        }

        $labels = self::BASE_GROUP_LABELS;
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $labels[$group['key']] = MediaServerColumnGroups::label($group['service'], $group['grain']);
        }
        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            $labels[$group['key']] = MetadataProviderColumnGroups::label($group['type'], $group['grain']);
        }
        foreach (NfoColumnGroups::groups() as $group) {
            $labels[$group] = NfoColumnGroups::label($group);
        }

        return self::$groupLabelsMemo = $labels;
    }

    /**
     * Short header tags per grain, the vocabulary shared by a standalone group, where
     * `video` is `V`, the grain half of a prefixed group, where `mediamanager_title` is
     * `MM-T`, and a calculated subgroup, where `calc_video` is `Calc-V`. One map serves
     * all three because a prefixed group key is `<family>_<grain>`.
     *
     * ASCII only. A cp1252 edit pass has mangled a non-ASCII glyph in source and test
     * together in this repository, and a header label is the kind of string that gets
     * copied into a test expectation.
     *
     * The three track grains read as one set of `V`, `A` and `S`, because that is how they
     * appear side by side in a header row and how the rest of the app spells them: a
     * mediainfo track kind is Video, Audio or Text. Spelling `text` as `Sub` puts an
     * `S:Format` a user typed by hand next to a generated `Sub:Language` in one table.
     *
     * @var array<string, string>
     */
    private const array GRAIN_HEADER_TAGS = [
        'file'    => 'F',
        'title'   => 'T',
        'volume'  => 'Vol',
        'entry'   => 'E',
        'details' => 'D',
        'match'   => 'EM',
        'general' => 'G',
        'video'   => 'V',
        'audio'   => 'A',
        'text'    => 'S',
        'music'   => 'M',
        'people'  => 'Ppl',
        'release' => 'R',
    ];

    /**
     * Short header tags for the non-media-server group families. Media-server families
     * are generated from {@see MediaServerService} through {@see serviceHeaderTag()}, so a
     * new service cannot miss the dictionary.
     *
     * @var array<string, string>
     */
    private const array FAMILY_HEADER_TAGS = [
        'mediamanager' => 'MM',
        'calc'         => 'Calc',
    ];

    /**
     * A map from group to its `[level 1, level 2]` short header tags, which
     * {@see \App\Web\Presenters\HeaderLabelResolver} uses to disambiguate two visible
     * columns that share a label.
     *
     * There are two levels because the cheap answer is usually enough. `Plex:Year` beside
     * `MM:Year` says everything, and only a collision inside one family, such as Plex's
     * title grain against Plex's entry grain, spends the longer `Plex-T` and `Plex-E`. A
     * standalone group has no family, so both its levels are the same tag.
     *
     * Level-2 tags are unique across every group, and level-1 tags are not, because a
     * shared tag is what triggers the escalation. Both properties are fenced by
     * {@see \Tests\Unit\Web\Config\MediaColumnHeaderTagsTest}, which folds over the live
     * registries rather than a copied list.
     *
     * It is memoized for the reason given on {@see columns()}, the same pure fold over
     * compile-time declarations.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function groupHeaderTags(): array
    {
        if (self::$groupHeaderTagsMemo !== null) {
            return self::$groupHeaderTagsMemo;
        }

        $tags = [];

        foreach (array_keys(self::BASE_GROUP_LABELS) as $group) {
            [$family, $grain] = self::splitGroupFamily($group);
            $familyTag = $family === '' ? '' : (self::FAMILY_HEADER_TAGS[$family] ?? '');
            $grainTag = self::GRAIN_HEADER_TAGS[$grain] ?? '';
            if ($grainTag === '') {
                continue;
            }
            $tags[$group] = $familyTag === ''
                ? [$grainTag, $grainTag]
                : [$familyTag, $familyTag . '-' . $grainTag];
        }

        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $serviceTag = self::serviceHeaderTag($group['service']);
            $grainTag = self::GRAIN_HEADER_TAGS[$group['grain']] ?? '';
            if ($serviceTag === '' || $grainTag === '') {
                continue;
            }
            $tags[$group['key']] = [$serviceTag, $serviceTag . '-' . $grainTag];
        }

        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            $providerTag = MetadataProviderColumnGroups::headerTag($group['type']);
            $grainTag = self::GRAIN_HEADER_TAGS[$group['grain']] ?? '';
            if ($grainTag !== '') {
                $tags[$group['key']] = [$providerTag, $providerTag . '-' . $grainTag];
            }
        }

        foreach (NfoColumnGroups::groups() as $group) {
            $tags[$group] = ['NFO', 'NFO-' . (self::GRAIN_HEADER_TAGS[NfoColumnGroups::grain($group)] ?? '')];
        }

        foreach (array_keys(CalculatedFieldCatalog::subgroups()) as $group) {
            [$family, $grain] = self::splitGroupFamily($group);
            $familyTag = $family === '' ? '' : (self::FAMILY_HEADER_TAGS[$family] ?? '');
            $grainTag = self::GRAIN_HEADER_TAGS[$grain] ?? '';
            if ($familyTag === '' || $grainTag === '') {
                continue;
            }
            $tags[$group] = [$familyTag, $familyTag . '-' . $grainTag];
        }

        return self::$groupHeaderTagsMemo = $tags;
    }

    /**
     * Splits `mediamanager_title` into `['mediamanager', 'title']` and a standalone `video` into
     * `['', 'video']`. Only the first underscore separates a family from its grain,
     * because no grain name contains one.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitGroupFamily(string $group): array
    {
        $underscore = strpos($group, '_');
        if ($underscore === false) {
            return ['', $group];
        }

        return [substr($group, 0, $underscore), substr($group, $underscore + 1)];
    }

    /**
     * The short header tag for a media-server service, defaulting to its display label.
     *
     * A per-service header tag is declared in its descriptor only when it differs from the
     * display label, because {@see serviceHeaderTag()} falls back to `label()`. A
     * new {@see MediaServerService} is tagged the moment it exists. An abbreviation
     * can be added to its descriptor without anything else changing.
     */
    private static function serviceHeaderTag(MediaServerService $service): string
    {
        return ConnectionTypes::find($service->value)->headerTag ?? $service->label();
    }

    /**
     * The complete map from group to SQL alias. Media-server aliases come from
     * {@see MediaServerColumnGroups::alias()}, which is also what
     * {@see \App\Web\Query\MediaTableQueryBuilder} joins under and what
     * {@see \App\Web\Query\FilterConditionBuilder} qualifies filters with. One source
     * means a projection cannot reference an alias the join did not create.
     *
     * @return array<string, string>
     */
    public static function groupAliases(): array
    {
        if (self::$groupAliasesMemo !== null) {
            return self::$groupAliasesMemo;
        }

        $aliases = self::BASE_GROUP_ALIASES;
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $aliases[$group['key']] = MediaServerColumnGroups::alias($group['service'], $group['grain']);
        }
        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            $aliases[$group['key']] = MetadataProviderColumnGroups::alias($group['type'], $group['grain']);
        }
        foreach (NfoColumnGroups::groups() as $group) {
            $aliases[$group] = NfoColumnGroups::alias($group);
        }

        return self::$groupAliasesMemo = $aliases;
    }

    /**
     * Maps each group key to its backing physical table.
     * {@see \App\Web\Repositories\FieldPopulationRepository} reads it to build the
     * per-group EXISTS and blank-aware probes. The table names come only from this
     * code-defined constant and never from user input.
     *
     * @return array<string, string>
     */
    public static function groupTables(): array
    {
        if (self::$groupTablesMemo !== null) {
            return self::$groupTablesMemo;
        }

        $tables = self::BASE_GROUP_TABLES;
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $tables[$group['key']] = MediaServerColumnGroups::tableFor($group['grain']);
        }
        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            $tables[$group['key']] = MetadataProviderColumnGroups::tableFor($group['grain']);
        }
        foreach (NfoColumnGroups::groups() as $group) {
            $tables[$group] = NfoColumnGroups::tableFor($group);
        }

        return self::$groupTablesMemo = $tables;
    }

    /**
     * The physical table `$group.$field` is read from: the side table when
     * {@see TitleDetailFields} holds the field, else the group's own table, and '' for a
     * group with no table.
     */
    public static function fieldTable(string $group, string $field): string
    {
        return TitleDetailFields::tableFor($group, $field)
            ?? ProviderEpisodeMapFields::tableFor($group, $field)
            ?? (self::groupTables()[$group] ?? '');
    }

    /**
     * Whether `$group.$field`'s column holds the id of a string in {@see SharedStrings}
     * rather than the value.
     */
    public static function readsSharedString(string $group, string $field): bool
    {
        return SharedStrings::referenceKind(self::fieldTable($group, $field), self::physicalColumn($group, $field)) !== null;
    }

    /**
     * The value of `$group.$field`, read from `$columnSql`, an expression yielding its
     * physical column.
     *
     * Every SQL generator that reads a field's value passes the column through here. A column
     * holding a {@see SharedStrings} id reads the string it names, and any other column reads
     * as it is. `$columnSql` may be a qualified column or a subquery yielding one.
     */
    public static function fieldValueSql(string $group, string $field, string $columnSql): string
    {
        if ($group === 'file' && $field === 'file_type') {
            // The File Type column reads the extension and names its type, so the cell, a
            // filter, a sort, and a title's or a folder's shared value all compare that name.
            return FileTypeName::sql($columnSql);
        }
        if ($group === 'file' && $field === 'library_folder') {
            // The library folder that holds the file, by its id, as the file's library is found.
            return LibraryOfPathSql::libraryFolderIdOf($columnSql);
        }
        if ($group === 'title' && $field === 'release_year') {
            // The Year a person sees is the title's own year, else its provider's, so the cell,
            // a filter, a sort, and a comparison agree with the title page. See ShownTitleIdentity.
            $titleId = self::titleIdBeside($columnSql, 'release_year');
            return $titleId === null ? $columnSql : ShownTitleIdentity::yearSql($titleId, $columnSql);
        }
        if ($group === 'title' && $field === 'release_date') {
            // The Release Date a person sees is the title's own date, else the date of the provider
            // whose year the Year column shows, so the two never come from two providers.
            return self::shownDateOfDetailsColumn($columnSql) ?? $columnSql;
        }
        if ($group === 'file' && in_array($field, ['folder_path', 'folder_name', 'root_dir'], true)) {
            // The folder fields read parts of the file path, which is the column they name, and
            // the file name beside it. See FilePathParts.
            $filenameSql = FilePathParts::filenameBeside($columnSql);
            return match (true) {
                $field === 'root_dir' => FilePathParts::rootSql($columnSql),
                $filenameSql === null => 'NULL',
                $field === 'folder_path' => FilePathParts::folderSql($columnSql, $filenameSql),
                default => FilePathParts::folderNameSql($columnSql, $filenameSql),
            };
        }

        return self::readsSharedString($group, $field) ? SharedStrings::valueSql($columnSql) : $columnSql;
    }

    /**
     * The id of the title whose `$column` `$columnSql` reads, when `$columnSql` is that column of
     * a table alias or of the table named in quotes, such as `mt."release_year"` or
     * `"media_titles"."release_year"`, which the Year filter's list of values reads, or null for
     * any other expression.
     */
    private static function titleIdBeside(string $columnSql, string $column): ?string
    {
        return preg_match('/^("?)([A-Za-z_][A-Za-z0-9_]*)\1\."?' . $column . '"?$/', $columnSql, $matches) === 1
            ? $matches[1] . $matches[2] . $matches[1] . '.id'
            : null;
    }

    /**
     * The release date a person sees, read from `$columnSql` when it is the `release_date` column of
     * `media_title_details`: of the side alias {@see TitleDetailFields::sideAlias()} gives a
     * `media_titles` alias, such as `mtd."release_date"` beside `mt`, or of the table named in
     * quotes, which a filter's list of values reads. Null for any other expression.
     */
    private static function shownDateOfDetailsColumn(string $columnSql): ?string
    {
        if (preg_match('/^("?)([A-Za-z_][A-Za-z0-9_]*)\1\."?release_date"?$/', $columnSql, $matches) !== 1) {
            return null;
        }
        if ($matches[2] === TitleDetailFields::TABLE) {
            return ShownTitleIdentity::detailsDateSql($matches[1] . $matches[2] . $matches[1]);
        }
        $titleAlias = substr($matches[2], 0, -1);
        if ($titleAlias === '' || $matches[1] !== '' || TitleDetailFields::sideAlias($titleAlias) !== $matches[2]) {
            return null;
        }

        return ShownTitleIdentity::titleDateSql($titleAlias, $columnSql);
    }

    /**
     * Whether `$group.$field` holds a JSON array of names, which the cell shows as a list and
     * a filter matches by element. {@see MediaFieldColumns} declares them.
     */
    public static function holdsJsonNameList(string $group, string $field): bool
    {
        return MediaFieldColumns::holdsJsonNameList(self::fieldTable($group, $field), $field);
    }

    /**
     * Whether `$group.$field` holds a JSON object whose keys are the names, which the cell shows
     * as a list in their stored order and a filter matches by key. {@see MediaFieldColumns}
     * declares them.
     */
    public static function holdsJsonNameKeys(string $group, string $field): bool
    {
        return MediaFieldColumns::holdsJsonNameKeys(self::fieldTable($group, $field), $field);
    }

    /**
     * The row key beside a track column's that holds each track in the form its cell does not
     * show: the stored value under a label, or the label under a stored value. A style reads both,
     * as a filter does. A row holds it only where a track's two forms differ.
     */
    public static function unshownFormKey(string $rowKey): string
    {
        return $rowKey . '__unshown';
    }

    /** Whether `$group.$field` holds a JSON object of leftover tags, such as `video.extra`. */
    public static function holdsJsonDocument(string $group, string $field): bool
    {
        return MediaFieldColumns::holdsJsonDocument(self::fieldTable($group, $field), $field);
    }

    /**
     * The physical column holding `$group.$field`. Every SQL generator that reads a field's
     * value names the column through this method, so a column rename is one entry in
     * {@see MediaFieldColumns} and no stored field key changes.
     */
    public static function physicalColumn(string $group, string $field): string
    {
        return MediaFieldColumns::column(self::fieldTable($group, $field), $field);
    }

    /**
     * Maps each group key to the ordered list of field keys it exposes. A field key names
     * the field rather than its column, and {@see physicalColumn()} resolves the column.
     * Some fields are derived and have no physical column, such as folder_*, people, the
     * volume and entry ordinals, resolution and library_title. See
     * {@see self::sqlSelectExpression()} and the FieldPopulationRepository derived-column
     * overrides.
     *
     * @return array<string, string[]>
     */
    public static function groupColumns(): array
    {
        if (self::$groupColumnsMemo !== null) {
            return self::$groupColumnsMemo;
        }

        $columns = self::BASE_GROUP_COLUMNS;
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $columns[$group['key']] = MediaServerColumnGroups::columnsOf($group['service'], $group['grain']);
        }
        foreach (MetadataProviderColumnGroups::allGroups() as $group) {
            $columns[$group['key']] = MetadataProviderColumnGroups::columnsOf($group['type'], $group['grain']);
        }
        foreach (NfoColumnGroups::groups() as $group) {
            $columns[$group] = NfoColumnGroups::columnsFor($group);
        }

        return self::$groupColumnsMemo = $columns;
    }

    /**
     * Maps the derived title-level people pseudo-column name (actors,
     * directors, writers, producers) to its `media_title_people.role_kind`.
     *
     * @return array<string, string>
     */
    public static function peopleColumnRoles(): array
    {
        return self::PEOPLE_COLUMN_ROLE;
    }

    /**
     * Maps a media manager title's names column to its `media_title_names.kind`. There is no
     * physical column. A correlated subquery renders each as a ' | '-joined name list, from the
     * connection of the winning media manager row.
     *
     * @var array<string, string>
     */
    public const array TITLE_NAME_FIELD_KINDS = [
        'alternate_titles'  => TitleNameKind::Alternate->value,
        'translated_titles' => TitleNameKind::Translation->value,
    ];

    /**
     * Maps a derived title-level people column to its `media_title_people.role_kind`.
     * There is no physical column. A correlated subquery renders each as a ' | '-joined
     * name list.
     *
     * @var array<string, string>
     */
    private const array PEOPLE_COLUMN_ROLE = [
        'actors'    => 'actor',
        'directors' => 'director',
        'writers'   => 'writer',
        'producers' => 'producer',
    ];

    /**
     * Column lists for the fixed groups. The media-server groups' columns come from
     * {@see MediaServerColumnGroups::columnsFor()}, one list per grain shared by every
     * per-service group. Read the complete map through {@see groupColumns()}.
     *
     * @var array<string, string[]>
     */
    private const array BASE_GROUP_COLUMNS = [
        'file'           => ['file_path', 'filename', 'file_extension', 'file_type', 'file_size', 'file_mtime', 'created_at', 'library_id', 'library_folder', 'folder_name', 'folder_path', 'root_dir'],
        'title'          => ['title', 'original_title', 'title_path', 'kind', 'artist', 'sub_type', 'release_date', 'release_year', 'added_at', 'original_language', 'status', 'next_episode', 'next_episode_fit', 'duration', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id', 'certification', 'genres', 'studio', 'countries', 'collection', 'tagline', 'summary', 'first_source', 'metadata_choices', 'metadata_sources', 'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'rating_metacritic', 'title_tags', 'tag_count', 'actors', 'directors', 'writers', 'producers', 'episode_order'],
        'mediamanager_title'  => ['remote_id', 'title', 'slug', 'title_sort', 'original_title', 'alternate_titles', 'translated_titles', 'tags', 'status', 'year', 'release_date', 'home_release_date', 'duration', 'certification', 'genres', 'studio', 'collection', 'original_language', 'metadata_language', 'episode_order', 'episode_order_name', 'summary', 'monitored', 'quality_profile', 'rating_imdb', 'rating_tmdb', 'rating_metacritic', 'rating_rt_critic', 'rating_community', 'remote_added_at', 'sub_type', 'artist_title', 'artist_remote_id', 'musicbrainz_release_group_id', 'musicbrainz_artist_id'],
        'volume'         => ['number', 'name', 'summary'],
        'entry'          => ['number', 'absolute_number', 'volume_plus_entry', 'name', 'summary', 'duration', 'release_date', 'musicbrainz_recording_id', 'musicbrainz_track_id', 'musicbrainz_work_id'],
        'mediamanager_volume' => ['volume_number', 'monitored', 'episode_file_count', 'total_episode_count', 'size_on_disk'],
        'mediamanager_entry'  => ['remote_id', 'volume_number', 'entry_number', 'title', 'release_date', 'duration', 'monitored', 'absolute_number', 'summary', 'explicit', 'musicbrainz_track_id', 'musicbrainz_recording_id'],
        'general'        => ['video_count', 'audio_count', 'text_count', 'image_count', 'menu_count', 'other_count', 'file_extension', 'format', 'format_version', 'format_profile', 'codec_id', 'codec_id_compatible', 'file_size', 'duration', 'overall_bit_rate_mode', 'overall_bit_rate', 'frame_rate', 'frame_count', 'stream_size', 'header_size', 'data_size', 'footer_size', 'is_streamable', 'title', 'encoded_date', 'tagged_date', 'encoded_application', 'encoded_application_name', 'encoded_application_version', 'encoded_library', 'encoded_library_name', 'extra', 'misc'],
        'video'          => ['stream_order', 'stream_kind_order', 'track_id', 'format', 'format_profile', 'format_level', 'format_tier', 'hdr_format', 'hdr_format_compatibility', 'hdr_format_profile', 'hdr_format_version', 'hdr_format_level', 'hdr_format_settings', 'format_settings_cabac', 'format_settings_ref_frames', 'format_settings_slice_count', 'format_settings_gop', 'codec_id', 'duration', 'bit_rate_mode', 'bit_rate', 'bit_rate_nominal', 'bit_rate_maximum', 'buffer_size', 'resolution', 'width', 'height', 'sampled_width', 'sampled_height', 'stored_width', 'stored_height', 'pixel_aspect_ratio', 'display_aspect_ratio', 'rotation', 'frame_rate_mode', 'frame_rate_mode_original', 'frame_rate', 'frame_rate_original', 'frame_rate_num', 'frame_rate_den', 'frame_count', 'color_space', 'chroma_subsampling', 'chroma_subsampling_position', 'bit_depth', 'compression_mode', 'scan_type', 'delay', 'delay_source', 'stream_size', 'title', 'encoded_library', 'encoded_library_name', 'encoded_library_version', 'encoded_library_settings', 'language', 'language_normalized', 'encoded_date', 'tagged_date', 'default', 'forced', 'colour_range', 'colour_range_source', 'colour_description_present', 'colour_description_present_source', 'colour_primaries', 'colour_primaries_source', 'transfer_characteristics', 'transfer_characteristics_source', 'matrix_coefficients', 'matrix_coefficients_source', 'extra', 'misc'],
        'audio'          => ['stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_version', 'format_profile', 'format_settings_mode', 'format_settings_sbr', 'format_commercial_if_any', 'format_settings_endianness', 'format_additional_features', 'codec_id', 'duration', 'bit_rate_mode', 'bit_rate', 'bit_rate_nominal', 'bit_rate_maximum', 'bit_rate_minimum', 'channels', 'channel_positions', 'channel_layout', 'samples_per_frame', 'sampling_rate', 'sampling_count', 'frame_rate', 'frame_count', 'bit_depth', 'compression_mode', 'delay', 'delay_source', 'video_delay', 'stream_size', 'title', 'encoded_library', 'encoded_library_settings', 'language', 'language_normalized', 'service_kind', 'encoded_date', 'tagged_date', 'default', 'forced', 'has_replay_gain', 'extra', 'misc'],
        'text'           => ['stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'codec_id', 'duration', 'bit_rate', 'frame_rate', 'frame_count', 'element_count', 'compression_mode', 'stream_size', 'title', 'language', 'language_normalized', 'service_kind', 'default', 'forced', 'extra', 'misc'],
        // The raw per-file tag dump. It repeats what the canonical chain merged, meaning
        // the album, the artist and the MusicBrainz ids, because this group answers what
        // the file itself claims, which is how a disagreement with Lidarr or Plex becomes
        // visible. The MusicBrainz ids are part of that claim, so every id the tags can
        // carry is here, including the ones with no canonical home such as the disc and
        // the original artist and album.
        'music'          => ['album', 'album_performer', 'track_title', 'track_position', 'track_position_total', 'part_position', 'part_position_total', 'disc_subtitle', 'genre', 'label', 'catalog_number', 'barcode', 'isrc', 'release_type', 'release_status', 'release_country', 'media', 'script', 'recorded_date', 'original_released_date', 'original_year', 'work', 'cover', 'acoustid_id', 'musicbrainz_artist_id', 'musicbrainz_album_artist_id', 'musicbrainz_release_id', 'musicbrainz_release_group_id', 'musicbrainz_recording_id', 'musicbrainz_track_id', 'musicbrainz_work_id', 'musicbrainz_disc_id', 'musicbrainz_original_artist_id', 'musicbrainz_original_album_id'],
        // Unified people display columns, where the column name is the role_kind slug.
        // Each renders the union of album or title-level credits and per-track credits.
        // See unifiedPeopleConcatExpression. This group supersedes the title.actors,
        // directors, writers and producers columns, which stay resolvable for saved
        // presets and no longer appear in the builders. See self::BUILDER_HIDDEN_COLUMNS.
        'people'         => ['actor', 'director', 'writer', 'producer', 'composer', 'performer', 'conductor', 'lyricist', 'arranger', 'remixer', 'mixer', 'crew'],
        'mediamanager_file'   => ['remote_file_id', 'remote_added_at', 'release_group', 'languages', 'quality_name', 'quality_source', 'quality_resolution', 'custom_formats', 'custom_format_score', 'quality_cutoff_not_met', 'edition'],
        'release'        => ['source', 'resolution', 'quality_name', 'streaming_service', 'release_group', 'edition', 'proper', 'repack', 'version', 'notes', 'revision_real'],
    ];

    /**
     * Columns that still resolve, so a saved preset keeps rendering, and that the column
     * builder no longer offers. The `people` group supersedes the title-grain people
     * columns by unioning album or title-level credits with per-track credits. For a movie
     * or a series the two are identical, because no entry-level credit exists there.
     *
     * @var string[]
     */
    private const array BUILDER_HIDDEN_COLUMNS = [
        // Hidden pending a decision on where an album artist belongs. See
        // MediaTableMetadata::BUILDER_HIDDEN_FIELDS. It still resolves and still renders.
        'title.artist',
        'title.actors',
        'title.directors',
        'title.writers',
        'title.producers',
    ];

    /**
     * How many characters of a General-grain `extra` or `misc` JSON document reach the
     * table cell. It is sized as a preview rather than a viewer. On a large library
     * the longest `extra` is 322 KB and the longest `misc` 829 KB, both music tag dumps of
     * lyrics and credit lists, and a page of 100 such rows would ship tens of megabytes to
     * render an unreadable cell.
     *
     * The cap is display only, and nothing that matches may read a capped value. A filter
     * does not, because {@see \App\Web\Query\FilterConditionBuilder} compiles against the
     * full column. A style evaluated in PHP over the rendered row would, and on a
     * large library 518 of the 607 `"IsTruncated"` keys sit past this cap, so such a
     * badge decorates 89 files where the same rule as a filter finds 607. Styles on these
     * columns are decided in SQL ahead of the render and delivered as a match set. See
     * {@see \App\Web\Services\MediaRowEnricher::resolveStyleMatchSets()} and
     * {@see self::isTruncatedJsonPreviewColumn()}.
     */
    public const int JSON_BLOB_DISPLAY_CAP = 512;

    /**
     * The serializations that mean the document is empty, beside SQL NULL.
     *
     * '[]' is the one that occurs. An `extra` column is written by
     * {@see \App\Core\Utils\RowCast::mapToJson()}, a `json_encode()` over a PHP array, and
     * an empty PHP array encodes as `[]`, so a track that carried no extra fields stores
     * '[]' rather than '{}'. An empty `misc` is stored as NULL, and a row MediaInfo has not
     * read since that change still holds '[]'. On a large library 57,800 of 136,000
     * `mediainfo_general_tracks` rows hold '[]' in `extra`, and no row holds '{}' in any of
     * the eight columns. '{}' and 'null' cover a hand-edited row or a future
     * writer that emits an object. They cost one literal each and cannot misfire, because
     * no real document is the two-character string '{}'.
     *
     * Four places have to agree on this list, or the same row reads as populated in one and
     * blank in the next: the projection above, the empties-aware null pair in
     * {@see \App\Web\Query\FilterConditionBuilder}, its in-memory twin
     * {@see \App\Web\Services\StyleConditionEvaluator}, and the "has data" marking in
     * {@see \App\Web\Repositories\FieldPopulationRepository}.
     *
     * They are compared after TRIM, and kept as bare literals rather than bound values
     * because every consumer interpolates them into a fixed SQL fragment or compares them
     * in PHP.
     *
     * @var list<string>
     */
    public const array EMPTY_JSON_DOCUMENTS = ['[]', '{}', 'null'];

    /**
     * True for a column whose projected cell value is a truncated preview rather than the
     * stored value, meaning a General-grain raw JSON document capped at
     * {@see self::JSON_BLOB_DISPLAY_CAP}.
     *
     * Anything that matches against the document, a style rule as well as a filter, reads
     * the real column rather than the rendered cell. On a large library 518 of the
     * 607 `"IsTruncated"` keys sit past the cap, so a style evaluated against the preview
     * misses 85% of the files its identically worded filter finds.
     * {@see \App\Web\Services\MediaRowEnricher::resolveStyleMatchSets()} exists to
     * prevent that, and this predicate is the one place naming the affected columns.
     */
    public static function isTruncatedJsonPreviewColumn(string $group, string $column): bool
    {
        return $group === 'general' && ($column === 'extra' || $column === 'misc');
    }

    /**
     * The built-in layout, and the layout the column builder's "New Preset" starts from.
     *
     * The built-in is what a brand-new install draws, and a brand-new install has no
     * connection, so every column here is one that the first library scan fills on its own.
     * The scan takes a title's year from its folder's name, such as `Heat (1995)`, and reads
     * each new file with MediaInfo, which gives its resolution and its video codec, so the
     * first table a new library draws has no empty column once that scan has finished.
     *
     * The list mirrors {@see web/assets/js/app/column-builder.js}'s
     * `defaultNewPresetBuilderColumns()`, so "New Preset" opens on the layout the user is
     * looking at rather than on a different opinion about defaults.
     * `MediaTableDefaultColumnsTest` ties the two literals together.
     *
     * @return string[]
     */
    public static function defaultColumnKeys(): array
    {
        return ['file.filename', 'title.release_year', 'video.resolution', 'video.format', 'file.file_type', 'file.file_size', 'file.file_mtime'];
    }

    /**
     * The columns a query projects when it names none, which the file's own row holds, so they
     * need no join. They are not the table's default layout, defaultColumnKeys(), because its
     * title and video columns would make every query that orders files by a sort alone join
     * those tables.
     */
    private const array FILE_ONLY_COLUMN_KEYS = ['file.filename', 'file.file_extension', 'file.file_size', 'file.file_mtime'];

    /**
     * The names the built-in layout gives columns whose catalog label says less in this place:
     * the release year is the Year, as the Posters view names it, and a video track's format is
     * its codec, which "Format" beside File Type does not say.
     */
    private const array DEFAULT_COLUMN_LABELS = [
        'title.release_year' => 'Year',
        'video.format'       => 'Video Codec',
    ];

    /**
     * The built-in layout's columns, its video columns marked, so a view of music alone leaves
     * them out, see {@see ColumnShowsFor}.
     *
     * @return array<int, array<string, bool|string>>
     */
    public static function defaultColumnConfigs(): array
    {
        return array_map(
            static function (array $column): array {
                $mark = ColumnShowsFor::forShippedColumn(Cast::toString($column['key']));

                return ['label' => self::DEFAULT_COLUMN_LABELS[$column['key']] ?? $column['label']] + $column + ($mark !== null ? [ColumnShowsFor::KEY => $mark] : []);
            },
            self::columnConfigs(self::defaultColumnKeys()),
        );
    }

    /**
     * The columns of a built-in column preset, or null for a preset that is a row of `ui_presets`.
     *
     * @return array<int, array<string, bool|string>>|null
     */
    public static function builtInColumnConfigs(string $presetId): ?array
    {
        return match ($presetId) {
            MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID => self::defaultColumnConfigs(),
            default => null,
        };
    }

    /** @return array<string, array<int, array<string, bool|string>>> the normalized columns of every built-in column preset, by its id */
    public static function builtInColumnPresets(): array
    {
        return array_map(
            static fn(string $id): array => self::normalizePresetColumns(self::builtInColumnConfigs($id) ?? []),
            array_combine(array_keys(MediaTableMetadata::BUILT_IN_COLUMN_PRESETS), array_keys(MediaTableMetadata::BUILT_IN_COLUMN_PRESETS)),
        );
    }

    /**
     * @param string[] $keys
     * @return array<int, array<string, bool|string>>
     */
    private static function columnConfigs(array $keys): array
    {
        $defaults = [];
        $columns = self::columns();
        foreach ($keys as $key) {
            $defaults[] = [
                'key'    => $key,
                'label'  => Cast::toString($columns[$key]['label'] ?? $key),
                'format' => 'auto',
                'width'  => 'auto',
                // Contiguous-from-the-left pinning, so only the first entry may carry it.
                'pinned' => $key === 'file.filename',
            ];
        }

        return $defaults;
    }

    /**
     * The labels a column had before it was renamed, by column key. A column preset stores the
     * label its column had when it was saved, so the header of a column saved under one of these
     * shows the current label, as a header saved under the current label does.
     *
     * @var array<string, list<string>>
     */
    private const array FORMER_LABELS = [
        'file.file_mtime' => ['File Mtime'],
        'jellyfin_title.labels' => ['Labels'],
        'emby_title.labels' => ['Labels'],
    ];

    /**
     * The shorter labels a shipped column preset gives a column, by column key. The Media Tracks
     * preset names both normalized language columns "Language", so a header saved under one of
     * these is the column's own name and takes a track tag beside a column of the same name, as
     * "A:Language" beside "S:Language". The presets of the media servers name the audience's rating
     * "Audience" in the same way, which reads "Plex:Audience" beside "JF:Audience". Series Completion
     * counts the seasons of a series, so its "Seasons" stays in a library of music too, where the
     * column's own name is "Seasons / Discs". Unlike a former label it keeps its text, because the
     * preset chose it.
     *
     * @var array<string, list<string>>
     */
    private const array SHIPPED_PRESET_LABELS = [
        'audio.language_normalized' => ['Language'],
        'text.language_normalized'  => ['Language'],
        'plex_title.rating_audience' => ['Audience'],
        'jellyfin_title.rating_audience' => ['Audience'],
        'emby_title.rating_audience' => ['Audience'],
        'calc_title.volume_count' => ['Seasons'],
    ];

    /**
     * The first column that sorts by a sort key, or null when none does.
     *
     * A page asks it several times for each sort, so the columns are walked once in a process, for
     * the same reason {@see self::columns()} is kept.
     *
     * @return array<string, mixed>|null
     */
    public static function columnSortedBy(string $sortKey): ?array
    {
        if (self::$sortedColumnsMemo === null) {
            self::$sortedColumnsMemo = [];
            foreach (self::columns() as $key => $column) {
                self::$sortedColumnsMemo[Cast::toString($column['sort_key'] ?? '')] ??= $key;
            }
        }
        $key = $sortKey === '' ? null : self::$sortedColumnsMemo[$sortKey] ?? null;

        return $key === null ? null : self::columns()[$key];
    }

    /**
     * The full column catalog, keyed `group.column`.
     *
     * A column with a filter declaration in {@see MediaTableMetadata::filterFields()} takes
     * its label and display type from it, so a column and its filter cannot disagree.
     * {@see self::DISPLAY_TYPE_EXCEPTIONS} names the columns that render another type.
     * The name-based friendlyLabel() and displayType() serve the columns with no
     * declaration.
     *
     * It is memoized for the life of the process. Building it is a pure fold over
     * compile-time constants, meaning {@see self::groupColumns()},
     * {@see self::groupTables()}, the filter declarations and {@see CalculatedFieldCatalog}'s
     * declarations, through name-based helpers such as defaultFormat() that read nothing
     * but their arguments. There is no config, no settings, no database and no request, so
     * the answer cannot change between requests, and holding it costs one array for about
     * 400 columns.
     *
     * That matters because it is the root of the whole catalog API. sanitizeColumnKeys(),
     * requiredGroupsForKeys(), sqlSelectExpressionsForKeys() and partitionMultiTrackKeys()
     * each call it, and the last two call sanitizeColumnKeys() as well, so one query build
     * rebuilds all 400 columns six times without the memo. In folder view the query builder
     * runs once per visible directory, which makes a 100-row page cost about 65 ms of PHP
     * per directory, 737 ms across 11 directories, while the SQL underneath takes 0.27 ms.
     * Memoized, a slice build takes 0.15 ms.
     *
     * {@see \Tests\PHPStan\Rules\ConstantFoldedCatalogMustStayPureRule} fails the build if
     * anything in this class reaches for the request, the clock, the environment or
     * config.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function columns(): array
    {
        if (self::$columnsMemo !== null) {
            return self::$columnsMemo;
        }

        $filterFields = MediaTableMetadata::filterFields();
        $columns = [];
        foreach (self::groupColumns() as $group => $groupFields) {
            foreach ($groupFields as $field) {
                $key = $group . '.' . $field;
                $rowKey = self::rowKey($group, $field);
                $sortKey = self::sortKey($group, $field);
                $declaration = $filterFields[$key] ?? null;
                $label = $declaration !== null
                    ? Cast::toString($declaration['label'] ?? '')
                    : self::friendlyLabel($field);
                $displayTypeValue = $declaration !== null
                    ? self::DISPLAY_TYPE_EXCEPTIONS[$key] ?? Cast::toString($declaration['type'] ?? '')
                    : self::displayType($field);
                $widthLevel = self::defaultDisplayWidth($field);
                $headerWidth = 0;
                // A metadata provider column is at least as wide as its header, so a long label
                // such as Fetched With Your API Key shows whole. A width a person set stays,
                // because only an Auto column takes this one. The tag a header gains while
                // another column of its name shows, as "TMDB:", is reckoned only while it shows,
                // by providerAutoWidths().
                if (MetadataProviderColumnGroups::parse($group) !== null) {
                    $headerWidth = HeaderLabelWidth::header($label);
                    $widthLevel = self::widthLevelFitting($widthLevel, $headerWidth);
                }
                $defaultWidth = self::openingWidth($key, $widthLevel, $headerWidth);

                $columns[$key] = [
                    'key'            => $key,
                    'label'          => $label,
                    'sortable'       => $sortKey !== '',
                    'filterable'     => true,
                    'sort_key'       => $sortKey,
                    'group'          => $group,
                    'field'          => $field,
                    'row_key'        => $rowKey,
                    'display'        => [
                        'type' => $displayTypeValue,
                    ],
                    'default_format' => self::defaultFormat($field, $displayTypeValue),
                    'format_options' => self::formatOptionsByDisplayType($displayTypeValue),
                    'default_width'  => $defaultWidth,
                    'auto_max_width' => self::widthLevelToAutoMaximumPixels($widthLevel),
                    'width_level'    => $widthLevel,
                    'width_options'  => self::widthOptions(),
                ];
                if (isset(self::FORMER_LABELS[$key])) {
                    $columns[$key]['default_labels'] = self::FORMER_LABELS[$key];
                }
                if (isset(self::SHIPPED_PRESET_LABELS[$key])) {
                    $columns[$key]['preset_labels'] = self::SHIPPED_PRESET_LABELS[$key];
                }
            }
        }

        // Calculated columns. Their label and display type come from the field
        // declaration rather than from the name-based friendlyLabel() and
        // displayType() helpers, because a bare calculated column name is not unique
        // across subgroups. `file_count` means files in the title under calc_title and
        // files on this episode or track under calc_entry, and only the declaration knows which.
        foreach (CalculatedFieldCatalog::subgroups() as $group => $_groupLabel) {
            foreach (CalculatedFieldCatalog::fieldsForSource($group) as $column => $meta) {
                $key = $group . '.' . $column;
                $displayTypeValue = self::calculatedDisplayType($meta['type']);
                $widthLevel = self::defaultDisplayWidth($column);

                $columns[$key] = [
                    'key'            => $key,
                    'label'          => $meta['label'],
                    'sortable'       => true,
                    'filterable'     => true,
                    'sort_key'       => $key,
                    'group'          => $group,
                    'field'          => $column,
                    'row_key'        => self::rowKey($group, $column),
                    'display'        => [
                        'type' => $displayTypeValue,
                    ],
                    'default_format' => $displayTypeValue === 'seconds' ? 'hms' : self::defaultFormat($column, $displayTypeValue),
                    'format_options' => self::formatOptionsByDisplayType($displayTypeValue),
                    'default_width'  => self::openingWidth($key, $widthLevel),
                    'auto_max_width' => self::widthLevelToAutoMaximumPixels($widthLevel),
                    'width_level'    => $widthLevel,
                    'width_options'  => self::widthOptions(),
                    'calculated'     => true,
                ];
                if (isset(self::SHIPPED_PRESET_LABELS[$key])) {
                    $columns[$key]['preset_labels'] = self::SHIPPED_PRESET_LABELS[$key];
                }
                if (isset($meta['help'])) {
                    $columns[$key]['help'] = NameMark::plain($meta['help']);
                }
            }
        }

        self::$columnsMemo = $columns;

        return $columns;
    }

    /**
     * Maps a {@see CalculatedFieldCatalog} field type onto the display type the renderer
     * and the dynamic sort expression understand. A percentage and an average render as
     * plain decimals, and the byte, second and bitrate types reuse the existing
     * humanizers.
     */
    private static function calculatedDisplayType(string $type): string
    {
        return match ($type) {
            'bytes'   => 'bytes',
            'seconds' => 'seconds',
            'bitrate' => 'bitrate',
            'decimal' => 'decimal',
            // A calculated field that answers with a word, which `calc_file.parse_state` is
            // and every other one is not. `integer` would render it right-aligned and sort it
            // as CAST(...) = 0, so every value would tie.
            'text'    => 'text',
            // A calculated date is an epoch, which renders and sorts as a date.
            'unix_timestamp' => 'unix_timestamp',
            default   => 'integer',
        };
    }

    /**
     * The column-builder's grouped menu. It is another pure fold over the same constants,
     * memoized for the reason given on {@see columns()}. Each option reads its column's label,
     * so the menu and the column header name a field the same way.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function groupedBuilderOptions(): array
    {
        if (self::$groupedBuilderOptionsMemo !== null) {
            return self::$groupedBuilderOptionsMemo;
        }

        $groups = [];
        foreach (self::groupColumns() as $group => $columns) {
            $options = [];
            foreach ($columns as $column) {
                $columnKey = $group . '.' . $column;
                if (in_array($columnKey, self::BUILDER_HIDDEN_COLUMNS, true)) {
                    continue;
                }
                $options[] = [
                    'key'        => $column,
                    'label'      => self::columns()[$columnKey]['label'],
                    'column_key' => $columnKey,
                ];
            }

            $groups[] = [
                'key'     => $group,
                'label'   => self::groupLabel($group),
                'options' => $options,
            ];
        }

        // Calculated groups, appended in catalog order so the column builder's
        // "Calculated" submenu mirrors the physical group order above.
        foreach (CalculatedFieldCatalog::subgroups() as $group => $label) {
            $options = [];
            foreach (CalculatedFieldCatalog::fieldsForSource($group) as $column => $meta) {
                $options[] = [
                    'key'        => $column,
                    'label'      => $meta['label'],
                    'column_key' => $group . '.' . $column,
                ] + (isset($meta['help']) ? ['help' => NameMark::plain($meta['help'])] : []);
            }

            $groups[] = [
                'key'        => $group,
                'label'      => $label,
                'options'    => $options,
                'calculated' => true,
            ];
        }

        self::$groupedBuilderOptionsMemo = $groups;

        return $groups;
    }

    /**
     * The known keys of a list, in order and once each. A list that names no known column
     * gives the file's own columns, FILE_ONLY_COLUMN_KEYS, so a query that orders or counts
     * files without naming a column joins no other table.
     *
     * @param string[] $keys
     * @return string[]
     */
    public static function sanitizeColumnKeys(array $keys): array
    {
        $known = self::columns();
        $valid = [];

        foreach ($keys as $key) {
            $raw = trim((string) $key);
            if ($raw === '') {
                continue;
            }

            if (!isset($known[$raw])) {
                continue;
            }

            if (!in_array($raw, $valid, true)) {
                $valid[] = $raw;
            }
        }

        if ($valid === []) {
            return self::FILE_ONLY_COLUMN_KEYS;
        }

        return $valid;
    }

    /**
     * Drops every column key this catalog does not know, and decorates the survivors.
     *
     * A bare string is a legal $column. Rows written before the save path normalized column
     * configurations can contain a list such as `["file.filename","title.title"]`.
     * The `is_string()` branch preserves those stored presets at render time.
     *
     * The branch is therefore tolerance for stored data the write path never validated,
     * and deleting it fails without a message. Every string is dropped as unrecognized,
     * nothing
     * survives, and the $fallbackToDefault path below substitutes the default layout, so
     * the user sees a working table that is not their preset. Importing that payload gives
     * 2 columns with the branch and the 4-column default without it.
     * MediaColumnReferenceCatalogTest::testABareStringColumnKeyIsAcceptedForImportedConfigs pins it.
     *
     * @param array<int, array<string, bool|string>|string> $columns
     * @param bool $fallbackToDefault What to do when nothing survives. The two callers want
     *        opposite answers, so it is a parameter rather than a policy:
     *          - Rendering, the true default, must never produce a zero-column table. A
     *            stored preset whose keys were later renamed out of the catalog still has
     *            to draw something, so it falls back to the default layout.
     *          - Saving, false, must not accept a column list that means nothing.
     *            Substituting the default layout there stores a different preset than the
     *            caller asked for and reports success.
     *        It decides only the empty case. A list with one known key among junk
     *        normalizes to that key either way.
     * @return array<int, array<string, bool|string>>
     */
    public static function normalizePresetColumns(array $columns, bool $fallbackToDefault = true): array
    {
        $known = self::columns();
        $normalized = [];
        $seenKeys = [];
        $sortClaimed = false;

        foreach ($columns as $column) {
            if (is_string($column)) {
                $key = trim($column);
                $label = '';
                $format = 'auto';
                $width = 'auto';
                $pinned = false;
                $wrap = false;
                $enabled = true;
                $highlight = false;
                $sort = '';
                $showsFor = null;
            } elseif (is_array($column)) {
                $key = trim((string) ($column['key'] ?? $column['column_key'] ?? ''));
                $label = VisibleText::clean(Cast::toString($column['label'] ?? ''));
                $format = trim((string) ($column['format'] ?? 'auto'));
                $width = trim((string) ($column['width'] ?? 'auto'));
                $pinned = (bool) ($column['pinned'] ?? false);
                $wrap = (bool) ($column['wrap'] ?? false);
                // An absent flag means enabled. An explicitly disabled column is excluded
                // from the layout.
                $enabled = !isset($column['enabled']) || (bool) $column['enabled'];
                $highlight = (bool) ($column['highlight'] ?? false);
                $sort = strtolower(trim((string) ($column['sort'] ?? '')));
                $showsFor = ColumnShowsFor::of($column[ColumnShowsFor::KEY] ?? null);
            } else {
                continue;
            }

            if ($key === '' || !isset($known[$key])) {
                continue;
            }

            // Keep the first occurrence of each key so config and rendered key order stay aligned.
            if (isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;

            /** @var array{label: string, display: array{type: string}, sort_key: string} $col */
            $col = $known[$key];
            $defaultLabel = Cast::toString($col['label'] ?? $key);
            $displayType = Cast::toString($col['display']['type'] ?? 'text');
            $formatOptions = self::formatOptionsByDisplayType($displayType);
            if ($format === '' || !isset($formatOptions[$format])) {
                $format = 'auto';
            }

            $config = [
                'key'     => $key,
                'label'   => $label !== '' ? $label : $defaultLabel,
                'format'  => $format,
                'width'   => self::normalizeWidth($width),
                'pinned'  => $pinned,
                'wrap'    => $wrap,
                'enabled' => $enabled,
            ];
            // Only a highlighted column carries the flag, and only a marked one its mark.
            if ($highlight) {
                $config['highlight'] = true;
            }
            if ($showsFor !== null) {
                $config[ColumnShowsFor::KEY] = $showsFor;
            }
            // A preset sorts by one column it shows. The first enabled, sortable column
            // that names a direction keeps it, and every other `sort` is dropped.
            if (!$sortClaimed && $enabled && in_array($sort, ['asc', 'desc'], true)
                && $col['sort_key'] !== ''
            ) {
                $config['sort'] = $sort;
                $sortClaimed = true;
            }
            $normalized[] = $config;
        }

        if ($normalized === []) {
            return $fallbackToDefault ? self::defaultColumnConfigs() : [];
        }

        // Enforce contiguous pinning from the left. Once a non-pinned column appears,
        // every column after it is unpinned.
        $stillPinned = true;
        foreach ($normalized as &$col) {
            if (!$stillPinned || !$col['pinned']) {
                $col['pinned'] = false;
                $stillPinned = false;
            }
        }
        unset($col);

        return $normalized;
    }

    /**
     * The sort a column preset declares, as the column's `sort_key` and a direction.
     *
     * It reads configurations {@see normalizePresetColumns()} produced, where at most one
     * enabled, sortable column carries `sort`. Null means the preset declares no sort.
     *
     * @param array<int, array<string, mixed>> $columns
     * @return array{sort: string, dir: 'asc'|'desc'}|null
     */
    public static function presetSort(array $columns): ?array
    {
        $known = self::columns();
        foreach ($columns as $column) {
            $dir = Cast::toString($column['sort'] ?? '');
            if ($dir !== 'asc' && $dir !== 'desc') {
                continue;
            }
            $sortKey = Cast::toString($known[Cast::toString($column['key'] ?? '')]['sort_key'] ?? '');
            if ($sortKey !== '' && ($column['enabled'] ?? true) !== false) {
                return ['sort' => $sortKey, 'dir' => $dir];
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $columns
     * @return string[]
     */
    public static function visibleColumnKeysFromPresetColumns(array $columns): array
    {
        $keys = [];
        foreach ($columns as $column) {
            $key = trim(Cast::toString($column['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            // Skip disabled columns. They stay in the preset and are hidden from the table.
            if (isset($column['enabled']) && !$column['enabled']) {
                continue;
            }
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        if ($keys === []) {
            return self::defaultColumnKeys();
        }

        return $keys;
    }

    /**
     * A stored width is `auto`, `max-content` or a pixel width such as `160px`. Anything else
     * reads as `auto`.
     */
    public static function normalizeWidth(string $width): string
    {
        $value = strtolower(trim($width));
        if ($value === 'max-content' || preg_match('/^\d+(\.\d+)?px$/', $value) === 1) {
            return $value;
        }

        return 'auto';
    }

    /**
     * Every column's SELECT expression. It is derived from {@see columns()} and memoized
     * for the reason given in that method's docblock.
     *
     * @return string[]
     */
    public static function sqlSelectExpressions(): array
    {
        return self::$sqlSelectExpressionsMemo ??= self::sqlSelectExpressionsForKeys(array_keys(self::columns()));
    }

    /** @param string[] $keys
     * @return string[]
     */
    public static function requiredGroupsForKeys(array $keys): array
    {
        $known = self::columns();
        $groups = [];

        foreach (self::sanitizeColumnKeys($keys) as $key) {
            $group = Cast::toString($known[$key]['group'] ?? '');
            if ($group === '') {
                continue;
            }
            // A media server's Library column reads every row of the title or file through
            // its own subquery, so it needs the canonical row it correlates on rather than
            // the group's winning row. A column worked out after the page is read reads the keys
            // of a canonical row too.
            $parsed = Cast::toString($known[$key]['field'] ?? '') === 'library_title'
                ? MediaServerColumnGroups::parse($group)
                : null;
            if ($parsed !== null) {
                $group = $parsed['grain'];
            }
            $group = PageResolvedFields::canonicalGroupOf($key) ?? $group;

            if (!in_array($group, $groups, true)) {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /** @param string[] $keys
     * @return string[]
     */
    public static function sqlSelectExpressionsForKeys(array $keys): array
    {
        $known = self::columns();
        $expressions = [];

        foreach (self::sanitizeColumnKeys($keys) as $key) {
            $group = Cast::toString($known[$key]['group'] ?? '');
            $field = Cast::toString($known[$key]['field'] ?? '');
            $rowKey = Cast::toString($known[$key]['row_key'] ?? '');
            $alias = self::groupAliases()[$group] ?? '';

            if ($group === '' || $field === '' || $rowKey === '') {
                continue;
            }

            // A calculated column has no backing table and therefore no alias, because
            // its expression is self-contained. Only a physical column needs one, so the
            // alias guard does not reject these.
            if ($alias === '' && !CalculatedFieldCatalog::isCalculatedSource($group)) {
                continue;
            }

            $expressions[] = self::sqlSelectExpression($group, $field, $rowKey, $alias);
        }

        return $expressions;
    }

    /**
     * Splits visible column keys into the multi-track video, audio and text groups and
     * everything else. MediaTableQueryBuilder uses it to exclude multi-track columns from
     * the main paginated SELECT, because
     * MediaTableService::resolveMultiTrackColumns() batch-fetches them separately, and
     * that same method uses it to know which fields to fetch per group. The fetch resolves
     * each field to its column through {@see physicalColumn()} and returns it under the
     * field key.
     *
     * `video.resolution` is a derived field with no physical column. It maps to the `width`
     * and `height` fields needed to derive it, mirroring
     * {@see multiTrackResolutionExpression()}.
     *
     * @param string[] $keys
     * @return array{
     *     multiTrack: array<string, array{table: string, columns: array<string, string[]>, rowKeys: array<string, string>}>,
     *     other: string[]
     * }
     */
    public static function partitionMultiTrackKeys(array $keys): array
    {
        $known = self::columns();
        $multiTrack = [];
        $other = [];

        foreach (self::sanitizeColumnKeys($keys) as $key) {
            $group = Cast::toString($known[$key]['group'] ?? '');
            $field = Cast::toString($known[$key]['field'] ?? '');
            $rowKey = Cast::toString($known[$key]['row_key'] ?? '');

            if (!isset(self::MULTI_TRACK_GROUPS[$group])) {
                $other[] = $key;
                continue;
            }

            $multiTrack[$group]['table'] ??= self::groupTables()[$group];
            // A `format` column also carries whatever second column the friendly-label rules
            // need (audio's layer rule reads format_profile). Fetched unconditionally rather
            // than gated on the user preference: it is one narrow column on an already-batched
            // read, and keeping this catalog free of config reads is worth more than skipping it.
            $multiTrack[$group]['columns'][$field] = match (true) {
                $group === 'video' && $field === 'resolution' => ['width', 'height', 'frame_rate'],
                MediaInfoDisplayLabels::translates($group, $field)
                    => array_values(array_unique([$field, ...MediaInfoDisplayLabels::extraColumns($group)])),
                default => [$field],
            };
            $multiTrack[$group]['rowKeys'][$field] = $rowKey;
        }

        return ['multiTrack' => $multiTrack, 'other' => $other];
    }

    private static function sqlSelectExpression(string $group, string $field, string $rowKey, string $alias): string
    {
        // Calculated columns project their declared expression. It is a code-defined
        // constant rather than user input, and it either correlates on mf or reads a
        // derived table the query builder has joined. See CalculatedFieldCatalog.
        if (CalculatedFieldCatalog::isCalculatedSource($group)) {
            return (CalculatedFieldCatalog::expression($group, $field) ?? 'NULL') . ' AS ' . $rowKey;
        }

        if (($keySql = PageResolvedFields::keySql($group . '.' . $field)) !== null) {
            // The keys of the rows the page's resolver works the value out for. See PageResolvedFields.
            return $keySql . ' AS ' . $rowKey;
        }

        if ($group === 'file' && $field === 'created_at') {
            // created_at is stored as text; convert to unix epoch so date formats/sorts work.
            $createdAt = self::qualifiedColumn($alias, 'file', 'created_at');
            return "CAST(strftime('%s', {$createdAt}) AS INTEGER) AS {$rowKey}";
        }

        if ($field === 'fetched_at' && MetadataProviderColumnGroups::isGrain($group, 'title')) {
            // A provider's Last Fetched is stored as text, and shows as a date in the person's
            // format, as File Added does.
            $fetchedAt = self::qualifiedColumn($alias, $group, 'fetched_at');
            return "CAST(strftime('%s', {$fetchedAt}) AS INTEGER) AS {$rowKey}";
        }

        if ($group === 'file' && $field === 'library_folder') {
            // The cell shows the path of the library folder whose id a filter compares.
            return 'COALESCE(' . LibraryOfPathSql::libraryFolderPathOf(self::qualifiedColumn($alias, 'file', 'file_path')) . ", '-') AS {$rowKey}";
        }

        if ($group === 'file' && in_array($field, ['folder_path', 'root_dir', 'folder_name'], true)) {
            // The folder that holds the file, the first folder of its path, and the holding
            // folder's name, as a filter on the field reads them. See FilePathParts.
            $filePath = self::qualifiedColumn($alias, 'file', 'file_path');
            return 'COALESCE(' . self::fieldValueSql('file', $field, $filePath) . ", '-') AS {$rowKey}";
        }

        if ($group === 'entry' && $field === 'volume_plus_entry') {
            // Pack the volume and entry ordinals into a single sortable number.
            $volumeNumber = self::qualifiedColumn('mvo', 'volume', 'number');
            $entryNumber = self::qualifiedColumn('me', 'entry', 'number');
            return EpisodeOrdinal::sql($volumeNumber, $entryNumber) . ' AS ' . $rowKey;
        }

        if (in_array($group, ['title', 'entry', 'mediamanager_entry'], true) && $field === 'release_date') {
            // A release date is a calendar day. Jellyfin and Emby send one with a time, and an
            // episode Sonarr synced before it sent the broadcast day keeps `2025-04-17T04:00:00Z`.
            // The time is not part of the day, so the column shows the first ten characters.
            $releaseDate = self::qualifiedColumn($alias, $group, 'release_date');
            return "substr({$releaseDate}, 1, 10) AS {$rowKey}";
        }

        if ($field === 'originally_available_at') {
            return MediaServerCalendarDay::sql(self::qualifiedColumn($alias, $group, $field)) . ' AS ' . $rowKey;
        }

        if ($group === 'title' && isset(self::PEOPLE_COLUMN_ROLE[$field])) {
            return self::peopleConcatExpression(self::PEOPLE_COLUMN_ROLE[$field], $rowKey);
        }

        // A Details column, or Other Names, lists the rows of the group's title row. See MetadataProviderDetailFields.
        if (MetadataProviderDetailFields::isListField($group, $field)) {
            return MetadataProviderDetailFields::selectSql($field, $alias, $rowKey);
        }

        if ($group === 'mediamanager_title' && isset(self::TITLE_NAME_FIELD_KINDS[$field])) {
            return self::titleNamesConcatExpression(self::TITLE_NAME_FIELD_KINDS[$field], $alias, $rowKey);
        }

        if ($group === 'mediamanager_file' && $field === 'custom_formats') {
            // The ids come from the join table as the JSON list MediaRowEnricher names.
            return MediaManagerFileCustomFormatSql::remoteIdsJson($alias) . ' AS ' . $rowKey;
        }

        if ($group === 'title' && ($field === 'tvdb_id' || $field === 'tmdb_id')) {
            // The column shows the id the provider's data stands on once the manager's ids
            // confirm it, else the stored id, else the id of a provider match a search found.
            // Filters and sorting read the stored id, the manager's. See ShownTitleIdentity.
            $scheme = $field === 'tvdb_id' ? ExternalIdScheme::Tvdb : ExternalIdScheme::Tmdb;

            return ShownTitleIdentity::idSql($scheme, $alias . '.id', self::qualifiedColumn($alias, $group, $field)) . ' AS ' . $rowKey;
        }

        if ($group === 'title' && $field === 'title_tags') {
            // Pack stable key + mutable label per element. MediaRowPresenter
            // evaluates styles against the key and renders the label.
            return "(SELECT group_concat(tag_value, char(30))
                        FROM (
                            SELECT t.tag_key || char(31) || t.label || char(31)
                                || COALESCE(t.color, '') || char(31) || COALESCE(t.icon, '') AS tag_value
                              FROM media_title_tags mtt
                              JOIN tags t ON t.id = mtt.tag_id
                             WHERE mtt.media_title_id = mt.id
                             GROUP BY t.id
                             ORDER BY t.sort_order, t.label_normalized
                        )
                    ) AS {$rowKey}";
        }

        if ($group === 'title' && $field === 'tag_count') {
            return '(SELECT COUNT(DISTINCT mtt.tag_id) FROM media_title_tags mtt'
                . " WHERE mtt.media_title_id = mt.id) AS {$rowKey}";
        }

        if ($group === 'people') {
            // Field key == role_kind slug for this group (see GROUP_COLUMNS).
            return self::unifiedPeopleConcatExpression($field, $rowKey);
        }

        // General-grain raw JSON dumping grounds, capped to a preview.
        // {@see self::JSON_BLOB_DISPLAY_CAP} carries the measured sizes that force it.
        // Only this grain projects here, because the video, audio and text `extra` and
        // `misc` columns top out under 1 KB and reach the row through MediaRowEnricher's
        // batch fetch rather than this SELECT.
        //
        // An empty document projects as NULL rather than as a literal '[]'. The repository
        // writes '[]' for a track that carried no extra fields, which is 42% of
        // `mediainfo_general_tracks` rows in `extra`, and a cell reading "[]" claims content
        // where there is none. The null-pair filter and the population hint
        // both treat it as absent. See {@see self::EMPTY_JSON_DOCUMENTS}.
        if (self::isTruncatedJsonPreviewColumn($group, $field)) {
            $col = self::qualifiedColumn($alias, $group, $field);
            $cap = self::JSON_BLOB_DISPLAY_CAP;
            $nonEmpty = "NULLIF(TRIM({$col}), '')";
            foreach (self::EMPTY_JSON_DOCUMENTS as $emptyDoc) {
                $nonEmpty = "NULLIF({$nonEmpty}, '{$emptyDoc}')";
            }

            return "CASE WHEN length({$nonEmpty}) > {$cap}"
                . " THEN substr({$nonEmpty}, 1, {$cap}) || '…'"
                . " ELSE {$nonEmpty} END AS {$rowKey}";
        }

        if ($group === 'video' && $field === 'resolution') {
            return self::multiTrackResolutionExpression($rowKey);
        }

        if (isset(self::MULTI_TRACK_GROUPS[$group])) {
            return self::multiTrackConcatExpression($group, $field, $rowKey);
        }

        if ($field === 'library_title') {
            // A title or file in two libraries of one server lists both, joined in library
            // order, so a row never reads as held by one library alone.
            $parsed = MediaServerColumnGroups::parse($group);
            if ($parsed !== null) {
                if ($parsed['grain'] === 'title') {
                    return MediaServerWinningRow::titleLibrariesSubquery('mt.id', $parsed['service']) . ' AS ' . $rowKey;
                }
                if ($parsed['grain'] === 'file') {
                    return MediaServerWinningRow::fileLibrariesSubquery('mf.id', $parsed['service']) . ' AS ' . $rowKey;
                }
            }
        }

        return self::qualifiedColumn($alias, $group, $field) . ' AS ' . $rowKey;
    }

    /**
     * The value of `$group.$field` from `$alias."<column>"`, its physical column quoted, and
     * read through {@see fieldValueSql()}. A title field in `media_title_details` takes that
     * table's alias beside `$alias`, a provider field in the episode map's row reads that row
     * through {@see ProviderEpisodeMapFields}, and ID Conflict reads its table through
     * {@see IdConflictFields}.
     */
    private static function qualifiedColumn(string $alias, string $group, string $field): string
    {
        if (IdConflictFields::holds($group, $field)) {
            return IdConflictFields::columnSql($alias, $group);
        }
        if (ProviderEpisodeMapFields::holds($group, $field)) {
            return self::fieldValueSql($group, $field, ProviderEpisodeMapFields::columnSql($alias, self::physicalColumn($group, $field)));
        }

        return self::fieldValueSql(
            $group,
            $field,
            TitleDetailFields::alias($group, $field, $alias) . '."' . str_replace('"', '""', self::physicalColumn($group, $field)) . '"',
        );
    }

    /**
     * Correlated subquery that renders a title's people of one role_kind as a
     * ' | '-joined name list in `sort_order`.
     *
     * `$roleType` is a {@see self::PEOPLE_COLUMN_ROLE} value, and the check makes that a
     * property of this method rather than of whoever calls it. A name that is not one of
     * them yields a column of NULL, which is what an unknown role holds anyway, rather
     * than a literal nobody vouched for.
     */
    private static function peopleConcatExpression(string $roleType, string $rowKey): string
    {
        if (!in_array($roleType, self::PEOPLE_COLUMN_ROLE, true)) {
            return 'NULL AS ' . $rowKey;
        }

        return "(SELECT group_concat(name, ' | ')
                    FROM (
                        SELECT pp.name AS name
                        FROM media_title_people mtp
                        JOIN people pp ON pp.id = mtp.person_id
                        WHERE mtp.media_title_id = mt.id AND mtp.role_kind = '{$roleType}' AND " . ConnectionInUseSql::creditCounts('mtp') . "
                        ORDER BY mtp.sort_order, mtp.id
                    )
                ) AS {$rowKey}";
    }

    /**
     * Correlated subquery that renders one kind of a title's `media_title_names` rows as a
     * ' | '-joined list, from the connection of the media manager row `$alias` names.
     *
     * `$kind` is checked against {@see self::TITLE_NAME_FIELD_KINDS} for the reason
     * {@see self::peopleConcatExpression()} gives.
     */
    private static function titleNamesConcatExpression(string $kind, string $alias, string $rowKey): string
    {
        if (!in_array($kind, self::TITLE_NAME_FIELD_KINDS, true)) {
            return 'NULL AS ' . $rowKey;
        }

        return "(SELECT group_concat(name, ' | ')
                    FROM (
                        SELECT mtn.name AS name
                        FROM media_title_names mtn
                        WHERE mtn.media_title_id = {$alias}.media_title_id
                          AND mtn.connection_id = {$alias}.connection_id
                          AND mtn.kind = '{$kind}'
                        ORDER BY mtn.id
                    )
                ) AS {$rowKey}";
    }

    /**
     * Correlated subquery for a unified People column: the union of the title's album or
     * title-level credits and the item's per-track credits for one role, ' | '-joined and
     * deduplicated by name, with title credits first in `sort_order`. `$roleType` is a
     * GROUP_COLUMNS['people'] entry rather than user input. It correlates on `mt.id` and
     * `mi.id`, because the people group forces the titles dependency, and with it
     * media_items, in MediaTableQueryBuilder.
     *
     * The role is checked against the group's column list for the reason
     * {@see self::peopleConcatExpression()} gives. That list, rather than
     * {@see self::PEOPLE_COLUMN_ROLE}, because this group carries the seven music roles
     * as well as the four the title grain has.
     */
    private static function unifiedPeopleConcatExpression(string $roleType, string $rowKey): string
    {
        if (!in_array($roleType, self::BASE_GROUP_COLUMNS['people'], true)) {
            return 'NULL AS ' . $rowKey;
        }

        return "(SELECT group_concat(name, ' | ')
                    FROM (
                        SELECT name
                        FROM (
                            SELECT pp.name AS name, 0 AS lvl, mtp.sort_order AS ord, mtp.id AS tie
                            FROM media_title_people mtp
                            JOIN people pp ON pp.id = mtp.person_id
                            WHERE mtp.media_title_id = mt.id AND mtp.role_kind = '{$roleType}' AND " . ConnectionInUseSql::creditCounts('mtp') . "
                            UNION ALL
                            SELECT pp.name, 1, mep.sort_order, mep.id
                            FROM media_entry_items mei
                            JOIN media_entry_people mep ON mep.media_entry_id = mei.media_entry_id
                            JOIN people pp ON pp.id = mep.person_id
                            WHERE mei.media_item_id = mi.id AND mep.role_kind = '{$roleType}'
                        )
                        GROUP BY name
                        ORDER BY MIN(lvl), MIN(ord), MIN(tie)
                    )
                ) AS {$rowKey}";
    }

    /**
     * One multi-track column, rendered as its per-track values joined by ' | '.
     */
    private static function multiTrackConcatExpression(string $group, string $field, string $rowKey): string
    {
        $table = self::groupTables()[$group] ?? '';
        if ($table === '') {
            return 'NULL AS ' . $rowKey;
        }

        return self::multiTrackConcatSql($table, $group, $field, 'mt') . ' AS ' . $rowKey;
    }

    /** The ' | '-joined per-track values of one file, in stream order, with tracks aliased `$alias`. */
    private static function multiTrackConcatSql(string $table, string $group, string $field, string $alias): string
    {
        $value = self::qualifiedColumn($alias, $group, $field);

        return "(SELECT group_concat(track_value, ' | ')
                    FROM (
                        SELECT NULLIF(TRIM(CAST({$value} AS TEXT)), '') AS track_value
                        FROM {$table} {$alias}
                        WHERE {$alias}.media_file_id = mf.id" . self::trackRowCondition($group, $alias) . "
                        ORDER BY COALESCE({$alias}.stream_order, {$alias}.id), {$alias}.id
                    ) track_values
                )";
    }

    /**
     * The ORDER BY expression for a multi-track column key, or null for any other key.
     *
     * Text and flags sort by the stored values joined in stream order. A number reads the
     * first track holding one, because joined text sorts "10" before "6". Resolution reads
     * width, then height. Each form correlates on `mf.id`, and no value sorts as '' or 0.
     */
    public static function multiTrackSortExpression(string $key): ?string
    {
        $column = self::columns()[$key] ?? null;
        $group = Cast::toString($column['group'] ?? '');
        $field = Cast::toString($column['field'] ?? '');
        $table = self::groupTables()[$group] ?? '';
        if (!isset(self::MULTI_TRACK_GROUPS[$group]) || $field === '' || $table === '') {
            return null;
        }

        $alias = 'sort_track';
        $streamOrder = "ORDER BY COALESCE({$alias}.stream_order, {$alias}.id), {$alias}.id LIMIT 1";

        if ($group === 'video' && $field === 'resolution') {
            $width = self::qualifiedColumn($alias, 'video', 'width');
            $height = self::qualifiedColumn($alias, 'video', 'height');

            return "COALESCE((SELECT COALESCE({$width}, 0) * 100000 + COALESCE({$height}, 0)"
                . " FROM {$table} {$alias}"
                . " WHERE {$alias}.media_file_id = mf.id AND ({$width} IS NOT NULL OR {$height} IS NOT NULL)" . self::trackRowCondition($group, $alias)
                . " {$streamOrder}), 0)";
        }

        $displayType = Cast::toString(((array) ($column['display'] ?? []))['type'] ?? 'text');
        if (in_array($displayType, self::NUMERIC_TRACK_SORT_TYPES, true)) {
            $value = self::qualifiedColumn($alias, $group, $field);

            return "COALESCE((SELECT CAST({$value} AS REAL) FROM {$table} {$alias}"
                . " WHERE {$alias}.media_file_id = mf.id AND {$value} IS NOT NULL" . self::trackRowCondition($group, $alias)
                . " {$streamOrder}), 0)";
        }

        return 'COALESCE(' . self::multiTrackConcatSql($table, $group, $field, $alias) . ", '') COLLATE NOCASE";
    }

    /**
     * Generates a subquery that derives a structured resolution value from each video stream, in
     * stream order, leaving out a cover image as {@see trackRowCondition()} does.
     *
     * Each track value is encoded as "label:width:height", such as "1080p:1920:1080", so
     * the display formatter can render it several ways:
     *
     *   auto             renders "1080p"
     *   dimensions       renders "1920 x 1080"
     *   label_dimensions renders "1080p (1920x1080)"
     *
     * A multi-track file produces values joined by ' | ', such as
     * "1080p:1920:1080 | 720p:1280:720".
     */
    private static function multiTrackResolutionExpression(string $rowKey): string
    {
        $width = self::qualifiedColumn('mt', 'video', 'width');
        $height = self::qualifiedColumn('mt', 'video', 'height');
        $label = VideoResolution::labelSql($width, $height, self::qualifiedColumn('mt', 'video', 'frame_rate'));
        $table = self::groupTables()['video'];

        // Produce "label:width:height"; width/height default to 0 if NULL.
        $trackExpr = "({$label})"
            . " || ':' || COALESCE(CAST({$width} AS TEXT), '0')"
            . " || ':' || COALESCE(CAST({$height} AS TEXT), '0')";

        return "(SELECT group_concat(track_value, ' | ')
                    FROM (
                        SELECT NULLIF(
                            CASE WHEN {$width} IS NOT NULL OR {$height} IS NOT NULL THEN ({$trackExpr}) ELSE NULL END,
                        '') AS track_value
                        FROM {$table} mt
                        WHERE mt.media_file_id = mf.id" . self::trackRowCondition('video', 'mt') . "
                        ORDER BY COALESCE(mt.stream_order, mt.id), mt.id
                    ) track_values
                ) AS {$rowKey}";
    }


    private static function rowKey(string $group, string $column): string
    {
        return 'col_' . $group . '_' . $column;
    }

    private static function friendlyLabel(string $column): string
    {
        if ($column === 'created_at') {
            return 'File Added';
        }

        if ($column === 'library_id') {
            return 'Library';
        }

        if ($column === 'imdb_id') {
            return 'IMDb ID';
        }

        if ($column === 'volume_plus_entry') {
            return 'Season / Disc + Episode / Track';
        }

        if ($column === 'title_tags') {
            return 'Tags';
        }

        if ($column === 'resolution') {
            return 'Resolution';
        }

        if ($column === 'folder_name') {
            return 'Folder Name';
        }

        if ($column === 'library_folder') {
            return 'Library Folder';
        }

        if ($column === 'folder_path') {
            return 'Folder Path';
        }

        if ($column === 'root_dir') {
            return 'Root Folder';
        }

        // The two raw JSON dumping grounds on every mediainfo track table: `extra` is
        // whatever mediainfo itself could not fit a named field to, `misc` is ours. The
        // "(JSON)" suffix matters among about 400 fields, because a bare "Extra"
        // does
        // not say that the cell holds a JSON document searched as raw text.
        if ($column === 'extra') {
            return 'Extra (JSON)';
        }

        if ($column === 'misc') {
            return 'Misc (JSON)';
        }

        // Music-tag columns whose auto title-casing reads poorly. The mediainfo
        // `part_position`/`track_position` vocabulary is disc/track in music terms.
        $musicLabels = [
            'track_position'        => 'Track Number',
            'track_position_total'  => 'Track Count',
            'part_position'         => 'Disc Number',
            'part_position_total'   => 'Disc Count',
            'album_performer'       => 'Album Artist',
            'isrc'                  => 'ISRC',
            'acoustid_id'           => 'AcoustID',
            'cover'                 => 'Has Cover Art',
            'sub_type'              => 'Sub Type',
            'original_released_date' => 'Original Release Date',
        ];
        if (isset($musicLabels[$column])) {
            return $musicLabels[$column];
        }

        $parts = explode('_', $column);
        $parts = array_map(static function (string $part): string {
            return match (strtolower($part)) {
                'id' => 'ID',
                'tvdb' => 'TVDB',
                'tmdb' => 'TMDB',
                'imdb' => 'IMDb',
                'tvmaze' => 'TVmaze',
                'hdr' => 'HDR',
                'isrc' => 'ISRC',
                'musicbrainz' => 'MusicBrainz',
                default => ucfirst($part),
            };
        }, $parts);

        return implode(' ', $parts);
    }

    /**
     * Columns whose display type differs from their filter declaration's type. Every other
     * column with a declaration displays the declared type, and each entry states why the
     * cell renders differently from how the filter compares the value.
     *
     * @var array<string, string>
     */
    public const array DISPLAY_TYPE_EXCEPTIONS = [
        // MediaRowEnricher replaces the stored library id with the library name.
        'file.library_id'                  => 'text',
        // The cell shows the folder's path, and a filter compares the folder's id.
        'file.library_folder'              => 'text',
        // MediaRowEnricher replaces the stored tag id list with the tag names.
        'mediamanager_title.tags'          => 'text',
        // MediaRowEnricher replaces the stored custom format id list with the format names.
        'mediamanager_file.custom_formats' => 'text',
        // The projection packs key, label, color and icon per tag for the chip renderer.
        'title.title_tags'                 => 'title_tags',
        // The projection packs both numbers, which render as S01E02. See EpisodeOrdinal.
        'entry.volume_plus_entry'          => 'volume_plus_entry',
        // The stored height renders bare as a label, where `integer` prints 1080 as 1,080.
        'release.resolution'               => 'resolution',
        // These project their datetime TEXT unconverted, and `unix_timestamp` renders a non-number as a dash.
        'title.release_date'                => 'text',
        'mediamanager_title.release_date'   => 'text',
        'mediamanager_title.home_release_date' => 'text',
        'mediamanager_title.remote_added_at' => 'text',
        'mediamanager_entry.release_date'   => 'text',
        // An entry's release date is a calendar day. As an epoch it is midnight UTC, which a
        // time zone west of UTC prints as the day before.
        'entry.release_date'                => 'text',
        'general.encoded_date'              => 'text',
        'general.tagged_date'               => 'text',
        'video.encoded_date'                => 'text',
        'video.tagged_date'                 => 'text',
        'audio.encoded_date'                => 'text',
        'audio.tagged_date'                 => 'text',
        'mediamanager_file.remote_added_at' => 'text',
        'plex_title.remote_added_at'        => 'text',
        'plex_volume.remote_added_at'       => 'text',
        'plex_entry.remote_added_at'        => 'text',
        'jellyfin_title.remote_added_at'    => 'text',
        'jellyfin_volume.remote_added_at'   => 'text',
        'jellyfin_entry.remote_added_at'    => 'text',
        'emby_title.remote_added_at'        => 'text',
        'emby_volume.remote_added_at'       => 'text',
        'emby_entry.remote_added_at'        => 'text',
    ];

    /**
     * The display type of a column with no filter declaration. A column with one takes
     * the declared type in {@see self::columns()}.
     */
    private static function displayType(string $column): string
    {
        return $column === 'revision_real' ? 'integer' : 'text';
    }

    /**
     * Determines the default width level (1-10) for a column based on typical data length.
     *
     * The width levels are derived from analysis of actual database column values:
     * Level 1: ~2 chars max   - IDs, codes, language codes
     * Level 2: ~4 chars max   - short status/format codes
     * Level 3: ~5 chars max   - short identifiers
     * Level 4: ~6 chars max   - short text (language, codec)
     * Level 5: ~8 chars max   - status fields
     * Level 6: ~15 chars max  - medium text (quality, tags)
     * Level 7: ~17 chars max  - medium-long text (dates, names)
     * Level 8: ~23 chars max  - long text (encoded info)
     * Level 9: ~56 chars max  - URLs, paths
     * Level 10: unlimited     - very long text (file paths, settings)
     *
     * @param string $column The field key, without its group
     * @return string The width level (1-10)
     */
    /**
     * Determines the default format key for a column when the user has selected "Auto".
     * Overrides the built-in "auto" behavior so that semantically meaningful units are
     * shown without the user having to configure each column manually.
     *
     * Keep this list in sync with the options returned by formatOptionsByDisplayType().
     *
     * @param string $column The field key, without its group
     * @param string $displayType The column's display type
     * @return string A format key, or 'auto' to use the display-type default
     */
    private static function defaultFormat(string $column, string $displayType): string
    {
        // A rating reads as a score with one decimal, 8.3 rather than 8.300. An integer
        // rating, such as a Rotten Tomatoes percentage, keeps the integer default.
        if ($displayType === 'decimal' && ($column === 'rating' || str_starts_with($column, 'rating_'))) {
            return 'decimal_1';
        }

        // A match score runs from 0 to 1, so it reads as 0.89, as the detail panel shows it.
        if ($displayType === 'decimal' && $column === 'match_score') {
            return 'decimal_2';
        }

        // Bazarr's score of a subtitle is a percentage with two decimals, such as 91.67, which
        // is how New Subtitles shows it beside the provider.
        if ($displayType === 'decimal' && $column === 'download_score') {
            return 'decimal_2';
        }

        // An id names a record rather than counting one, so 3195704 reads as itself rather
        // than as 3,195,704.
        if ($displayType === 'integer' && (str_ends_with($column, '_id') || $column === 'provider_id')) {
            return 'raw';
        }

        return match ($column) {
            // Every duration is seconds, canonical titles and entries included, and
            // HH:MM:SS is the one rendering that reads correctly for a 12-second
            // interlude, a 3:45 track and a 2-hour film alike. A per-column format still
            // overrides it.
            'duration' => 'hms',

            // Years and pixel dimensions are identifiers and measurements rather than
            // quantities. Grouping separators make 2026 and 1920 read as counts.
            'release_year', 'year', 'original_year',
            'width', 'height', 'sampled_width', 'sampled_height', 'stored_width', 'stored_height', 'quality_resolution', 'max_height',
            'frame_rate_num', 'frame_rate_den' => 'raw',

            default => 'auto',
        };
    }

    private static function defaultDisplayWidth(string $column): string
    {
        return match ($column) {
            // Raw JSON documents take the widest tier. The projection caps the text.
            'extra' => '9',
            'misc' => '9',
            'format_additional_features' => '6',
            'format_profile' => '3',
            'format_settings_mode' => '4',
            'format_version' => '2',
            'compression_mode' => '4',
            'has_replay_gain' => '3',
            'folder_name' => '7',
            'folder_path' => '9',
            'library_folder' => '9',
            'root_dir' => '7',
            'audio_count' => '1',
            'bit_depth' => '2',
            'bit_rate_mode' => '3',
            'channel_layout' => '4',
            'channel_positions' => '6',
            'certification' => '3',
            'codec_id' => '4',
            'codec_id_compatible' => '8',
            'colour_primaries' => '4',
            'colour_primaries_source' => '7',
            'colour_range' => '4',
            'colour_range_source' => '6',
            'created_at' => '4',
            'custom_formats' => '8',
            'default' => '3',
            'encoded_application' => '9',
            'encoded_application_name' => '5',
            'encoded_application_version' => '9',
            'encoded_date' => '5',
            'encoded_library' => '7',
            'encoded_library_name' => '2',
            'encoded_library_settings' => '10',
            'encoded_library_version' => '10',
            'entry_number' => '2',
            'filename', 'video_filename' => '9',
            'file_extension' => '3',
            'file_type' => '4',
            'file_size' => '4',
            'file_path' => '10',
            'forced' => '3',
            'format' => '3',
            'format_commercial_if_any' => '6',
            'format_level' => '1',
            'format_tier' => '2',
            'genres' => '6',
            'hdr_format' => '5',
            'hdr_format_compatibility' => '5',
            'hdr_format_profile' => '6',
            'hdr_format_version' => '4',
            'hdr_format_level' => '4',
            'hdr_format_settings' => '6',
            'image_count' => '1',
            'language' => '3',
            'language_normalized' => '3',
            'languages' => '6',
            'library_id' => '6',
            'matrix_coefficients' => '4',
            'matrix_coefficients_source' => '7',
            'menu_count' => '1',
            'name' => '7',
            // "S02E13 on Dec 13, 2026" under the Local Format of Settings.
            'next_episode' => '6',
            'original_language' => '3',
            'other_count' => '1',
            'quality_name' => '4',
            'quality_source' => '3',
            'release_group' => '4',
            'resolution' => '4',
            'duration' => '3',
            'number' => '1',
            'volume_plus_entry' => '3',
            'actors' => '8',
            'directors' => '7',
            'writers' => '7',
            'producers' => '7',
            'actor' => '8',
            'director' => '7',
            'writer' => '7',
            'producer' => '7',
            'composer' => '7',
            'performer' => '8',
            'conductor' => '7',
            'lyricist' => '7',
            'arranger' => '7',
            'remixer' => '7',
            'mixer' => '7',
            'crew' => '7',
            'title_tags' => '6',
            'tag_count' => '2',
            'service_kind' => '1',
            'status' => '5',
            'text_count' => '1',
            'tagged_date' => '8',
            'title' => '8',
            'title_path' => '9',
            'album' => '8',
            'album_performer' => '7',
            'track_title' => '8',
            'artist' => '7',
            'artist_title' => '7',
            'track_position' => '2',
            'track_position_total' => '2',
            'part_position' => '2',
            'part_position_total' => '2',
            'original_year' => '3',
            'cover' => '3',
            'genre' => '6',
            'disc_subtitle' => '7',
            'script' => '3',
            'recorded_date' => '7',
            'original_released_date' => '7',
            // MusicBrainz identifiers are 36-char GUIDs.
            'musicbrainz_artist_id', 'musicbrainz_album_artist_id', 'musicbrainz_release_id',
            'musicbrainz_release_group_id', 'musicbrainz_recording_id', 'musicbrainz_track_id',
            'musicbrainz_work_id', 'musicbrainz_disc_id', 'musicbrainz_original_artist_id',
            'musicbrainz_original_album_id' => '9',
            'sub_type' => '4',
            'track_id' => '2',
            'transfer_characteristics' => '4',
            'transfer_characteristics_source' => '7',
            'video_count' => '1',
            default => '5', // medium
        };
    }

    /**
     * The width an Auto column opens at, which it keeps while Auto-Expand Columns is off and while
     * none of its cells holds a value. It is the width of the column's level, or a narrower width
     * of its own for a field whose values are shorter than that, such as a count, a year, or a date,
     * which the level would spread over 160 pixels. The level still sets how wide Auto may grow the
     * column, so a file with several tracks keeps that room. The table draws no Auto column narrower
     * than its whole header, so a width here is for the values alone. A metadata provider column
     * passes the width of its header, which it never opens narrower than.
     */
    private static function openingWidth(string $key, string $widthLevel, int $headerWidth = 0): string
    {
        $pixels = match ($key) {
            // The same fields of other sources hold longer values, so only these open narrow.
            'mediamanager_title.status' => 110,
            'mediamanager_file.languages' => 150,
            default => match (substr($key, (int) strpos($key, '.') + 1)) {
                // A count, a year, a yes or no, and the kind of a title.
                'absolute_number', 'cover', 'directory_extension_count', 'directory_file_count', 'distinct_audio_language_count',
                'distinct_directory_count', 'distinct_extension_count', 'distinct_resolution_count', 'duplicate_group_size',
                'entry_count', 'entry_with_file_count', 'file_accessible', 'file_count', 'file_exists', 'format_count',
                'genre_count', 'has_credits_marker', 'has_intro_marker', 'has_preview_thumbnails', 'hdr_track_count', 'height',
                'is_streamable', 'item_file_count', 'kind', 'language_count', 'language_count_all', 'max_channels',
                'missing_entry_count', 'monitored', 'original_year', 'part_number', 'proper', 'release_year', 'repack', 'sdh_count',
                'track_count', 'track_count_total', 'undefined_language_count', 'version', 'version_count', 'volume_count', 'year' => 70,
                // A percentage, a score, a duration, and an ID.
                'avg_duration', 'completion_percent', 'custom_format_score', 'file_size_deviation_pct', 'quality_cutoff_not_met',
                'tmdb_id', 'total_duration', 'tvdb_id' => 80,
                'channels', 'original_language' => 90,
                // A date, a bitrate, a rating drawn as stars, and a resolution.
                'air_date', 'avg_bit_rate', 'bit_rate', 'home_release_date', 'imdb_id', 'originally_available_at', 'overall_bit_rate',
                'rating_audience', 'rating_imdb', 'rating_metacritic', 'rating_rt_audience', 'rating_rt_critic', 'rating_tmdb',
                'release_date', 'resolution', 'source' => 100,
                // A size, up to "1,023.99 MB", and a short word.
                'avg_file_size', 'chroma_subsampling', 'color_space', 'colour_range', 'container_overhead_bytes', 'file_size',
                'sampling_rate', 'scan_type', 'streaming_service', 'sub_type', 'total_file_size' => 110,
                'format_additional_features', 'parse_state' => 120,
                // A name or a code of a few words.
                'barcode', 'catalog_number', 'content_rating', 'countries', 'edition_title', 'encoded_application_name',
                'frame_rate_mode', 'isrc', 'label', 'library_title' => 140,
                'encoded_date', 'studio' => 150,
                'tagged_date' => 160,
                'encoded_library_version' => 180,
                'spoken_languages' => 200,
                'musicbrainz_recording_id', 'musicbrainz_release_id' => 280,
                default => null,
            },
        };

        return $pixels === null ? self::widthLevelToPixels($widthLevel) : max($pixels, $headerWidth) . 'px';
    }

    /** The width in pixels that holds a date written as the time since it, such as "10 months ago". */
    private const int RELATIVE_DATE_PIXELS = 140;

    /**
     * The width an Auto column opens at in the format its preset gives it. A date written as the time
     * since it is shorter than one with its time of day, such as "2026-12-14 04:00:00", so it opens
     * narrower, and every other format keeps the column's own width.
     */
    public static function openingWidthInFormat(string $columnKey, string $format): string
    {
        $column = self::columns()[$columnKey] ?? null;
        $width = Cast::toString($column['default_width'] ?? '');
        $display = is_array($column['display'] ?? null) ? $column['display'] : [];

        return $format === 'relative' && ($display['type'] ?? '') === 'unix_timestamp'
            ? min((int) $width, self::RELATIVE_DATE_PIXELS) . 'px'
            : $width;
    }

    /**
     * The widths of an Auto metadata provider column whose header shows `$shownLabel`, or null for
     * any other column. The default width is the one the column opens at, or its header's where that
     * is wider, and the Auto maximum is the catalog's, or that of the next width level that holds
     * the header where the label shows a tag, as "TMDB:Certification" beside TheTVDB's column of
     * that name. The header width is the narrowest the column draws at in a narrow window, so its
     * whole header still shows.
     *
     * @return array{default_width: string, auto_max_width: string, header_width: int}|null
     */
    public static function providerAutoWidths(string $columnKey, string $shownLabel): ?array
    {
        $column = self::columns()[$columnKey] ?? null;
        if ($column === null || MetadataProviderColumnGroups::parse(Cast::toString($column['group'] ?? '')) === null) {
            return null;
        }
        $header = HeaderLabelWidth::header($shownLabel);
        $widthLevel = self::widthLevelFitting(Cast::toString($column['width_level'] ?? ''), $header);

        return [
            'default_width'  => self::openingWidth($columnKey, $widthLevel, $header),
            'auto_max_width' => self::widthLevelToAutoMaximumPixels($widthLevel),
            'header_width'   => $header,
        ];
    }

    /**
     * The widths of an Auto task result column whose header shows `$shownLabel`, or null for any
     * other column. A task chooses its result columns' names and types, so no catalog row gives
     * them a width. The values' kind sets the starting width level, a number 3 (90 pixels), a
     * finder's Result 4 (120), and a text 5 (160), and the next level that holds the header
     * replaces it where the header is wider. The header width is the narrowest the column draws
     * at in a narrow window, so its whole header still shows.
     *
     * @return array{default_width: string, auto_max_width: string, header_width: int}|null
     */
    public static function taskResultAutoWidths(string $columnKey, string $type, string $scope, string $shownLabel): ?array
    {
        if (TaskResultFields::fieldOfKey($columnKey) === null) {
            return null;
        }
        $valueLevel = match (TaskResultFields::kind($type, $scope)) {
            TaskResultFields::KIND_NUMBER => '3',
            TaskResultFields::KIND_RESULT => '4',
            default => '5',
        };
        $header = HeaderLabelWidth::header($shownLabel);
        $widthLevel = self::widthLevelFitting($valueLevel, $header);

        return [
            'default_width'  => self::widthLevelToPixels($widthLevel),
            'auto_max_width' => self::widthLevelToAutoMaximumPixels($widthLevel),
            'header_width'   => $header,
        ];
    }

    /**
     * The fields whose Auto column gives a size bar under its numbers the column's whole width
     * level, so the bar is as long as the column less the room after it. A fit to the numbers
     * alone would make the column and the bar only as wide as the widest number. Overall Bit
     * Rate is not one, so its column fits its numbers.
     */
    private const array AUTO_BAR_WIDTH_FIELDS = ['file_size'];

    /**
     * The width an Auto column of the given key gives a size bar under its numbers, which is the
     * width of its level, or null for a column that fits its numbers alone.
     */
    public static function autoBarWidth(string $columnKey): ?string
    {
        $column = self::columns()[$columnKey] ?? null;

        return $column !== null && in_array($column['field'], self::AUTO_BAR_WIDTH_FIELDS, true)
            ? self::widthLevelToPixels(Cast::toString($column['width_level']))
            : null;
    }

    /**
     * Converts a width level (1-10) to a pixel width for use in CSS.
     *
     * @param string $widthLevel The width level (1-10)
     * @return string The pixel width (e.g., '150px') or 'auto'
     */
    private static function widthLevelToPixels(string $widthLevel): string
    {
        return match ($widthLevel) {
            '1' => '30px',
            '2' => '60px',
            '3' => '90px',
            '4' => '120px',
            '5' => '160px',
            '6' => '220px',
            '7' => '300px',
            '8' => '380px',
            '9' => '460px',
            '10' => '600px',
            default => 'auto',
        };
    }

    /**
     * The given width level, or the lowest level above it whose width holds the given pixels.
     * The widest level is the limit, so a header wider than it is cut there.
     */
    private static function widthLevelFitting(string $widthLevel, int $pixels): string
    {
        for ($level = (int) $widthLevel; $level < 10; $level++) {
            if ((int) self::widthLevelToPixels((string) $level) >= $pixels) {
                return (string) $level;
            }
        }

        return (string) max(10, (int) $widthLevel);
    }

    /**
     * Caps adaptive Auto growth while leaving room for multi-track values and rendered
     * decorations. Fit Content ignores these limits.
     */
    private static function widthLevelToAutoMaximumPixels(string $widthLevel): string
    {
        return match ($widthLevel) {
            '1' => '90px',
            '2' => '120px',
            '3' => '220px',
            '4' => '300px',
            '5' => '380px',
            '6' => '460px',
            '7' => '600px',
            '8' => '720px',
            '9' => '840px',
            '10' => '1080px',
            default => '600px',
        };
    }

    /** @return array<string, string> */
    private static function widthOptions(): array
    {
        return [
            'auto'        => 'Auto',
            '30px'        => '30 px',
            '90px'        => '90 px',
            '160px'       => '160 px',
            '300px'       => '300 px',
            '600px'       => '600 px',
            'max-content' => 'Fit content',
            'custom'      => 'Custom',
        ];
    }

    /** @return array<string, string> */
    private static function formatOptionsByDisplayType(string $displayType): array
    {
        return match ($displayType) {
            'bytes' => [
                'auto'  => 'Auto',
                'bytes' => 'Bytes',
                'kb'    => 'KB',
                'mb'    => 'MB',
                'gb'    => 'GB',
                'tb'    => 'TB',
            ],
            'seconds' => [
                'auto'    => 'Auto',
                'seconds' => 'Seconds',
                'minutes' => 'Minutes',
                'hours'   => 'Hours',
                'hms'     => 'HH:MM:SS',
                'ms'      => 'Milliseconds',
            ],
            'minutes' => [
                'auto'    => 'Auto',
                'minutes' => 'Minutes',
                'seconds' => 'Seconds',
                'hours'   => 'Hours',
                'hms'     => 'HH:MM:SS',
                'ms'      => 'Milliseconds',
            ],
            'hours' => [
                'auto'    => 'Auto',
                'hours'   => 'Hours',
                'minutes' => 'Minutes',
                'seconds' => 'Seconds',
                'hms'     => 'HH:MM:SS',
            ],
            'unix_timestamp' => [
                'auto'           => 'Auto',
                'relative'       => 'Relative (3d ago)',
                'date'           => 'YYYY-MM-DD',
                'datetime'       => 'YYYY-MM-DD HH:MM:SS',
                'time_only'      => 'HH:MM:SS',
                'friendly_long'  => 'MMMM DD, YYYY',
                'friendly_short' => 'MMM DD, YYYY',
                'us_date'        => 'MM-DD-YYYY',
                'us_datetime'    => 'MM-DD-YYYY HH:MM:SS',
                'iso8601'        => 'ISO 8601',
                'rfc2822'        => 'RFC 2822',
                'epoch'          => 'Unix Timestamp',
            ],
            'boolean' => [
                'auto'       => 'Auto',
                'yes_no'     => 'Yes/No',
                'true_false' => 'True/False',
                'one_zero'   => '1/0',
            ],
            'fps' => [
                'auto'        => 'Auto',
                'fps'         => 'FPS (3dp)',
                'fps_2'       => 'FPS (2dp)',
                'fps_rounded' => 'FPS (Rounded)',
            ],
            'ratio' => [
                'auto'         => 'Auto',
                'proportional' => 'Proportional (16:9)',
                'decimal_3'    => 'Decimal (3dp)',
                'decimal_2'    => 'Decimal (2dp)',
            ],
            'integer' => [
                'auto'      => 'Auto',
                'thousands' => 'Thousands (1,000)',
                'compact'   => 'Compact (1K, 2M)',
                'raw'       => 'Raw',
            ],
            'bitrate' => [
                'auto'       => 'Auto',
                'auto_scale' => 'Auto Scale',
                'bps'        => 'bps',
                'kbps'       => 'Kbps',
                'mbps'       => 'Mbps',
            ],
            'decimal' => [
                'auto'      => 'Auto',
                'decimal_3' => 'Decimal (3dp)',
                'decimal_2' => 'Decimal (2dp)',
                'decimal_1' => 'Decimal (1dp)',
            ],
            'volume_plus_entry' => [
                'auto'     => 'Auto',
                'standard' => 'S01E01',
                'dotted'   => 'S01.E01',
                'dash'     => 'S01 - E01',
                'x_padded' => '01 x 01',
                'x_plain'  => '1 x 1',
                'numeric'  => '1.01',
            ],
            'resolution' => [
                'auto'             => 'Auto',
                'dimensions'       => 'Dimensions',
                'label_dimensions' => 'Label + Dimensions',
                'uppercase'        => 'Uppercase',
                'lowercase'        => 'Lowercase',
            ],
            'title_tags' => [
                'auto'  => 'Chips',
                'pipe'  => 'Names joined by |',
                'first' => 'First tag',
                'count' => 'Count only',
            ],
            // Path/filename columns: only truncation is meaningful
            'filename' => ['auto'    => 'Auto',
                'mid_sm'  => 'Mid-Truncate (small)',
                'mid_md'  => 'Mid-Truncate (medium)',
                'mid_lg'  => 'Mid-Truncate (large)',
                'path_sm' => 'Path-Truncate (small)',
                'path_lg' => 'Path-Truncate (large)',],
            default => [
                'auto'         => 'Auto',
                'uppercase'    => 'Uppercase',
                'lowercase'    => 'Lowercase',
                'titlecase'    => 'Title Case',
                'alphanumeric' => 'Alphanumeric',
                'initials'     => 'Initials',
                'first_word'   => 'First Word',
                'last_word'    => 'Last Word',
                'mid_sm'       => 'Mid-Truncate (small)',
                'mid_md'       => 'Mid-Truncate (medium)',
                'mid_lg'       => 'Mid-Truncate (large)',
                'path_sm'      => 'Path-Truncate (small)',
                'path_lg'      => 'Path-Truncate (large)',],
        };
    }

    private static function sortKey(string $group, string $column): string
    {
        // The raw JSON dumping grounds are not sortable on any track table. Ordering by
        // the serialized document sorts by whichever key mediainfo happened to emit first,
        // which is noise; an empty sort key marks the column unsortable (as title_tags does)
        // and keeps these out of the multi-track dynamic-sort machinery entirely.
        if ($column === 'extra' || $column === 'misc') {
            return '';
        }
        // A column worked out after the page is read has nothing in SQL to order by.
        if (PageResolvedFields::isKey($group . '.' . $column)) {
            return '';
        }

        return match ($group . '.' . $column) {
            'file.filename' => 'filename',
            'file.file_size' => 'size',
            'general.duration' => 'duration',
            'title.title' => 'title',
            'title.title_tags', 'title.tag_count' => '',
            // A list of format ids in its media manager's order has no useful sort order.
            'mediamanager_file.custom_formats' => '',
            // Path-derived pseudo columns: sort by the underlying file_path
            'file.folder_name' => 'file.file_path',
            'file.folder_path' => 'file.file_path',
            'file.library_folder' => 'file.file_path',
            'file.root_dir' => 'file.file_path',
            default => $group . '.' . $column,
        };
    }
}
