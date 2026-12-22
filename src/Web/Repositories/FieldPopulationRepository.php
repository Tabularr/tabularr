<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\IdConflictFields;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\ProviderEpisodeMapFields;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;

/**
 * Answers whether a field holds any data anywhere in the library, for the empty-field
 * hints in the column, filter and style builders.
 *
 * There is one tier, and it is never on the page-render path.
 * {@see groupFieldPopulation()} runs a blank-aware aggregate pass over a single group's
 * table, which {@see blankAwarePass()} splits into a few short reads and one long one, plus
 * that group's derived-column probes, and the client fetches it lazily, one
 * request per group, once a builder modal is opened. It is cached per group in
 * {@see VersionedCache} under {@see CacheNamespace::FIELD_POPULATION}, which expires by
 * age, set by {@see \App\Config\SettingsRegistry::FIELD_POPULATION_CACHE_TTL_SECONDS},
 * and is never bumped by a writer. {@see CacheNamespace::ttlSeconds()} says why. Only a
 * successful verdict is stored, because with no write-side bump to evict it a cached
 * transient read failure would be pinned for the whole TTL.
 *
 * A second tier must not come back. A single statement of per-group `EXISTS` subselects
 * emitted inline into every `/media` payload marks an empty source's fields without
 * waiting for the lazy fetch and skips that fetch for an empty group. Both optimize a case
 * that needs none, because the builders decorate fields rather than source options, as
 * `web/assets/js/app/field-population.js` shows, and a pass over an empty table is instant
 * and yields the same all-empty verdicts. What it does do is put a 26-subselect probe on
 * the render path, where a shared 700k-row table turns twelve of them into full scans and
 * the `/media` shell takes 533 ms. A decorative hint has no business on the render path,
 * so the path itself is the fence, and `MediaTableServiceTest` holds it.
 *
 * A value counts as data unless it is NULL, '' after a TRIM, or an empty-document
 * serialization from the one list in
 * {@see MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS}. `'[]'` is the trap.
 * `mediaserver_titles.labels_json` holds `'[]'` in every row and is empty, and the mediainfo
 * `extra` and `misc` columns are the same trap one grain over, because they serialize a
 * track with no extra fields through `json_encode([])`, so 57,800 of 136,000
 * `mediainfo_general_tracks` rows hold `'[]'`. `'{}'` and `'null'` ride along as coverage and
 * match nothing on a real library, where no row in any of the eight columns holds them. A
 * `0` or a `false` is data. Every identifier comes from the code-defined
 * {@see MediaColumnReferenceCatalog} constants and is double-quoted. The only external
 * input is the allowlisted group name, which selects constants and is never concatenated
 * into SQL.
 */
class FieldPopulationRepository
{
    /**
     * How many of a table's first rows each pass before the last reads. Most populated columns
     * hold a value in the first rows, so a small pass settles them and the pass over every row
     * reads only the few columns left, which on a large library takes a group from
     * several seconds to a few hundred milliseconds.
     *
     * @var list<int>
     */
    public const array SAMPLE_ROWS = [2000, 50000];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                  $mainDatabase,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly VersionedCache  $cache,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * Per-column population for one group. It runs a blank-aware aggregate pass over the
     * group's physical catalog columns, then layers the group's derived-column verdicts on
     * top, and returns a flat map keyed by the `"group.field"` strings the builders' option
     * keys use.
     *
     * It is cached per group in {@see VersionedCache} under
     * {@see CacheNamespace::FIELD_POPULATION}, as the class docblock describes. An unknown
     * group is rejected before the cache is consulted, because there is nothing to cache.
     *
     * Only a successful Result is stored. The namespace expires by age alone, so nothing
     * would evict a cached failure and a one-off `SQLITE_BUSY` during a scan would leave
     * every builder unmarked for the whole TTL. Re-running the pass on the next open is
     * cheaper than that.
     *
     * @return Result<array<string, bool>>
     */
    public function groupFieldPopulation(string $group): Result
    {
        $tables = MediaColumnReferenceCatalog::groupTables();
        $groupColumns = MediaColumnReferenceCatalog::groupColumns();
        if (!isset($tables[$group], $groupColumns[$group])) {
            $this->logger->notice('Unknown group requested: ' . $group, LogCategory::forClass(self::class));
            return Result::invalidArgumentFailure('Unknown group: ' . $group, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array<string, bool>> */
        return $this->cache->get(
            CacheNamespace::FIELD_POPULATION,
            'group_population.' . $group,
            fn(): Result => $this->computeGroupFieldPopulation($group),
            static fn(Result $computed): bool => $computed->isSuccess(),
        );
    }

    /**
     * The uncached blank-aware aggregate pass for one group. Invoked by the
     * {@see VersionedCache} loader only on a cold/stale entry.
     *
     * @return Result<array<string, bool>>
     */
    private function computeGroupFieldPopulation(string $group): Result
    {
        $tables = MediaColumnReferenceCatalog::groupTables();
        $groupColumns = MediaColumnReferenceCatalog::groupColumns();

        $table = $tables[$group];
        $catalogColumns = $groupColumns[$group];

        $physicalResult = $this->physicalColumns($table);
        if ($physicalResult->isFailure()) {
            return $physicalResult;
        }
        $physical = $physicalResult->getValue();

        // The fields whose column sits on the group's table take one blank-aware pass. The
        // pass answers per column, so each verdict is mapped back to the field reading it.
        // A field that {@see \App\MediaTable\Fields\TitleDetailFields} places in a side table
        // takes a pass per side table instead. A shared string field's id is non-null exactly
        // when it names a string, so its column takes the same pass.
        $probeFields = [];
        $sideFields = [];
        foreach ($catalogColumns as $field) {
            $column = MediaColumnReferenceCatalog::physicalColumn($group, $field);
            $fieldTable = MediaColumnReferenceCatalog::fieldTable($group, $field);
            if ($fieldTable !== $table) {
                $sideFields[$fieldTable][$column] = $field;
            } elseif (in_array($column, $physical, true)) {
                // Two fields may read one column, as File Type reads the extension's.
                $probeFields[$column][] = $field;
            }
        }
        $verdicts = [];
        if ($probeFields !== []) {
            $verdictsResult = $this->blankAwarePass(
                $table,
                array_map(strval(...), array_keys($probeFields)),
                'groupFieldPopulation(' . $group . ')',
                $this->groupScopeSql($group, $table),
            );
            if ($verdictsResult->isFailure()) {
                return $verdictsResult;
            }
            foreach ($verdictsResult->getValue() as $column => $populated) {
                foreach ($probeFields[$column] ?? [] as $field) {
                    $verdicts[$field] = $populated;
                }
            }
        }

        // ID Conflict reads 1 or 0 for every row of the group, from a table of its own, so it holds a
        // value wherever the group holds a row, as it did as a column of the row.
        if (in_array(IdConflictFields::FIELD, $catalogColumns, true) && IdConflictFields::holds($group, IdConflictFields::FIELD)) {
            $verdicts[IdConflictFields::FIELD] = $this->scopeHoldsRows($table, $this->groupScopeSql($group, $table));
        }

        foreach ($sideFields as $sideTable => $fields) {
            // The episode map's rows count only those of the group's provider, as its own rows do.
            $sideScope = $sideTable === EpisodeMapTitles::TABLE ? ' WHERE ' . ProviderEpisodeMapFields::groupScopeSql($group, (string) SqlIdentifier::quote($sideTable)) : '';
            foreach ($this->columnsPopulated($sideTable, array_map(strval(...), array_keys($fields)), $sideScope) as $column => $populated) {
                $verdicts[$fields[$column]] = $populated;
            }
        }

        // A derived column, which has no physical column, takes an explicit override.
        $derived = $this->derivedVerdicts($group, $verdicts);

        $map = [];
        foreach ($catalogColumns as $field) {
            $key = $group . '.' . $field;
            if (array_key_exists($field, $verdicts)) {
                $map[$key] = $verdicts[$field];
            } elseif (array_key_exists($field, $derived)) {
                $map[$key] = $derived[$field];
            }
            // A catalog column that is neither physically probed nor overridden is left
            // out, so it reads as unknown and the UI leaves it unmarked. The coverage-guard
            // test asserts this never happens for a real schema.
        }

        return Result::successWithArray($map, 'Field population resolved for group ' . $group . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Computes verdicts for a group's derived columns, meaning the ones with no matching
     * physical column. Each expression is verified against
     * {@see MediaColumnReferenceCatalog::sqlSelectExpression()}. A probe failure degrades to
     * the derived key being absent, which leaves the column unmarked rather than wrongly
     * empty.
     *
     * @param array<string, bool> $verdicts Physical-column verdicts already computed for this group.
     * @return array<string, bool>
     */
    private function derivedVerdicts(string $group, array $verdicts): array
    {
        return match ($group) {
            // folder_name / folder_path / root_dir are all sliced from file_path, and the library
            // folder is the library's folder that holds it.
            'file' => $this->fanOutVerdict(['folder_name', 'folder_path', 'root_dir', 'library_folder'], $verdicts['file_path'] ?? false),
            // actors, directors, writers and producers come from
            // media_title_people.role_kind.
            'title' => array_merge($this->peopleVerdicts(), $this->titleTagVerdicts()),
            // Unified people group: column name == role_kind; populated when either
            // the title-level or the per-track credits table carries that role.
            'people' => $this->unifiedPeopleVerdicts(),
            // volume_plus_entry is derived from the volume/entry ordinals.
            'entry' => $this->entryVerdicts(),
            // resolution is derived from width/height on each video track.
            'video' => ['resolution' => ($verdicts['width'] ?? false) || ($verdicts['height'] ?? false)],
            // A file's custom formats are rows of mediamanager_file_custom_formats, read
            // through the file rows of media manager connections that are on.
            'mediamanager_file' => ['custom_formats' => $this->rowsExist('mediamanager_file_custom_formats')],
            default => $this->providerDetailVerdicts($group) + $this->mediaServerDerivedVerdicts($group),
        };
    }

    /**
     * Verdicts for a provider's Details group, whose columns read the Detailed rows through the
     * type's title rows, and for Other Names of its Title group, which reads the names the same
     * way. A field is populated when one title row of the type holds an item of it.
     *
     * @return array<string, bool>
     */
    private function providerDetailVerdicts(string $group): array
    {
        $parsed = MetadataProviderColumnGroups::parse($group);
        $fields = match ($parsed['grain'] ?? '') {
            MetadataProviderColumnGroups::DETAILS => MetadataProviderDetailFields::fieldsFor($parsed['type'] ?? ''),
            'title' => MetadataProviderDetailFields::TITLE_FIELDS,
            default => [],
        };
        if ($parsed === null) {
            return [];
        }
        $out = [];
        foreach ($fields as $field) {
            $result = $this->runner->exists(
                /* sql-identifier: the type is sqlLiteral()'s and the items are MetadataProviderDetailFields' literal SQL */
                'SELECT 1 FROM metadataprovider_titles d WHERE d.service = ' . MetadataProviderColumnGroups::sqlLiteral($parsed['type'])
                . ' AND ' . ConnectionInUseSql::predicate('d.connection_id') . ' AND EXISTS (SELECT 1 FROM (' . MetadataProviderDetailFields::itemsSql($field, 'd') . ') WHERE item IS NOT NULL)',
                [],
                'providerDetailVerdicts(' . $group . '.' . $field . ')',
                LogCategory::forClass(self::class),
            );
            $result->log($this->resultHandler, __METHOD__);
            $out[$field] = $result->isSuccess() && $result->getValue();
        }

        return $out;
    }

    /**
     * Derived verdicts for a media-server group. `library_title` is the only derived column
     * on those grains, and it lives once on `mediaserver_libraries.title` rather than on the
     * satellite row.
     *
     * It is driven off {@see MediaServerColumnGroups::parse()} rather than a list of group
     * names, so a new service's subgroups get the override on their own. A list would be a
     * fence anchored on a copy, and its failure mode here says nothing: the column renders
     * unmarked.
     *
     * @return array<string, bool>
     */
    private function mediaServerDerivedVerdicts(string $group): array
    {
        $parsed = MediaServerColumnGroups::parse($group);
        if ($parsed === null || ($parsed['grain'] !== 'title' && $parsed['grain'] !== 'file')) {
            return [];
        }

        // The same scope groupScopeSql() applies to the physical columns. The libraries
        // registry is service-discriminated too, so a Plex-only install must not report
        // `jellyfin_title.library_title` populated from Plex's library rows.
        return ['library_title' => $this->columnPopulated('mediaserver_libraries', 'title', $this->groupScopeSql($group, 'mediaserver_libraries'))];
    }

    /**
     * The ` WHERE …` body that scopes a group's population probe to the rows that group
     * actually shows, or '' when the group owns its whole table.
     *
     * A row of a metadata provider, media manager, or media server table counts only when its
     * connection is on and not deleted, because the merge passes over the rest, so a column that
     * only a connection that is turned off fills reads as empty.
     *
     * This is what stops a per-service subgroup from inheriting another service's data.
     * The `mediaserver_*` tables are shared and discriminated by `service`, so an unscoped
     * `SUM(CASE WHEN year IS NOT NULL …)` over `mediaserver_titles` reports
     * `plex_title.year` as populated whenever Jellyfin has years, marking a column
     * available that renders blank for every row. That is harmless while Plex is the only
     * writer and wrong the moment a second service syncs, which is the discipline a
     * discriminated shared table needs on every read as well as every mutation.
     */
    private function groupScopeSql(string $group, string $table): string
    {
        $conditions = self::sourceTableHoldsConnections($table) ? [ConnectionInUseSql::predicate(SqlIdentifier::quote($table) . '.connection_id')] : [];
        $provider = MetadataProviderColumnGroups::parse($group);
        $parsed = MediaServerColumnGroups::parse($group);
        if ($provider !== null) {
            $conditions[] = 'service = ' . MetadataProviderColumnGroups::sqlLiteral($provider['type']);
        } elseif ($parsed !== null) {
            // An enum-derived literal rather than user input. See
            // MediaServerService::sqlLiteral().
            $conditions[] = 'service = ' . $parsed['service']->sqlLiteral();
        }

        return $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    }

    /** Whether `$table`, a group's own table, holds a row within the group's scope `$scope`. */
    private function scopeHoldsRows(string $table, string $scope): bool
    {
        $result = $this->runner->exists(
            /* sql-identifier: the table is quoted, and the scope is groupScopeSql()'s literal SQL */
            'SELECT 1 FROM ' . SqlIdentifier::quote($table) . $scope,
            [],
            'scopeHoldsRows(' . $table . ')',
            LogCategory::forClass(self::class),
        );
        $result->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() && $result->getValue();
    }

    /** Whether `$table` holds the rows of one connection each, as every source's table does. */
    private static function sourceTableHoldsConnections(string $table): bool
    {
        return str_starts_with($table, 'metadataprovider_') || str_starts_with($table, 'mediaserver_') || str_starts_with($table, 'mediamanager_');
    }

    /**
     * Whether `$table`, a constant of this class, holds any row. A file's custom formats count
     * only through a file row of a media manager connection that is on.
     */
    private function rowsExist(string $table): bool
    {
        $result = $this->runner->exists(
            /* sql-identifier: ConnectionInUseSql builds static SQL over a literal alias, and the table is quoted */
            $table === 'mediamanager_file_custom_formats'
                ? 'SELECT 1 FROM mediamanager_file_custom_formats c JOIN mediamanager_files f ON f.id = c.mediamanager_file_id WHERE ' . ConnectionInUseSql::predicate('f.connection_id')
                : 'SELECT 1 FROM ' . SqlIdentifier::quote($table),
            [],
            'rowsExist(' . $table . ')',
            LogCategory::forClass(self::class),
        );
        $result->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() && $result->getValue();
    }

    /** @return array{title_tags: bool, tag_count: bool} */
    private function titleTagVerdicts(): array
    {
        $result = $this->runner->exists(
            'SELECT 1 FROM media_title_tags',
            [],
            'titleTagVerdicts',
            LogCategory::forClass(self::class),
        );
        $result->log($this->resultHandler, __METHOD__);
        $populated = $result->isSuccess() && $result->getValue();

        return ['title_tags' => $populated, 'tag_count' => $populated];
    }

    /**
     * @param string[] $columns
     * @return array<string, bool>
     */
    private function fanOutVerdict(array $columns, bool $verdict): array
    {
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = $verdict;
        }
        return $out;
    }

    /**
     * Title people verdicts. A title role is populated when at least one
     * media_title_people row carries that role_kind, and it takes one grouped scan. A credit of a
     * metadata provider connection that is off counts for nothing, as it gives a title nothing.
     *
     * @return array<string, bool>
     */
    private function peopleVerdicts(): array
    {
        $roles = MediaColumnReferenceCatalog::peopleColumnRoles();
        $out = [];
        foreach ($roles as $column => $_role) {
            $out[$column] = false;
        }

        // `/* bulk-read-allow */` covers one row per distinct role_kind, of which there
        // are 5. A GROUP BY is not a bound in general, because `GROUP BY file_path` yields
        // 138,000 groups, so the number is the justification rather than the keyword.
        $result = $this->runner->fetchAll(
            /* sql-identifier: ConnectionInUseSql builds static SQL over a literal alias */
            'SELECT /* bulk-read-allow */ role_kind, COUNT(*) AS c FROM media_title_people mtp WHERE ' . ConnectionInUseSql::creditCountsAcrossTitles('mtp') . ' GROUP BY role_kind',
            [],
            'peopleVerdicts',
            LogCategory::forClass(self::class),
        );
        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $out;
        }

        $counts = [];
        foreach ($result->getValue() as $row) {
            $counts[RowCast::string($row['role_kind'] ?? '')] = RowCast::int($row['c'] ?? 0);
        }
        foreach ($roles as $column => $role) {
            $out[$column] = ($counts[$role] ?? 0) > 0;
        }

        return $out;
    }

    /**
     * Unified people-group verdicts. Each column is a role_kind slug, and it is populated
     * when at least one row of media_title_people or media_entry_people carries that role.
     * It takes one grouped scan over the union.
     *
     * @return array<string, bool>
     */
    private function unifiedPeopleVerdicts(): array
    {
        $columns = MediaColumnReferenceCatalog::groupColumns()['people'] ?? [];
        $out = [];
        foreach ($columns as $column) {
            $out[$column] = false;
        }

        // `/* bulk-read-allow */` again. The UNION reads two big tables, and the grouping
        // collapses them to one row per role_kind, at most 8 across both.
        $result = $this->runner->fetchAll(
            /* sql-identifier: ConnectionInUseSql builds static SQL over a literal alias */
            'SELECT /* bulk-read-allow */ role_kind, COUNT(*) AS c FROM (
                SELECT role_kind FROM media_title_people mtp WHERE ' . ConnectionInUseSql::creditCountsAcrossTitles('mtp') . '
                UNION ALL
                SELECT role_kind FROM media_entry_people
            ) GROUP BY role_kind',
            [],
            'unifiedPeopleVerdicts',
            LogCategory::forClass(self::class),
        );
        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $out;
        }

        $counts = [];
        foreach ($result->getValue() as $row) {
            $counts[RowCast::string($row['role_kind'] ?? '')] = RowCast::int($row['c'] ?? 0);
        }
        foreach ($columns as $column) {
            $out[$column] = ($counts[$column] ?? 0) > 0;
        }

        return $out;
    }

    /**
     * Entry-derived verdicts. The volume and entry ordinals live on their own `number`
     * columns, and volume_plus_entry needs either value.
     *
     * @return array<string, bool>
     */
    private function entryVerdicts(): array
    {
        $volume = $this->columnPopulated('media_volumes', MediaColumnReferenceCatalog::physicalColumn('volume', 'number'));
        $entry = $this->columnPopulated('media_entries', MediaColumnReferenceCatalog::physicalColumn('entry', 'number'));

        return [
            'volume_plus_entry' => $volume || $entry,
        ];
    }

    /**
     * The blank-aware population verdict for one physical column. Any probe failure
     * degrades to `false`, which leaves the column unmarked rather than wrongly
     * populated.
     */
    /**
     * The verdict of each of `$columns` on `$table`, over the rows `$scope` keeps, a ` WHERE …` body
     * or '' for every row, with every column read as unpopulated when the pass fails.
     *
     * @param list<string> $columns
     * @return array<string, bool>
     */
    private function columnsPopulated(string $table, array $columns, string $scope = ''): array
    {
        $result = $this->blankAwarePass($table, $columns, 'columnsPopulated(' . $table . ')', $scope);
        $result->log($this->resultHandler, __METHOD__);
        $verdicts = array_fill_keys($columns, false);
        if ($result->isFailure()) {
            return $verdicts;
        }

        return array_replace($verdicts, $result->getValue());
    }

    private function columnPopulated(string $table, string $column, string $scope = ''): bool
    {
        $result = $this->blankAwarePass($table, [$column], 'columnPopulated(' . $table . '.' . $column . ')', $scope);
        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return false;
        }

        return $result->getValue()[$column] ?? false;
    }

    /**
     * Answers for each of `$columns` whether any row of `$table` holds data, as a
     * `column => populated?` map. A value is data when it is not NULL, not '' after a TRIM, and
     * not one of the empty-document serializations in
     * {@see MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS}.
     *
     * The table is read in passes. Each pass but the last reads the table's first
     * {@see self::SAMPLE_ROWS} rows, and the last reads every row, and each reads only the
     * columns no earlier pass found data in. A pass that reads fewer rows than its limit has
     * read the whole table, so it settles every column and the passes stop there.
     *
     * @param string[] $columns Physical column names from the trusted catalog.
     * @return Result<array<string, bool>>
     */
    private function blankAwarePass(string $table, array $columns, string $context, string $scope = ''): Result
    {
        $emptyDocs = implode(', ', array_map(
            static fn(string $doc): string => "'{$doc}'",
            MediaColumnReferenceCatalog::EMPTY_JSON_DOCUMENTS,
        ));

        $verdicts = array_fill_keys($columns, false);
        $open = array_values($columns);
        foreach ([...self::SAMPLE_ROWS, null] as $limit) {
            // Each column is qualified by its table, so a name the table lacks fails the prepare
            // rather than reading as SQLite's double-quoted string literal. A sample is a
            // subquery that takes the table's name, so the same references read it.
            $exprs = [];
            $references = [];
            foreach ($open as $index => $column) {
                $reference = SqlIdentifier::quote($table . '.' . $column);
                $references[] = (string) $reference;
                $exprs[] = sprintf(
                    "SUM(CASE WHEN %s IS NOT NULL AND TRIM(CAST(%s AS TEXT)) NOT IN ('', {$emptyDocs}) THEN 1 ELSE 0 END) AS c{$index}",
                    $reference,
                    $reference,
                );
            }
            $source = $limit === null
                ? SqlIdentifier::quote($table) . $scope
                : '(SELECT ' . implode(', ', $references) . ' FROM ' . SqlIdentifier::quote($table) . $scope . ' LIMIT ' . $limit . ') AS ' . SqlIdentifier::quote($table);
            $sql = 'SELECT COUNT(*) AS row_count, ' . implode(', ', $exprs) . ' FROM ' . $source;

            /* sql-identifier: the table is quoted through SqlIdentifier above and the expressions come from the catalog */
            $rowResult = $this->runner->fetchOne($sql, [], $context, LogCategory::forClass(self::class));
            if ($rowResult->isFailure()) {
                return $rowResult;
            }
            $row = $rowResult->getValue() ?? [];
            $stillOpen = [];
            foreach ($open as $index => $column) {
                if (RowCast::int($row['c' . $index] ?? 0) > 0) {
                    $verdicts[$column] = true;
                } else {
                    $stillOpen[] = $column;
                }
            }
            $open = $stillOpen;
            if ($open === [] || $limit === null || RowCast::int($row['row_count'] ?? 0) < $limit) {
                break;
            }
        }

        return Result::successWithArray($verdicts, "[$context] verdicts resolved.", LogLevel::Debug);
    }

    /**
     * Reads the physical column names of a table, generated ones too, via PRAGMA table_xinfo.
     *
     * @return Result<string[]>
     */
    private function physicalColumns(string $table): Result
    {
        // PRAGMA table_xinfo cannot be bound; the table name is a trusted catalog
        // constant, double-quoted defensively.
        /* sql-identifier: the table is quoted through SqlIdentifier */
        $result = $this->runner->fetchAll(
            'PRAGMA table_xinfo(' . SqlIdentifier::quote($table) . ')',
            [],
            'physicalColumns(' . $table . ')',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $columns = [];
        foreach ($result->getValue() as $row) {
            $name = RowCast::string($row['name'] ?? '');
            if ($name !== '') {
                $columns[] = $name;
            }
        }

        return Result::successWithArray($columns, 'Physical columns read for ' . $table . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Double-quote a SQL identifier (table/column/alias), escaping embedded quotes. */
}
