<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\LikePattern;
use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Extensions\FileTypeName;
use App\Library\Merge\MetadataSourceCounts;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\EpisodeOrdinal;
use App\MediaTable\Fields\IdConflictFields;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\ProviderEpisodeMapFields;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\MetadataProvider\Support\MetadataProviderDetailLinks;

/**
 * Reads the distinct values a filter field holds, capped and sorted, for the filter
 * editor's suggestions.
 *
 * A value of a metadata provider, media manager, or media server row is offered only while its
 * connection is on and not deleted, and a provider's credit only while the connection that wrote
 * it is, because the merge passes over the rest, so a connection that is turned off suggests
 * nothing until it is turned on again.
 */
class DistinctFilterValueRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The distinct profiles the tracks of one stored format hold, a track with none read as null,
     * for a format whose label comes of its layer. One seek on the format's index.
     *
     * @return Result<list<string|null>>
     */
    public function fetchDistinctTrackProfiles(string $source, string $format): Result
    {
        $table = MediaColumnReferenceCatalog::fieldTable($source, 'format_profile');
        if ($table === '') {
            return Result::invalidArgumentFailure('No format profile on ' . $source . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $quotedTable = SqlIdentifier::quote($table);
        $profile = SqlIdentifier::quote(MediaColumnReferenceCatalog::physicalColumn($source, 'format_profile'));
        $formatColumn = SqlIdentifier::quote(MediaColumnReferenceCatalog::physicalColumn($source, 'format'));
        $fetched = $this->sqliteStatementRunner->fetchAll(
            "SELECT DISTINCT {$profile} AS value FROM {$quotedTable} WHERE {$formatColumn} = :format",
            [':format' => [$format, SQLITE3_TEXT]],
            'fetchDistinctTrackProfiles',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_values(array_map(static fn(array $row): ?string => RowCast::nullableString($row['value'] ?? null), $fetched->getValue())),
            'fetchDistinctTrackProfiles ' . $source . ' ' . $format,
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns distinct values for a validated filter field.
     * Fetches up to limit+1 values so callers can detect if the field exceeds the UI cap.
     *
     * @return Result<array<mixed>>
     */
    public function fetchDistinctFilterValues(string $source, string $field, int $limit = 100, string $q = ''): Result
    {
        $q = trim($q);
        $limitClamped = max(1, min($limit, 500));

        if ($source === 'file' && $field === 'file_type') {
            return $this->fetchDistinctFileTypes($limitClamped, $q);
        }

        // The unified People group has no single backing table. Distinct names come from
        // both media_title_people and media_entry_people, scoped to the field's role, where
        // `person` means any role.
        if ($source === 'people') {
            $safe = preg_replace('/[^a-z0-9_]/', '', strtolower($field)) ?? '';
            if ($safe === '') {
                return Result::invalidArgumentFailure('Empty field name.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $role = $safe === 'person' ? null : $safe;
            $roleClause = $role !== null ? ' AND j.role_kind = :role' : '';
            $likeClause = $q !== '' ? " AND LOWER(p.name) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            $sql = "SELECT DISTINCT p.name AS value
                       FROM (SELECT person_id, role_kind FROM media_title_people mtp WHERE " . ConnectionInUseSql::creditCountsAcrossTitles('mtp') . "
                             UNION ALL
                             SELECT person_id, role_kind FROM media_entry_people) j
                       JOIN people p ON p.id = j.person_id
                      WHERE p.name IS NOT NULL AND TRIM(p.name) != ''
                        {$roleClause}
                        {$likeClause}
                      LIMIT " . ($limitClamped + 1);
            $bindings = [];
            if ($role !== null) {
                $bindings[':role'] = [$role, SQLITE3_TEXT];
            }
            if ($q !== '') {
                $bindings[':q'] = [LikePattern::escape($q), SQLITE3_TEXT];
            }
            return $this->shapeDistinctFilterValues($sql, $bindings, $limitClamped, $source, $field);
        }

        // The source's table comes from the shared group catalog, so a new group or
        // media-server service is suggestible without an edit here. A column in a side
        // table holds every distinct value it ever had, so the suggestion list reads that
        // table directly and needs no join. See
        // {@see \App\MediaTable\Fields\TitleDetailFields}.
        $mediaServerSource = MediaServerColumnGroups::parse($source);
        $table = MediaColumnReferenceCatalog::fieldTable($source, $field);
        if ($table === '') {
            $table = null;
        }

        // The `mediaserver_*` tables are shared across services, so a per-service
        // subgroup's suggestions are scoped. Unscoped, `plex_title.studio` offers studios
        // only Jellyfin wrote, which are values matching no row the filter can return.
        $providerSource = MetadataProviderColumnGroups::parse($source);
        $mapField = ProviderEpisodeMapFields::holds($source, $field);
        $sourceScope = match (true) {
            $mediaServerSource !== null && $mediaServerSource['service'] !== null => ' AND service = ' . $mediaServerSource['service']->sqlLiteral(),
            // A field of the episode map's row offers the values of the provider's rows alone.
            $mapField && $table !== null => ' AND ' . ProviderEpisodeMapFields::groupScopeSql($source, (string) SqlIdentifier::quote($table)),
            $providerSource !== null => ' AND service = ' . MetadataProviderColumnGroups::sqlLiteral($providerSource['type']),
            default => '',
        };
        // Every read below that takes this scope names one table that holds `connection_id`
        // unqualified, the source's own or `mediaserver_libraries`, so the rows of a connection that
        // is off offer nothing. The episode map's scope reads its provider rows' connections itself.
        if ($table !== null && !$mapField && self::holdsConnections($table)) {
            $sourceScope .= ' AND ' . ConnectionInUseSql::predicate('connection_id');
        }

        if ($table === null) {
            return Result::invalidArgumentFailure('Unknown source: ' . $source, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // Field is validated upstream; strip to safe chars as defense-in-depth
        $safeField = preg_replace('/[^a-z0-9_]/', '', strtolower($field));
        if ($safeField === '' || $safeField === null) {
            return Result::invalidArgumentFailure('Empty field name.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $limit = max(1, min($limit, 500));
        $column = MediaColumnReferenceCatalog::physicalColumn($source, $safeField);

        // A provider's Details field offers the names of its lookup table that the provider's
        // titles link to.
        if ($providerSource !== null && MetadataProviderColumnGroups::isDetails($source) && MetadataProviderDetailLinks::isField($safeField)) {
            $sql = MetadataProviderDetailLinks::distinctValuesSql($safeField, $q !== '', $limit, ConnectionInUseSql::predicate('_dl.connection_id'));
            if ($sql === null) {
                return Result::invalidArgumentFailure('Unknown field: ' . $field, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $bindings = [':service' => [$providerSource['type'], SQLITE3_TEXT]];
            if ($q !== '') {
                $bindings[':q'] = [LikePattern::escape($q), SQLITE3_TEXT];
            }

            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // ID Conflict offers the flags the group's rows read from their table.
        if (IdConflictFields::holds($source, $safeField)) {
            /* sql-identifier: the table is the catalog's literal, the flag IdConflictFields' literal SQL over it, and the scope literal SQL */
            $sql = 'SELECT DISTINCT ' . IdConflictFields::columnSql($table, $source) . ' AS value FROM ' . $table . ' WHERE 1 = 1' . $sourceScope . ' LIMIT ' . ($limit + 1);

            return $this->shapeDistinctFilterValues($sql, [], $limit, $source, $field);
        }

        // A JSON name list offers its distinct elements, scoped to the source's service.
        if (MediaColumnReferenceCatalog::holdsJsonNameList($source, $safeField)) {
            return $this->fetchDistinctJsonTextArrayValues($table, $column, $limit, $q, $sourceScope);
        }

        // An object whose keys are the names offers every key any row holds, and the upstream of each
        // media manager among them, which the Metadata Sources column names after the manager.
        if (MediaColumnReferenceCatalog::holdsJsonNameKeys($source, $safeField)) {
            return $this->fetchDistinctJsonObjectKeys($table, $column, $limit);
        }

        // `library_title` is a joined derived column. It lives on mediaserver_libraries
        // rather than on the satellite row, and the filter and the projection both take it
        // the same way. The generic tail below would compile
        // `SELECT DISTINCT "library_title" FROM mediaserver_titles` and fail prepare().
        if ($mediaServerSource !== null && $safeField === 'library_title') {
            $likeClause = $q !== '' ? " AND LOWER(title) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            $sql = "SELECT DISTINCT title AS value
                       FROM mediaserver_libraries
                      WHERE title IS NOT NULL AND TRIM(title) != ''
                        {$sourceScope}
                        {$likeClause}
                      LIMIT " . ($limit + 1);
            $bindings = $q !== '' ? [':q' => [LikePattern::escape($q), SQLITE3_TEXT]] : [];

            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // A provider's Details column, or its Other Names, lists the items MetadataProviderDetailFields declares, read
        // through the provider's own title rows, because a filter on the group matches only those.
        // Read for every title at once, the items would include the other provider's and the names
        // a media manager gave, which are values that match no file.
        if (MetadataProviderDetailFields::isListField($source, $safeField)) {
            $type = MetadataProviderColumnGroups::parse($source)['type'] ?? '';
            $likeClause = $q !== '' ? " AND LOWER(_dj.value) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            /* sql-identifier: the items are MetadataProviderDetailFields' literal SQL, and the type is the catalog's literal */
            $sql = 'SELECT DISTINCT _dj.value AS value
                      FROM metadataprovider_titles _dt
                      JOIN json_each((SELECT json_group_array(item) FROM (' . MetadataProviderDetailFields::itemsSql($safeField, '_dt') . '))) _dj
                     WHERE _dt.service = ' . MetadataProviderColumnGroups::sqlLiteral($type) . '
                       AND ' . ConnectionInUseSql::predicate('_dt.connection_id') . '
                       AND _dj.value IS NOT NULL' . $likeClause . '
                     LIMIT ' . ($limit + 1);

            return $this->shapeDistinctFilterValues($sql, $q !== '' ? [':q' => [LikePattern::escape($q), SQLITE3_TEXT]] : [], $limit, $source, $field);
        }

        // A media manager title's alternate and translated names are rows of media_title_names.
        $nameKind = $source === 'mediamanager_title' ? (MediaColumnReferenceCatalog::TITLE_NAME_FIELD_KINDS[$safeField] ?? null) : null;
        if ($nameKind !== null) {
            $likeClause = $q !== '' ? " AND LOWER(name) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            $sql = "SELECT DISTINCT name AS value
                       FROM media_title_names
                      WHERE kind = :kind AND (connection_id IS NULL OR " . ConnectionInUseSql::predicate('connection_id') . ")
                        {$likeClause}
                      LIMIT " . ($limit + 1);
            $bindings = [':kind' => [$nameKind, SQLITE3_TEXT]];
            if ($q !== '') {
                $bindings[':q'] = [LikePattern::escape($q), SQLITE3_TEXT];
            }
            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // Generic "person (any role)": distinct names across every role_kind.
        if ($source === 'title' && $safeField === 'person') {
            $likeClause = $q !== '' ? " AND LOWER(p.name) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            $sql = "SELECT DISTINCT p.name AS value
                       FROM media_title_people mtp
                       JOIN people p ON p.id = mtp.person_id
                      WHERE p.name IS NOT NULL AND TRIM(p.name) != ''
                        AND " . ConnectionInUseSql::creditCountsAcrossTitles('mtp') . "
                        {$likeClause}
                      LIMIT " . ($limit + 1);
            $bindings = $q !== '' ? [':q' => [LikePattern::escape($q), SQLITE3_TEXT]] : [];
            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // Title-level people, meaning actors, directors, writers and producers. The
        // distinct names are scoped to the role_kind and resolved from media_title_people
        // into people.
        $peopleRole = ['actors' => 'actor', 'directors' => 'director', 'writers' => 'writer', 'producers' => 'producer'][$source === 'title' ? $safeField : ''] ?? null;
        if ($peopleRole !== null) {
            $likeClause = $q !== '' ? " AND LOWER(p.name) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            $sql = "SELECT DISTINCT p.name AS value
                       FROM media_title_people mtp
                       JOIN people p ON p.id = mtp.person_id
                      WHERE mtp.role_kind = :role
                        AND p.name IS NOT NULL AND TRIM(p.name) != ''
                        AND " . ConnectionInUseSql::creditCountsAcrossTitles('mtp') . "
                        {$likeClause}
                      LIMIT " . ($limit + 1);
            $bindings = [':role' => [$peopleRole, SQLITE3_TEXT]];
            if ($q !== '') {
                $bindings[':q'] = [LikePattern::escape($q), SQLITE3_TEXT];
            }
            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // The entry source has a derived volume-plus-entry value spanning two tables,
        // so it needs a mapped-expression query, not a plain
        // "SELECT DISTINCT field FROM table".
        if ($source === 'entry' && $safeField === 'volume_plus_entry') {
            $expr = $this->entryDistinctValueExpression($safeField);
            if ($expr === null) {
                return Result::invalidArgumentFailure('Unknown entry field: ' . $field, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }

            $likeClause = $q !== '' ? " AND LOWER(CAST({$expr} AS TEXT)) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            $sql = "SELECT DISTINCT CAST({$expr} AS TEXT) AS value
                       FROM media_entries me
                       LEFT JOIN media_volumes mvo ON mvo.id = me.media_volume_id
                       WHERE {$expr} IS NOT NULL
                         AND TRIM(CAST({$expr} AS TEXT)) != ''
                         {$likeClause}
                       LIMIT " . ($limit + 1);
            $bindings = $q !== '' ? [':q' => [LikePattern::escape($q), SQLITE3_TEXT]] : [];

            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // Qualified by the table, so a column the table lacks fails the prepare rather than
        // reading as SQLite's double-quoted string literal.
        $quotedField = SqlIdentifier::quote($table . '.' . $column);
        $quotedTable = SqlIdentifier::quote($table);

        // A shared string field's column holds ids, so the distinct values are the strings
        // those ids name, each read once from the shared table.
        if (MediaColumnReferenceCatalog::readsSharedString($source, $safeField)) {
            $likeClause = $q !== '' ? " AND LOWER(s.value) LIKE '%' || LOWER(:q) || '%' ESCAPE '\\'" : '';
            // A join streams, so the LIMIT stops the walk early. An IN list would collect
            // every reference of the table first, 69 ms against 0.2 ms on a large library's copy.
            $sql = "SELECT DISTINCT s.value AS value
                       FROM {$quotedTable}
                       JOIN " . SharedStrings::TABLE . " s ON s.id = {$quotedField}
                      WHERE {$quotedField} IS NOT NULL {$sourceScope}
                        AND TRIM(s.value) != ''
                        {$likeClause}
                      LIMIT " . ($limit + 1);
            $bindings = $q !== '' ? [':q' => [LikePattern::escape($q), SQLITE3_TEXT]] : [];

            return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
        }

        // A field whose value is worked out from its column, such as File Type from the
        // extension, offers the values its cells show.
        $quotedField = MediaColumnReferenceCatalog::fieldValueSql($source, $safeField, (string) $quotedField);
        $likeClause = '';
        if ($q !== '') {
            $likeClause = ' AND LOWER(CAST(' . $quotedField . ' AS TEXT)) LIKE \'%\' || LOWER(:q) || \'%\' ESCAPE \'\\\'';
        }

        // The extensions of the library's files are few, so a read stops only at the last file. Their
        // index holds the files that are not deleted, which are the ones the table shows.
        $index = '';
        if ($source === 'file' && $safeField === 'file_extension') {
            $index = ' INDEXED BY idx_media_files_sort_file_extension';
            $sourceScope .= ' AND deleted_at IS NULL';
        }

        $sql = "SELECT DISTINCT CAST({$quotedField} AS TEXT) AS value
                   FROM {$quotedTable}{$index}
                   WHERE {$quotedField} IS NOT NULL
                     AND TRIM(CAST({$quotedField} AS TEXT)) != ''
                     {$sourceScope}
                     {$likeClause}
                   LIMIT " . ($limit + 1);

        $bindings = [];
        if ($q !== '') {
            $bindings[':q'] = [LikePattern::escape($q), SQLITE3_TEXT];
        }

        return $this->shapeDistinctFilterValues($sql, $bindings, $limit, $source, $field);
    }

    /** Whether `$table` holds the rows of one connection each, as every source's table does. */
    private static function holdsConnections(string $table): bool
    {
        return str_starts_with($table, 'metadataprovider_') || str_starts_with($table, 'mediaserver_') || str_starts_with($table, 'mediamanager_');
    }

    /**
     * Maps an "episode" catalog column to its post-split SQL expression for
     * distinct-value suggestions (media_entries me + media_volumes meg).
     */
    private function entryDistinctValueExpression(string $field): ?string
    {
        return match ($field) {
            EpisodeOrdinal::FIELD => EpisodeOrdinal::sql(
                'mvo."' . MediaColumnReferenceCatalog::physicalColumn('volume', 'number') . '"',
                'me."' . MediaColumnReferenceCatalog::physicalColumn('entry', 'number') . '"',
            ),
            default               => null,
        };
    }

    /**
     * The File Type values, which are the types of the extensions the library's files have,
     * named in PHP as the cells name them. The extensions come from their index at once. Working
     * the type out for every file and asking for the distinct ones took over a hundred times as
     * long on a large library, which a builder spent before it showed File Type's list.
     *
     * @return Result<array{values: list<string>, over_limit: bool, limit: int}>
     */
    private function fetchDistinctFileTypes(int $limit, string $q): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT LOWER(COALESCE(file_extension, '')) AS value
               FROM media_files INDEXED BY idx_media_files_sort_file_extension
              WHERE deleted_at IS NULL
              GROUP BY file_extension COLLATE NOCASE
              LIMIT 500",
            [],
            'fetchDistinctFilterValues',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $types = [];
        foreach ($rows->getValue() as $row) {
            $type = FileTypeName::of(RowCast::string($row['value'] ?? ''));
            if ($q === '' || stripos($type, $q) !== false) {
                $types[$type] = $type;
            }
        }
        $values = array_values($types);
        usort($values, [self::class, 'compareDistinctFilterValues']);

        return Result::successWithArray([
            'values'     => array_slice($values, 0, $limit),
            'over_limit' => count($values) > $limit,
            'limit'      => $limit,
        ], 'fetchDistinctFilterValues file.file_type', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs a prepared distinct-value SELECT and shapes the {values, over_limit,
     * limit} payload (PHP-side sort + cap). Shared by the generic and episode paths.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<array{values: list<string>, over_limit: bool, limit: int}>
     */
    private function shapeDistinctFilterValues(string $sql, array $bindings, int $limit, string $source, string $field): Result
    {
        /* sql-identifier: every caller quotes its table and column through SqlIdentifier and binds its values */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $bindings,
            'fetchDistinctFilterValues',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $values = [];
        foreach ($fetchResult->getValue() as $row) {
            $values[] = RowCast::string($row['value'] ?? '');
        }

        // Sort in PHP so SQL can return a capped distinct set without DB-side ordering work.
        usort($values, [self::class, 'compareDistinctFilterValues']);

        $overLimit = count($values) > $limit;
        if ($overLimit) {
            $values = array_slice($values, 0, $limit);
        }

        return Result::successWithArray([
            'values'     => $values,
            'over_limit' => $overLimit,
            'limit'      => $limit,
        ], 'fetchDistinctFilterValues ' . $source . '.' . $field, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */

    private function fetchDistinctJsonTextArrayValues(string $table, string $column, int $limit, string $q = '', string $scope = ''): Result
    {
        $q = trim($q);

        // Read a bounded sample of non-empty JSON arrays and flatten in PHP.
        $rowSampleLimit = max($limit * 20, 500);
        $rowSampleLimit = min($rowSampleLimit, 5000);

        // When filtering by q, use a larger sample to increase chance of matches.
        if ($q !== '') {
            $rowSampleLimit = min($rowSampleLimit * 3, 10000);
        }

        $quotedField = SqlIdentifier::quote($table . '.' . $column);
        $quotedTable = SqlIdentifier::quote($table);
        // A search reads only the lists holding it, so a value past the sample's first rows
        // is still found. The JSON-escaped form matches how the list stores it.
        $searchClause = '';
        $bindings = [];
        $jsonQuery = Json::encodeValue($q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($q !== '' && is_string($jsonQuery)) {
            $searchClause = "AND {$quotedField} LIKE :q ESCAPE '\\'";
            $bindings[':q'] = [LikePattern::contains(substr($jsonQuery, 1, -1)), SQLITE3_TEXT];
        }
        $sql = "SELECT {$quotedField}, rowid AS stored_row_id
                FROM {$quotedTable}
                WHERE {$quotedField} IS NOT NULL
                  AND TRIM({$quotedField}) != ''
                  AND {$quotedField} != '[]'
                  {$scope}
                  {$searchClause}
                LIMIT {$rowSampleLimit}";

        /* sql-identifier: the names are quoted above and the scope is the service predicate built from the enum */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $sql,
            $bindings,
            'fetchDistinctJsonTextArrayValues',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $dbRows = $fetchResult->getValue();

        $seen = [];
        $values = [];
        foreach ($dbRows as $row) {
            $raw = RowCast::string(reset($row) ?? '');
            if ($raw === '') {
                continue;
            }

            $json = $raw;
            $decoded = trim($json) === '' ? [] : Json::decodeValue($json, $jsonError);
            if (!is_array($decoded)) {
                $this->logger->warning(StoredJsonProblem::row($table, $column, RowCast::int($row['stored_row_id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no filter values'), LogCategory::forClass(self::class));
                $decoded = [];
            }
            if ($decoded === []) {
                continue;
            }

            foreach ($decoded as $entry) {
                /** @var string $entry */
                $value = mb_trim((string) $entry);
                if ($value === '') {
                    continue;
                }

                // Filter by search query when provided.
                if ($q !== '' && stripos($value, $q) === false) {
                    continue;
                }

                $key = strtolower($value);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $values[] = $value;
            }
        }

        usort($values, [self::class, 'compareDistinctFilterValues']);

        $overLimit = count($values) > $limit;
        if ($overLimit) {
            $values = array_slice($values, 0, $limit);
        }

        return Result::successWithArray([
            'values'     => $values,
            'over_limit' => $overLimit,
            'limit'      => $limit,
        ], 'fetchDistinctJsonTextArrayValues ' . $table . '.' . $column, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every key the JSON objects of one column hold, such as the sources of `metadata_sources_json`.
     *
     * The keys come from a short, closed list, so the whole column is read rather than a sample of
     * its first rows, which could leave out a key only later rows hold. The titles of
     * a large library read in about 60 ms.
     *
     * @return Result<array<mixed>>
     */
    private function fetchDistinctJsonObjectKeys(string $table, string $column, int $limit): Result
    {
        $quotedField = SqlIdentifier::quote($table . '.' . $column);
        $quotedTable = SqlIdentifier::quote($table);

        /* sql-identifier: the table and the column come from the field catalog and are quoted above */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT DISTINCT _k.key AS value
               FROM {$quotedTable}, json_each(CASE WHEN json_valid({$quotedField}) THEN {$quotedField} END) _k
              WHERE _k.type = 'integer'",
            [],
            'fetchDistinctJsonObjectKeys',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $values = [];
        foreach ($fetchResult->getValue() as $row) {
            $value = RowCast::string($row['value'] ?? '');
            if ($value !== '') {
                $values[] = $value;
            }
        }
        $values = MetadataSourceCounts::withUpstreams($values);
        usort($values, [self::class, 'compareDistinctFilterValues']);

        $overLimit = count($values) > $limit;
        if ($overLimit) {
            $values = array_slice($values, 0, $limit);
        }

        return Result::successWithArray([
            'values'     => $values,
            'over_limit' => $overLimit,
            'limit'      => $limit,
        ], 'fetchDistinctJsonObjectKeys ' . $table . '.' . $column, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private static function compareDistinctFilterValues(string $left, string $right): int
    {
        $leftIsNumeric = is_numeric($left);
        $rightIsNumeric = is_numeric($right);

        if ($leftIsNumeric && $rightIsNumeric) {
            $numberComparison = ((float) $left) <=> ((float) $right);
            if ($numberComparison !== 0) {
                return $numberComparison;
            }
        }

        return strnatcasecmp($left, $right);
    }
}
