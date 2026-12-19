<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeclaredCatalogs;

/**
 * The calculated-field catalog is the single authority behind the "Calculated" menu:
 * both the filter catalog and the column catalog generate their calc_* groups from it,
 * so these tests fence the contract every consumer relies on.
 */
final class CalculatedFieldCatalogTest extends TestCase
{
    /** Builds real rollup tables with two live duplicates and one deleted duplicate. */
    private function rollupDatabase(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO media_files
            (id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, deleted_at, created_at) VALUES
            (1, '/a/one.mkv', 'one.mkv', 'mkv', 100, 1, 'same', NULL, '2026-01-01'),
            (2, '/a/two.mkv', 'two.mkv', 'mkv', 100, 1, 'same', NULL, '2026-01-01'),
            (3, '/a/gone.mkv', 'gone.mkv', 'mkv', 100, 1, 'same', '2026-01-02', '2026-01-01')"));

        return $db;
    }

    public function testEveryRollupMaterializesAndJoinsThroughItsIndex(): void
    {
        $db = $this->rollupDatabase();
        $keys = array_keys(DeclaredCatalogs::derivedTables());
        self::assertGreaterThan(10, count($keys));
        foreach ($keys as $key) {
            $statements = CalculatedFieldCatalog::materializationStatements($key);
            self::assertNotNull($statements);
            foreach ($statements as $statement) {
                self::assertTrue($db->exec($statement), $key . ': ' . $db->lastErrorMsg());
            }
            self::assertTrue($db->exec($statements['drop']));
            self::assertTrue($db->exec($statements['create']));
            self::assertTrue($db->exec($statements['index']));
        }
        $join = implode(' ', CalculatedFieldCatalog::derivedJoins(['file_edge'], true));
        $result = $db->query('SELECT cfe.file_count FROM media_files mf ' . $join . ' WHERE mf.id = 1');
        self::assertNotFalse($result, $db->lastErrorMsg());
        self::assertSame(['file_count' => 2], $result->fetchArray(SQLITE3_ASSOC));
        $index = $db->query('PRAGMA index_info(idx_calc_rollup_file_edge)');
        self::assertNotFalse($index);
        self::assertSame('edge_hash', $index->fetchArray(SQLITE3_ASSOC)['name'] ?? null);
        self::assertSame('file_size', $index->fetchArray(SQLITE3_ASSOC)['name'] ?? null);
        self::assertFalse($index->fetchArray(SQLITE3_ASSOC));
        self::assertNull(CalculatedFieldCatalog::materializationStatements('unknown'));
        $db->close();
    }

    public function testPagedAndJoinedCalculatedProjectionsExecuteAgainstTheCurrentSchema(): void
    {
        $db = $this->rollupDatabase();
        $base = ' FROM media_files mf'
            . ' LEFT JOIN media_items mi ON mi.id = mf.media_item_id'
            . ' LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1'
            . ' LEFT JOIN media_entries me ON me.id = mei_primary.media_entry_id'
            . ' LEFT JOIN media_titles mt ON mt.id = mi.media_title_id'
            . ' LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id'
            . ' LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id';
        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $_meta) {
                $tables = CalculatedFieldCatalog::derivedTablesFor($source, $field);
                $joins = implode(' ', CalculatedFieldCatalog::derivedJoins($tables));
                $joined = $db->query('SELECT ' . CalculatedFieldCatalog::expression($source, $field) . ' AS value' . $base . ' ' . $joins . ' WHERE mf.id = 1');
                self::assertNotFalse($joined, $source . '.' . $field . ': ' . $db->lastErrorMsg());
                $value = $joined->fetchArray(SQLITE3_ASSOC);
                $page = CalculatedFieldCatalog::pageJoins($tables, 'SELECT 1 AS id');
                $once = $db->query(($page['with'] === [] ? '' : 'WITH ' . implode(', ', $page['with'])) . ' SELECT ' . CalculatedFieldCatalog::expression($source, $field) . ' AS value' . $base . ' ' . implode(' ', $page['joins']) . ' WHERE mf.id = 1');
                self::assertNotFalse($once, $source . '.' . $field . ': ' . $db->lastErrorMsg());
                self::assertSame($value, $once->fetchArray(SQLITE3_ASSOC), $source . '.' . $field);
            }
        }
        $page = CalculatedFieldCatalog::pageJoins(['file_edge'], 'SELECT 1 AS id');
        self::assertSame(2, $db->querySingle('WITH ' . implode(', ', $page['with']) . ' SELECT ' . CalculatedFieldCatalog::expression('calc_file', 'duplicate_group_size') . ' FROM media_files mf ' . implode(' ', $page['joins']) . ' WHERE mf.id = 1'));
        $db->close();
    }

    public function testRequirementResolutionContinuesPastUnknownAndCorrelatedFields(): void
    {
        self::assertSame(
            ['needs' => ['titles', 'media_items'], 'derived' => ['title_entries', 'title_filled']],
            CalculatedFieldCatalog::resolveRequirements(['unknown', 'calc_file.parse_state', 'calc_title.missing_entry_count']),
        );
        self::assertSame('', CalculatedFieldCatalog::identityJoinsFor(['unknown', 'file_edge']));
        self::assertSame('media_items', CalculatedFieldCatalog::identityJoinsFor(['title_entries']));
        self::assertSame('entries', CalculatedFieldCatalog::identityJoinsFor(['title_entries', 'volume_entries']));
        self::assertSame('idx_media_files_edge_live', CalculatedFieldCatalog::scanIndexFor(['file_edge', 'file_edge']));
        self::assertNull(CalculatedFieldCatalog::scanIndexFor(['file_edge', 'file_dir']));
        self::assertNull(CalculatedFieldCatalog::scanIndexFor(['file_edge', 'title_entries']));
        self::assertNull(CalculatedFieldCatalog::scanIndexFor([]));
    }

    public function testSubgroupsFollowTheMainMenuGroupOrder(): void
    {
        // The submenu must repeat the physical group order. That is the whole point of
        // mirroring the main menu one level down. Compare against the *filter* catalog's
        // own ordering of the groups these mirror, not a hand-copied list.
        $physicalOrder = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            $key = Cast::toString($group['group'] ?? '');
            if ($key === '' || ($group['calculated'] ?? false) === true) {
                continue;
            }
            if (in_array($key, ['file', 'title', 'people', 'volume', 'entry', 'general', 'video', 'audio', 'text'], true)) {
                $physicalOrder[] = $key;
            }
        }

        $calcOrder = array_map(
            static fn(string $key): string => substr($key, strlen('calc_')),
            array_keys(CalculatedFieldCatalog::subgroups()),
        );

        self::assertSame($physicalOrder, $calcOrder);
    }

    public function testEverySubgroupDeclaresAtLeastOneField(): void
    {
        foreach (CalculatedFieldCatalog::subgroups() as $source => $label) {
            self::assertNotEmpty(
                CalculatedFieldCatalog::fieldsForSource($source),
                "Calculated group '{$source}' ({$label}) would render as an empty submenu.",
            );
        }
    }

    public function testIsCalculatedSourceOnlyMatchesCalcGroups(): void
    {
        self::assertTrue(CalculatedFieldCatalog::isCalculatedSource('calc_audio'));
        self::assertFalse(CalculatedFieldCatalog::isCalculatedSource('audio'));
        self::assertFalse(CalculatedFieldCatalog::isCalculatedSource(''));
        self::assertFalse(CalculatedFieldCatalog::isCalculatedSource('calc_nope'));
    }

    public function testExpressionIsNullForUnknownField(): void
    {
        self::assertNull(CalculatedFieldCatalog::expression('calc_audio', 'no_such_field'));
        self::assertNull(CalculatedFieldCatalog::expression('audio', 'language_count'));
    }

    public function testEveryFieldResolvesToACollapsedExpression(): void
    {
        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $meta) {
                $expression = CalculatedFieldCatalog::expression($source, $field);
                self::assertIsString($expression, "{$source}.{$field} has no expression.");
                self::assertNotSame('', $expression);
                // Collapsed to single spaces so the emitted SQL carries no declaration
                // indentation into the query log.
                self::assertStringNotContainsString('  ', $expression, "{$source}.{$field} kept its indentation.");
                self::assertStringNotContainsString("\n", $expression);
            }
        }
    }

    public function testEveryPageRollupReadsOnlyThePagesKeys(): void
    {
        foreach (DeclaredCatalogs::derivedTables() as $key => $table) {
            $page = CalculatedFieldCatalog::pageJoins([$key], 'SELECT 1 AS id');

            self::assertSame(['calc_page AS MATERIALIZED (SELECT 1 AS id)'], array_slice($page['with'], 0, 1));
            self::assertCount(2, $page['with']);
            self::assertStringStartsWith('calc_page_' . $key . ' AS MATERIALIZED (', $page['with'][1]);
            foreach (explode(' AND ', $table['scope']) as $conjunct) {
                [$column, $outerColumn] = explode(' = ', $conjunct);
                self::assertStringContainsString($column . ' IN (SELECT ' . $outerColumn . ' FROM media_files mf', $page['with'][1]);
            }
            self::assertSame(['LEFT JOIN calc_page_' . $key . ' ' . $table['alias'] . ' ON ' . $table['on']], $page['joins']);
        }
    }

    public function testEveryDerivedReferenceResolvesToAKnownTable(): void
    {
        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $_meta) {
                foreach (CalculatedFieldCatalog::derivedTablesFor($source, $field) as $derivedKey) {
                    self::assertNotNull(
                        DeclaredCatalogs::derivedTables()[$derivedKey] ?? null,
                        "{$source}.{$field} references unknown derived table '{$derivedKey}'.",
                    );
                }
            }
        }
    }

    /**
     * A derived-backed expression must actually mention its table's alias, otherwise the
     * query pays for a library-wide GROUP BY whose result nothing reads. The exact
     * mistake that is invisible until someone profiles a slow page.
     */
    public function testDerivedBackedExpressionsReferenceTheirAlias(): void
    {
        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $_meta) {
                $derivedKeys = CalculatedFieldCatalog::derivedTablesFor($source, $field);
                if ($derivedKeys === []) {
                    continue;
                }
                $expression = (string) CalculatedFieldCatalog::expression($source, $field);
                foreach ($derivedKeys as $derivedKey) {
                    $table = DeclaredCatalogs::derivedTables()[$derivedKey] ?? null;
                    self::assertNotNull($table);
                    self::assertStringContainsString(
                        $table['alias'] . '.',
                        $expression,
                        "{$source}.{$field} joins '{$derivedKey}' but never reads alias '{$table['alias']}'.",
                    );
                }
            }
        }
    }

    public function testResolveRequirementsPullsInTheJoinADerivedTableCorrelatesAgainst(): void
    {
        // title_files correlates on mi.media_title_id, so requesting it must also request
        // the media_items join. Without that the emitted SQL names an alias that is not there.
        $requirements = CalculatedFieldCatalog::resolveRequirements(['calc_title.file_count']);

        self::assertContains('title_files', $requirements['derived']);
        self::assertContains('media_items', $requirements['needs']);
    }

    public function testResolveRequirementsHandlesMultiTableFieldsAndIgnoresUnknownKeys(): void
    {
        $requirements = CalculatedFieldCatalog::resolveRequirements([
            'calc_title.missing_entry_count',
            'file.filename',
            'not_a_key',
        ]);

        // missing_entry_count spans both the defined-entry and filled-entry rollups.
        self::assertContains('title_entries', $requirements['derived']);
        self::assertContains('title_filled', $requirements['derived']);
        self::assertCount(2, $requirements['derived']);
    }

    public function testCorrelatedFieldsNeedNoDerivedTable(): void
    {
        $requirements = CalculatedFieldCatalog::resolveRequirements(['calc_audio.language_count']);

        self::assertSame([], $requirements['derived']);
        self::assertSame([], $requirements['needs']);
    }

    public function testDerivedJoinsAreEmittedInDeclarationOrderNotRequestOrder(): void
    {
        $first = CalculatedFieldCatalog::derivedJoins(['title_filled', 'title_entries']);
        $second = CalculatedFieldCatalog::derivedJoins(['title_entries', 'title_filled']);

        self::assertSame($first, $second, 'Join order must not depend on which field was referenced first.');
        self::assertCount(2, $first);
    }

    public function testDerivedJoinsIgnoreUnknownKeys(): void
    {
        self::assertSame(['with' => [], 'joins' => []], CalculatedFieldCatalog::pageJoins(['no_such_table'], 'SELECT 1 AS id'));
        self::assertSame([], CalculatedFieldCatalog::derivedJoins(['no_such_table']));
    }

    /**
     * Inner aliases carry a `_c` suffix precisely so a derived table can never shadow an
     * outer alias (mf/mi/me/mt/mg). A collision would silently correlate the rollup to
     * the outer row and turn a library-wide aggregate into a per-row one.
     */
    public function testDerivedTableAliasesCannotCollideWithOuterQueryAliases(): void
    {
        $outerAliases = ['mf', 'mi', 'mt', 'me', 'mvo', 'mg', 'mei_primary', 'mmt', 'pt', 'pf', 'mmf', 'mm', 'l'];
        $seen = [];

        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $_meta) {
                foreach (CalculatedFieldCatalog::derivedTablesFor($source, $field) as $key) {
                    $table = DeclaredCatalogs::derivedTables()[$key] ?? null;
                    self::assertNotNull($table);
                    self::assertNotContains($table['alias'], $outerAliases, "Derived alias '{$table['alias']}' shadows an outer alias.");
                    $seen[$table['alias']] = ($seen[$table['alias']] ?? '') === '' ? $key : $seen[$table['alias']];
                    self::assertSame($key, $seen[$table['alias']], "Alias '{$table['alias']}' is used by two derived tables.");
                }
            }
        }
    }

    // Catalog integration

    /**
     * A calculated field is filterable, and numeric with the range operators unless it
     * declares otherwise. None of them declared otherwise until one answered with a word.
     */
    public function testEveryCalculatedFieldIsFilterableAndNumericUnlessItSaysOtherwise(): void
    {
        $allowed = MediaTableMetadata::allowedFilterFields();
        $filterFields = MediaTableMetadata::filterFields();

        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            self::assertArrayHasKey($source, $allowed, "Calculated source '{$source}' is not filterable.");

            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $meta) {
                self::assertContains($field, $allowed[$source]);

                $key = $source . '.' . $field;
                self::assertArrayHasKey($key, $filterFields);
                $operators = $filterFields[$key]['operators'];
                self::assertIsArray($operators);
                self::assertSame($meta['label'], $filterFields[$key]['label']);

                // Never a plain enum, whichever shape it declares: the distinct-values probe
                // behind one is table-driven and an expression has no table to probe.
                self::assertFalse(MediaTableMetadata::isEnumFilterField($source, $field));

                if (isset($meta['value_type'])) {
                    self::assertSame($meta['value_type'], $filterFields[$key]['value_type'], $key);
                    self::assertSame($meta['operators'] ?? [], $operators, $key);
                    // A field that offers a fixed vocabulary has to publish it, or the
                    // builder sends the browser to the distinct-values endpoint instead.
                    if ($meta['value_type'] === 'static_enum') {
                        self::assertSame($meta['static_values'] ?? [], $filterFields[$key]['static_values'] ?? [], $key);
                    }
                    continue;
                }

                // Range operators are the whole point of a count or average field.
                self::assertContains('gt', $operators);
                self::assertContains('lte', $operators);
                self::assertSame('free', $filterFields[$key]['value_type']);
                self::assertArrayNotHasKey('static_values', $filterFields[$key], $key);
            }
        }
    }

    public function testEveryCalculatedFieldIsAlsoASelectableColumn(): void
    {
        $columns = MediaColumnReferenceCatalog::columns();

        foreach (CalculatedFieldCatalog::subgroups() as $source => $_label) {
            foreach (CalculatedFieldCatalog::fieldsForSource($source) as $field => $meta) {
                $key = $source . '.' . $field;
                self::assertArrayHasKey($key, $columns, "Calculated field '{$key}' is not a column.");
                self::assertSame($meta['label'], $columns[$key]['label']);
                self::assertTrue($columns[$key]['calculated']);
                // Sorting is what makes "worst offender first" possible.
                self::assertTrue($columns[$key]['sortable']);
                self::assertSame($key, $columns[$key]['sort_key']);
            }
        }
    }

    /**
     * Calculated columns live in groups named audio/text/video, but they are per-file
     * scalars. Not per-track values. partitionMultiTrackKeys() routes on the group name
     * alone, so a mis-registration would send them down the per-track batch-fetch path
     * and they would never reach the SELECT.
     */
    public function testCalculatedTrackGroupColumnsAreNotTreatedAsMultiTrack(): void
    {
        $keys = ['calc_audio.language_count', 'calc_text.forced_count', 'calc_video.track_count'];

        $partition = MediaColumnReferenceCatalog::partitionMultiTrackKeys($keys);

        self::assertSame($keys, $partition['other']);
        self::assertSame([], $partition['multiTrack']);
    }

    public function testCalculatedGroupsAppearInTheColumnBuilderFlaggedForTheSubmenu(): void
    {
        $calcGroups = [];
        foreach (MediaColumnReferenceCatalog::groupedBuilderOptions() as $group) {
            if (($group['calculated'] ?? false) === true) {
                $calcGroups[Cast::toString($group['key'] ?? '')] = $group;
            }
        }

        self::assertSame(array_keys(CalculatedFieldCatalog::subgroups()), array_keys($calcGroups));

        foreach ($calcGroups as $key => $group) {
            self::assertNotEmpty($group['options'], "Calculated column group '{$key}' is empty.");
            // The builder payload names fields and never a table.
            self::assertArrayNotHasKey('table', $group);
        }
    }

    public function testCalculatedLabelsAreHumanReadableInBothBuilders(): void
    {
        foreach (CalculatedFieldCatalog::subgroups() as $source => $label) {
            self::assertSame($label, MediaColumnReferenceCatalog::groupLabel($source));
            self::assertStringStartsWith('Calc: ', $label, "Group '{$source}' is ambiguous when selected.");
            self::assertStringNotContainsString('_', $label, "Group '{$source}' leaked a raw key.");
        }
    }

    public function testSourceCollectionsAndSingleIndexlessRequestsKeepTheirContracts(): void
    {
        self::assertArrayHasKey('duplicate_group_size', CalculatedFieldCatalog::fieldsForSource('calc_file'));
        self::assertArrayHasKey('parse_state', CalculatedFieldCatalog::fieldsForSource('calc_file'));
        self::assertNull(CalculatedFieldCatalog::scanIndexFor(['unknown']));
        self::assertNull(CalculatedFieldCatalog::scanIndexFor(['title_files']));
        self::assertSame('calc_rollup_file_edge', CalculatedFieldCatalog::materializedTableName('file_edge'));
    }

    /** A disc with no track, as a song's move to another disc leaves one, is not counted, joined or paged. */
    public function testSeasonsAndDiscsCountsOnlyAVolumeHoldingAnEntry(): void
    {
        $db = $this->rollupDatabase();
        self::assertTrue($db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/a', 'album', '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec('UPDATE media_files SET media_item_id = 1 WHERE id = 1'));
        self::assertTrue($db->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '2026-01-01', '2026-01-01'), (2, 1, 2, '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 2, 1, 7, '2026-01-01', '2026-01-01'), (2, 2, 1, 8, '2026-01-01', '2026-01-01')"));
        $base = ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id';
        $joins = implode(' ', CalculatedFieldCatalog::derivedJoins(CalculatedFieldCatalog::derivedTablesFor('calc_title', 'volume_count')));

        self::assertSame(1, $db->querySingle('SELECT ' . CalculatedFieldCatalog::expression('calc_title', 'volume_count') . $base . ' ' . $joins . ' WHERE mf.id = 1'));
        $page = CalculatedFieldCatalog::pageJoins(CalculatedFieldCatalog::derivedTablesFor('calc_title', 'volume_count'), 'SELECT 1 AS id');
        self::assertSame(1, $db->querySingle('WITH ' . implode(', ', $page['with']) . ' SELECT ' . CalculatedFieldCatalog::expression('calc_title', 'volume_count') . $base . ' ' . implode(' ', $page['joins']) . ' WHERE mf.id = 1'));
        $db->close();
    }

    public function testParseStatesDistinguishCompanionsFromMediaWithUnknownExtensions(): void
    {
        $db = $this->rollupDatabase();
        self::assertTrue($db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/a', 'movie', '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '2026-01-01', '2026-01-01')"));
        self::assertTrue($db->exec('UPDATE media_files SET media_item_id = 1 WHERE id = 1'));
        $expression = CalculatedFieldCatalog::expression('calc_file', 'parse_state');
        self::assertNotNull($expression);
        $sql = 'SELECT ' . $expression . ' FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id LEFT JOIN media_titles mt ON mt.id = mi.media_title_id LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1 WHERE mf.id = 1';
        foreach (['mkv' => 'Film', 'MKV' => 'Film', 'srt' => 'Companion', '' => 'Film'] as $extension => $expected) {
            $statement = $db->prepare('UPDATE media_files SET file_extension = :extension WHERE id = 1');
            self::assertNotFalse($statement);
            self::assertTrue($statement->bindValue(':extension', $extension, SQLITE3_TEXT));
            self::assertNotFalse($statement->execute());
            self::assertSame($expected, $db->querySingle($sql));
            $statement->close();
        }
        $db->close();
    }
}
