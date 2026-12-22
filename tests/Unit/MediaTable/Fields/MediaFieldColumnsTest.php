<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaFieldColumns;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use PHPUnit\Framework\TestCase;

/**
 * A media table field key never follows its column.
 *
 * Two failures are caught here. A column renamed in the schema without a
 * {@see MediaFieldColumns} entry leaves a field resolving to a column the schema lacks. A
 * key renamed to follow its column, or dropped, strands every preset, tag rule, sort link
 * and filter URL that stored it, and `tests/Fixtures/media-table-field-keys.json` records
 * every key the catalogs publish. `MediaFieldColumnsRenameDrillTest` proves the SQL
 * generators read the map.
 */
final class MediaFieldColumnsTest extends TestCase
{
    private const string LEDGER = __DIR__ . '/../../../Fixtures/media-table-field-keys.json';

    /**
     * Fields computed from other rows or tables, with no column of their own, per group.
     * A media-server group is keyed by its grain as `{service}_<grain>`, a metadata provider
     * group as `{provider}_<grain>`, and the `people` group is derived as a whole.
     *
     * @var array<string, list<string>>
     */
    private const array DERIVED = [
        'file' => ['folder_name', 'folder_path', 'root_dir'],
        'title' => ['title_tags', 'tag_count', 'actors', 'directors', 'writers', 'producers', 'person', 'episode_order'],
        'entry' => ['volume_plus_entry'],
        'video' => ['resolution'],
        'general' => ['analyzed'],
        'mediamanager_title' => ['linked', 'alternate_titles', 'translated_titles'],
        'mediamanager_file' => ['custom_formats'],
        '{service}_title' => ['library_title', 'linked', 'not_sent'],
        '{service}_volume' => ['not_sent'],
        '{service}_entry' => ['not_sent'],
        '{service}_file' => ['library_title'],
        // ID Conflict reads media_title_id_conflicts beside the source's row. See IdConflictFields.
        '{provider}_title' => ['linked', 'match_state', 'other_names', 'id_conflict'],
        'nfo_title' => ['id_conflict'],
        '{provider}_details' => ['keywords', 'companies', 'ratings', 'lists'],
    ];

    public function testEveryStoredFieldResolvesToAColumnTheSchemaHas(): void
    {
        $db = $this->freshSchema();
        $missing = [];
        foreach ($this->currentKeys() as $key) {
            [$group, $field] = explode('.', $key, 2);
            if ($this->isDerived($group, $field)) {
                continue;
            }
            $table = MediaColumnReferenceCatalog::fieldTable($group, $field);
            $column = MediaColumnReferenceCatalog::physicalColumn($group, $field);
            if (!in_array($column, $this->columnsOf($db, $table), true)) {
                $missing[] = "{$key} reads {$table}.{$column}";
            }
        }
        $db->close();

        self::assertSame([], $missing, 'A field reads a column the schema lacks. A renamed column takes a MediaFieldColumns entry.');
    }

    public function testEveryDerivedFieldStillExists(): void
    {
        $keys = array_flip($this->currentKeys());
        foreach (self::DERIVED as $group => $fields) {
            // A provider's Details group has only the fields its answers fill, so a provider field
            // exists when one provider declares it.
            $concrete = match (true) {
                str_starts_with($group, '{service}_') => [MediaServerColumnGroups::groupKey(MediaServerService::from('plex'), substr($group, strlen('{service}_')))],
                str_starts_with($group, '{provider}_') => array_map(
                    static fn(string $type): string => MetadataProviderColumnGroups::groupKey($type, substr($group, strlen('{provider}_'))),
                    MetadataProviderColumnGroups::types(),
                ),
                default => [$group],
            };
            foreach ($fields as $field) {
                $declared = array_filter($concrete, static fn(string $key): bool => isset($keys["{$key}.{$field}"]));
                self::assertNotSame([], $declared, "The derived list names {$group}.{$field}, which no catalog declares.");
            }
        }
    }

    /**
     * A field reading a `*_json` column shows raw JSON in its cell unless {@see MediaFieldColumns}
     * says what the column holds: a name list the cell decodes, an object whose keys are the names,
     * an id list it looks up, or a document it shows whole.
     */
    public function testEveryJsonColumnACatalogExposesIsDeclared(): void
    {
        $undeclared = [];
        foreach ($this->currentKeys() as $key) {
            [$group, $field] = explode('.', $key, 2);
            if ($this->isDerived($group, $field)) {
                continue;
            }
            $table = MediaColumnReferenceCatalog::fieldTable($group, $field);
            $column = MediaColumnReferenceCatalog::physicalColumn($group, $field);
            if (!str_ends_with($column, '_json')) {
                continue;
            }
            if (!MediaFieldColumns::holdsJsonNameList($table, $field)
                && !MediaFieldColumns::holdsJsonNameKeys($table, $field)
                && !MediaFieldColumns::holdsJsonIdList($table, $field)
                && !MediaFieldColumns::holdsJsonDocument($table, $field)
            ) {
                $undeclared[] = "{$key} reads {$table}.{$column}";
            }
        }

        self::assertSame([], $undeclared, 'A field stores JSON that MediaFieldColumns does not declare, so its cell shows the raw text.');
    }

    public function testEveryDeclaredJsonNameListIsAColumnACatalogShows(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();
        $declared = [];
        foreach ($columns as $key => $column) {
            if (MediaColumnReferenceCatalog::holdsJsonNameList(RowCast::string($column['group'] ?? ''), RowCast::string($column['field'] ?? ''))) {
                $declared[] = $key;
            }
        }

        foreach (['title.genres', 'mediamanager_title.genres', 'mediamanager_file.languages', 'plex_title.genres', 'plex_title.labels', 'plex_title.collections', 'jellyfin_title.genres', 'emby_title.collections', 'themoviedb_title.genres', 'themoviedb_title.origin_countries', 'themoviedb_title.spoken_languages'] as $key) {
            self::assertContains($key, $declared);
        }
        self::assertNotContains('mediamanager_title.tags', $declared);
        self::assertNotContains('plex_title.title', $declared);
    }

    public function testEveryPublishedColumnKeyStillResolves(): void
    {
        $this->assertLedgerMatches('columns', array_keys(MediaColumnReferenceCatalog::columns()));
    }

    public function testEveryPublishedFilterKeyStillResolves(): void
    {
        $this->assertLedgerMatches('filters', array_keys(MediaTableMetadata::filterFields()));
    }

    public function testAFieldWithoutAnEntryReadsTheColumnItsKeyNames(): void
    {
        self::assertSame('format', MediaFieldColumns::column('mediainfo_audio_tracks', 'format'));
        self::assertSame('mediaserver_titles', MediaColumnReferenceCatalog::fieldTable('plex_title', 'labels'));
        self::assertFalse(MediaColumnReferenceCatalog::readsSharedString('video', 'format'));
    }

    public function testASharedStringFieldReadsTheStringItsReferenceNames(): void
    {
        self::assertSame('encoded_library_settings_id', MediaColumnReferenceCatalog::physicalColumn('video', 'encoded_library_settings'));
        self::assertSame('mediainfo_video_tracks', MediaColumnReferenceCatalog::fieldTable('video', 'encoded_library_settings'));
        self::assertTrue(MediaColumnReferenceCatalog::readsSharedString('video', 'encoded_library_settings'));
        self::assertTrue(MediaColumnReferenceCatalog::readsSharedString('plex_entry', 'summary'));
        self::assertSame('(SELECT value FROM shared_strings WHERE id = pt.summary_id)', MediaFieldColumns::valueSql('mediaserver_titles', 'summary', 'pt'));
        self::assertSame('pt.title', MediaFieldColumns::valueSql('mediaserver_titles', 'title', 'pt'));
    }

    /**
     * Every reference column {@see SharedStrings} names is in the schema, and holds an id
     * rather than text, so a sweep that counts it never keeps or drops the wrong string.
     */
    public function testEverySharedStringReferenceIsAnIntegerColumnTheSchemaHas(): void
    {
        $db = $this->freshSchema();
        $missing = [];
        foreach (SharedStrings::kinds() as $kind) {
            foreach (SharedStrings::references($kind) as [$table, $column]) {
                $type = $db->querySingle("SELECT type FROM pragma_table_info('" . $table . "') WHERE name = '" . $column . "'");
                if ($type !== 'INTEGER') {
                    $missing[] = $table . '.' . $column;
                }
            }
        }
        $db->close();

        self::assertSame([], $missing);
    }

    /** @param list<string> $current */
    private function assertLedgerMatches(string $catalog, array $current): void
    {
        $ledger = json_decode((string) file_get_contents(self::LEDGER), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($ledger);
        self::assertIsArray($ledger[$catalog] ?? null);
        $published = array_map(RowCast::string(...), $ledger[$catalog]);
        $normalized = self::normalize($current);

        self::assertSame(
            [],
            array_values(array_diff($published, $normalized)),
            "A published {$catalog} key no longer resolves. Stored presets, tag rules, sort links and filter URLs name it."
            . ' Map a renamed column in MediaFieldColumns and keep the key. A removed field needs a migration of the stored keys and an edit to the ledger.',
        );
        self::assertSame(
            [],
            array_values(array_diff($normalized, $published)),
            "A new {$catalog} key is not in tests/Fixtures/media-table-field-keys.json. Add it there, and from then on it never changes.",
        );
    }

    /**
     * Every column and filter key, calculated fields excluded, because their SQL is declared
     * rather than resolved.
     *
     * @return list<string>
     */
    private function currentKeys(): array
    {
        $keys = array_unique(array_merge(
            array_keys(MediaColumnReferenceCatalog::columns()),
            array_keys(MediaTableMetadata::filterFields()),
        ));

        return array_values(array_filter(
            $keys,
            static fn(string $key): bool => !CalculatedFieldCatalog::isCalculatedSource(explode('.', $key, 2)[0]),
        ));
    }

    private function isDerived(string $group, string $field): bool
    {
        if ($group === 'people') {
            return true;
        }
        // A Details column reads the Detailed rows through the title's row, which holds no column of it.
        if (MetadataProviderColumnGroups::isDetails($group) && MetadataProviderDetailFields::isField($field)) {
            return true;
        }
        return in_array($field, self::DERIVED[self::groupPattern($group)] ?? [], true);
    }

    /** A media server group as `{service}_<grain>`, a metadata provider group as `{provider}_<grain>`. */
    private static function groupPattern(string $group): string
    {
        $server = MediaServerColumnGroups::parse($group);
        if ($server !== null) {
            return '{service}_' . $server['grain'];
        }
        $provider = MetadataProviderColumnGroups::parse($group);

        return $provider === null ? $group : '{provider}_' . $provider['grain'];
    }

    /**
     * Keys with every media-server group written as `{service}_<grain>` and every metadata
     * provider group as `{provider}_<grain>`, sorted and unique.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function normalize(array $keys): array
    {
        $normalized = [];
        foreach ($keys as $key) {
            [$group, $field] = explode('.', $key, 2);
            $normalized[] = self::groupPattern($group) . '.' . $field;
        }
        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized;
    }

    private function freshSchema(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        return $db;
    }

    /** @return list<string> */
    private function columnsOf(SqliteConnection $db, string $table): array
    {
        $columns = [];
        $result = $db->query('PRAGMA table_xinfo("' . $table . '")');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = RowCast::string($row['name'] ?? '');
        }
        $result->finalize();

        return $columns;
    }
}
