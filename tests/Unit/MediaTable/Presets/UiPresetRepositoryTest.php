<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Direct coverage for UiPresetRepository. 704 lines and 24 SQL statements that had none.
 *
 * It *looked* covered: grepping tests/ for the class name returned five hits. All five were `use`
 * imports and `createMock(UiPresetRepository::class)`. Callers mocking it away, which is the
 * opposite of testing it. This is the same shape an audit found in LibraryStatisticsRepository
 * (1,129 lines, 27 SELECTs, zero direct coverage), so the audit that followed is what these tests
 * answer. See docs/CODING_STANDARDS.md, "Never let the development machine decide what a test
 * covers".
 *
 * What the ENVIRONMENT decides here, and how it is handled
 * Two inputs are not the code's to choose, so neither is asserted literally:
 *
 *  - Entropy. `FilterRuleCheck::rowId()` mints a missing filter or style id with
 *    `uniqid('', true)`. A rule id can therefore never be pinned to a literal; the tests
 *    assert its SHAPE (the `rule_`/`style_` prefix), and pin exact ids only by supplying
 *    them on the way in. Which also proves a caller-supplied id is preserved rather than
 *    regenerated.
 *  - The clock. Six statements write `CURRENT_TIMESTAMP`. `created_at`/`updated_at` are
 *    asserted for presence and ordering, never for a literal value.
 *
 * The schema comes from {@see CurrentSchema}, not hand-rolled DDL, so this fixture cannot
 * drift from the real database shape.
 */
final class UiPresetRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;
    /**
     * Real keys from MediaColumnReferenceCatalog, in `saveColumnPreset()`'s declared shape
     * (`array<int, array<string, string>>`).
     *
     * The keys have to be real: unknown keys are dropped one by one, and a list where none
     * survive is now rejected outright on the write path
     * ({@see testColumnKeysThatAllNormalizeToNothingAreRejected}). So a made-up key here
     * would fail the fixture rather than save something subtly different.
     *
     * The shape has to be arrays, not bare strings, even though the catalog implements a
     * `is_string($column)` branch and MediaTablePresetService's comma-separated branch
     * relies on it. That branch is declared nowhere and reaches the repository only behind
     * an inline `@var` that asserts otherwise. Testing it here would mean widening a
     * production type to suit a test; it belongs to the catalog's own contract.
     */
    private const array COLS_TWO = [['key' => 'file.filename'], ['key' => 'title.title']];
    private const array COLS_ONE = [['key' => 'file.filename']];

    /** The keys the two constants above are expected to save, in order. */
    private const array COLS_TWO_KEYS = ['file.filename', 'title.title'];
    private const array COLS_ONE_KEYS = ['file.filename'];

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    public function testUnencodableTitleFormatReturnsFailureWithoutInsertOrUpdate(): void
    {
        $saved = self::assertSucceeded($this->repo->saveTrackTitleFormat('Original', 'Valid'));
        $before = $this->db->querySingle('SELECT COUNT(*) FROM ui_presets');
        $id = $saved['saved_preset_id'];
        foreach ([null, $id] as $presetId) {
            $result = $this->repo->saveTrackTitleFormat('Rejected', "Invalid\xFF", $presetId);
            self::assertTrue($result->isFailure());
            self::assertSame(ResultSubtype::InvalidJsonFailure, $result->getSubtype());
            self::assertStringContainsString('configuration for storage', $result->getMessage());
            self::assertSame($before, $this->db->querySingle('SELECT COUNT(*) FROM ui_presets'));
            self::assertSame('Original', $this->db->querySingle('SELECT name FROM ui_presets WHERE id = ' . (int) $id));
        }
    }

    public function testWorkspaceSanitizingTrimsIdsAndRejectsZeroWithoutLosingLaterIds(): void
    {
        self::assertSucceeded($this->repo->saveTagWorkspace(' Workspace ', ' tag ', ' 12 ', [' 0 ', 'bad', ' 7 ', '7', '8'], 'unknown'));
        $workspaces = self::assertSucceeded($this->repo->getTagWorkspaces());
        self::assertCount(1, $workspaces);
        self::assertSame('Workspace', $workspaces[0]->name);
        self::assertSame('tag', $workspaces[0]->config['tag_key']);
        self::assertSame('12', $workspaces[0]->config['column_preset_id']);
        self::assertSame(['7', '8'], $workspaces[0]->config['style_preset_ids']);
        self::assertSame('flat', $workspaces[0]->config['view']);
        self::assertTrue($this->repo->saveTagWorkspace(' ', 'tag', null, [], 'flat')->isFailure());
        self::assertTrue($this->repo->saveTagWorkspace('Name', ' ', null, [], 'flat')->isFailure());
    }

    /** A filter preset stores its default Also Show mode by the name the URL uses. */
    public function testAFilterPresetStoresItsDefaultAdditionalFiles(): void
    {
        $rule = ['id' => 'sd', 'source' => 'video', 'field' => 'height', 'operator' => 'lte', 'values' => ['480']];
        $state = self::assertSucceeded($this->repo->saveFilterPreset('SD', [$rule], null, AdditionalFiles::WholeTitle));
        self::assertSame('title', $this->decodedConfig($this->rowByName('filter', 'SD'))['additional_files']);

        $presetId = $state['saved_preset_id'];
        self::assertIsString($presetId);
        self::assertSucceeded($this->repo->saveFilterPreset('SD', [$rule], $presetId));
        self::assertSame('', $this->decodedConfig($this->rowByName('filter', 'SD'))['additional_files']);
    }

    public function testPercentageFilterPreservesThresholdConnectorAndDisabledState(): void
    {
        self::assertSucceeded($this->repo->saveFilterPreset(' Percent ', [[
            'id' => 'compare', 'source' => 'file', 'field' => 'file_size', 'operator' => 'percent_below_gte',
            'compare_to' => ['source' => 'general', 'field' => 'file_size'], 'percent' => '12.5',
            'connector' => 'or', 'enabled' => false,
        ]]));
        self::assertSame([[
            'id' => 'compare', 'source' => 'file', 'field' => 'file_size', 'operator' => 'percent_below_gte',
            'values' => [], 'enabled' => false, 'connector' => 'or',
            'compare_to' => ['source' => 'general', 'field' => 'file_size'], 'percent' => '12.5',
        ]], $this->storedFilterRules($this->rowByName('filter', 'Percent')));
    }

    /** A filter with a rule that cannot be applied is refused, new or edited, and nothing is written. */
    public function testAFilterWithAnUnusableRuleIsNeverSavedAsAWiderOne(): void
    {
        $keep = ['id' => 'keep', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => [3 => 42, 8 => 'text']];
        $state = self::assertSucceeded($this->repo->saveFilterPreset('Mixed', [[], $keep]));
        $presetId = $state['saved_preset_id'];
        self::assertIsString($presetId);
        $stored = [['id' => 'keep', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['42', 'text'], 'enabled' => true, 'connector' => 'and']];
        self::assertSame($stored, $this->storedFilterRules($this->rowByName('filter', 'Mixed')));

        foreach ([null, ['source' => 'unknown'] + $keep, ['field' => 'unknown'] + $keep, ['operator' => 'unknown'] + $keep] as $rule) {
            foreach ([null, $presetId] as $id) {
                $result = $this->repo->saveFilterPreset('Mixed', [$keep, $rule], $id);
                self::assertTrue($result->isInvalidArgumentFailure());
                self::assertStringStartsWith('Rule 2', $result->getMessage());
            }
        }
        self::assertSame($stored, $this->storedFilterRules($this->rowByName('filter', 'Mixed')));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'filter'"));
    }

    /** A filter whose every row is empty would match every file. */
    public function testAFilterWithNoRuleFilledInIsRefused(): void
    {
        $blank = ['id' => 'b', 'source' => '', 'field' => '', 'operator' => 'eq', 'values' => [], 'enabled' => true, 'connector' => 'and'];

        self::assertSame('The filter has no rule. Choose a source and a field.', $this->repo->saveFilterPreset('Blank', [$blank])->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM ui_presets'));
        self::assertSucceeded($this->repo->saveFilterPreset('Listed empty', []));
    }

    /** The name a preset is stored under has no character that does not show, and a limit. */
    public function testAPresetNameIsVisibleAndLimited(): void
    {
        $rule = ['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x']];
        self::assertSucceeded($this->repo->saveFilterPreset("Ph\u{202E}oto\u{200B}s", [$rule]));
        $this->rowByName('filter', 'Photos');
        self::assertTrue($this->repo->saveFilterPreset("\u{200B}", [$rule])->isInvalidArgumentFailure());
        self::assertTrue($this->repo->saveTrackTitleFormat(str_repeat('n', 101), 'x')->isFailure());
        self::assertSame('A preset name takes at most 100 characters.', $this->repo->saveFilterPreset(str_repeat('n', 101), [$rule])->getMessage());

        $long = self::assertSucceeded($this->repo->saveFilterPreset(str_repeat('é', 100), [$rule]));
        self::assertIsString($long['saved_preset_id']);
        self::assertSucceeded($this->repo->duplicateFilterPreset($long['saved_preset_id']));
        $this->rowByName('filter', str_repeat('é', 93) . ' (Copy)');
    }

    public function testAPresetAboveTheSizeLimitIsRefused(): void
    {
        $style = ['columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'eq', 'values' => array_fill(0, 10, str_repeat('v', 500)), 'decoration' => []];

        self::assertSame('A preset takes at most 512 KB. This one is larger.', $this->repo->saveStylePreset('Large', ['styles' => array_fill(0, 110, $style)])->getMessage());
        self::assertSame('Column 1 has a name longer than 80 characters.', $this->repo->saveColumnPreset('Label', [['key' => 'file.filename', 'label' => str_repeat('l', 81)]])->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM ui_presets'));
    }

    /** A preview of a preset reads it as an import does, and shows no part of a filter it cannot apply. */
    public function testASanitizedConfigHoldsOnlyWhatTheAppKnows(): void
    {
        $rule = ['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x']];
        self::assertSame(['rules' => []], UiPresetRepository::sanitizedConfig('filter', ['rules' => [$rule, ['field' => 'nope'] + $rule]]));
        $rules = UiPresetRepository::sanitizedConfig('filter', ['rules' => [$rule]])['rules'];
        self::assertIsArray($rules);
        self::assertCount(1, $rules);

        $style = ['id' => 's', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_not_null', 'decoration' => ['textColor' => 'x);--y:url(/z', 'borderColor' => 'style-red']];
        $styles = json_encode(UiPresetRepository::sanitizedConfig('style', ['styles' => [$style]]), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('url', $styles);
        self::assertStringContainsString('style-red', $styles);
        self::assertSame(['version' => UiPreset::STYLE_VERSION, 'styles' => []], UiPresetRepository::sanitizedConfig('style', ['styles' => 'junk']));
        self::assertSame(['file.filename'], array_column(UiPresetRepository::sanitizedConfig('column', [['key' => 'file.filename'], ['key' => 'new.thing']]), 'key'));
    }

    /** An import names what it left out of a preset, and the presets it left out. */
    public function testAnImportSaysWhatItChangedAndLeftOut(): void
    {
        $rule = ['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x']];
        $style = ['id' => 's', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_not_null', 'decoration' => ['textColor' => '#f00;x:y']];
        $skipped = ['Kept from before.'];
        $imported = self::assertSucceeded($this->repo->importUserPresets([
            ['type' => 'filter', 'name' => 'Wider', 'config' => ['rules' => [$rule, ['field' => 'nope'] + $rule]]],
            ['type' => 'filter', 'name' => 'Fine', 'config' => ['rules' => [$rule]]],
            ['type' => 'style', 'name' => 'Colored', 'config' => ['styles' => [$style]]],
            ['type' => 'column', 'name' => 'Newer', 'config' => [['key' => 'file.filename'], ['key' => 'new.thing']]],
            ['type' => 'column', 'name' => 'Empty', 'config' => [['key' => 'new.thing']]],
            ['type' => 'filter', 'name' => "Hid\u{202E}den", 'config' => ['rules' => [$rule]]],
            ['type' => 'filter', 'name' => "\u{200B}", 'config' => ['rules' => [$rule]]],
            ['type' => 'newer', 'name' => 'Newer kind', 'config' => []],
            'junk',
        ], $skipped));

        self::assertSame(4, $imported);
        self::assertSame([
            'Kept from before.',
            'Filter preset "Wider" was left out. Rule 2: “file.nope” is not a field this version knows.',
            'Style preset "Colored" was changed. Style 1: “#f00;x:y” is not a color. Its text color was removed.',
            'Column preset "Newer" was changed. Column 2: “new.thing” is not a column this version knows. The column was left out.',
            'Column preset "Empty" was left out. No column of this preset can be used. Column 1: “new.thing” is not a column this version knows.',
            'Filter preset "Hidden" was changed. Its name has characters that do not show. They were removed.',
            'A preset was left out. It has no name.',
            'Preset “Newer kind” was left out. This version has no presets of its kind.',
            'A preset was left out. It could not be read.',
        ], $skipped);
        self::assertStringNotContainsString('x:y', json_encode($this->decodedConfig($this->rowByName('style', 'Colored')), JSON_THROW_ON_ERROR));
    }

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('ui-presets'));
        $mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $mainDatabase->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success());
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success());
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        $this->repo = new UiPresetRepository(
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new SqliteRunnerFactory(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Built-in rename presets refuse edits and retain their stored values. */
    public function testBuiltInRenameCannotBeEdited(): void
    {
        $this->repo->seedSystemPresetsIfMissing('rename');
        $original = $this->firstRow('rename');
        $id = (string) self::intAt($original, 'id');

        $result = $this->repo->saveRenamePreset('Changed built-in', ['find' => 'x'], $id);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame('invalid_argument_failure', $result->getSubtype()?->value);
        self::assertStringContainsString('built-in system preset', $result->getMessage());
        self::assertSame($original, $this->firstRow('rename'));
    }

    /** Deleting a preset answers the presets left and selects none of them. */
    public function testDeletingAPresetSelectsNoneAndKeepsItsNeighbor(): void
    {
        $this->insertRow('column', 'Selected', isSystem: 0);
        $selectedId = (string) self::intAt($this->firstRow('column'), 'id');
        $this->insertRow('column', 'Neighbor', isSystem: 0);

        $result = $this->repo->deleteColumnPreset($selectedId);
        $state = self::assertSucceeded($result);

        self::assertSame([['presets'], ['Neighbor']], [array_keys($state), $this->namesOf($state)]);
    }

    /**
     * A rejected write leaves the stored preset intact and returns a database failure.
     * @param 'INSERT'|'UPDATE'|'DELETE' $operation
     */
    #[DataProvider('rejectedPresetWrites')]
    public function testRejectedPresetWritesReturnDatabaseFailures(string $operation): void
    {
        $this->save($this->repo->saveColumnPreset('Original', self::COLS_ONE));
        $id = (string) self::intAt($this->firstRow('column'), 'id');
        $this->db->exec("CREATE TRIGGER refuse_preset_write BEFORE " . $operation
            . " ON ui_presets BEGIN SELECT RAISE(ABORT, 'preset write refused'); END");

        $result = match ($operation) {
            'INSERT' => $this->repo->saveColumnPreset('New', self::COLS_TWO),
            'UPDATE' => $this->repo->saveColumnPreset('Changed', self::COLS_TWO, $id),
            'DELETE' => $this->repo->deleteColumnPreset($id),
        };

        self::assertSame([true, ['Original']], [
            $result->isDatabaseFailure(),
            $this->namesOf(self::assertSucceeded($this->repo->getColumnPresets())),
        ]);
    }

    /** @return array<string, array{'INSERT'|'UPDATE'|'DELETE'}> */
    public static function rejectedPresetWrites(): array
    {
        return ['create' => ['INSERT'], 'rename' => ['UPDATE'], 'delete' => ['DELETE']];
    }

    // ---------------------------------------------------------------------
    // Seeding
    // ---------------------------------------------------------------------

    public function testSeedingInsertsTheSystemRenamePresetAndIsIdempotent(): void
    {
        $this->repo->seedSystemPresetsIfMissing('rename');
        self::assertSame(5, $this->countRows('rename'));

        // Idempotent. "safe to call on every boot" is the docblock's claim, and
        // WebRuntimeBootstrapper does exactly that on every worker start.

        // This is no longer a formality. The early-return COUNT that used to make it true
        // was per-process, and FrankenPHP boots several workers against one database: on a
        // fresh install every worker counted zero before any of them had inserted, and each
        // seeded a full set. Which is how a brand-new install ended up showing the same
        // built-in preset twice. The guard now lives inside the INSERT, so calling this
        // repeatedly is the direct test of it.
        $this->repo->seedSystemPresetsIfMissing('rename');
        $this->repo->seedSystemPresetsIfMissing('rename');
        self::assertSame(5, $this->countRows('rename'));

        $row = $this->firstRow('rename');
        self::assertSame('Scene cleanup', self::stringAt($row, 'name'));
        self::assertSame(1, self::intAt($row, 'is_system'));
    }

    /**
     * Column, filter, and style ship no built-in row. Their built-in is the `__none__` sentinel,
     * "Default" columns, "Show All" filters, and "None" styles, so no install has an undeletable
     * preset the user never created.
     */
    public function testColumnFilterAndStyleSeedNothingBecauseTheirBuiltInIsASentinel(): void
    {
        foreach (['column', 'filter', 'style'] as $type) {
            $this->repo->seedSystemPresetsIfMissing($type);

            self::assertSame(0, $this->countRows($type), $type);
        }
    }

    /** An install with no style preset has an empty list, and reading it seeds nothing. */
    public function testGettingStylePresetsOnAnEmptyTableReturnsAnEmptyStateWithoutSeeding(): void
    {
        $result = $this->repo->getStylePresets();

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame([], $this->presetsOf($result->getValue()));
        self::assertSame(0, $this->countRows('style'));
    }

    /**
     * The seeded types are independent, and an unknown type seeds NOTHING rather than
     * silently receiving another type's defaults. The bug that produced the style row above.
     *
     * It is paired with the recursion guard in fetchPresetState(): "seeds nothing" and
     * "self-seed then retry" would otherwise be infinite recursion.
     */
    public function testSeedingAnUnknownTypeInsertsNothing(): void
    {
        $this->repo->seedSystemPresetsIfMissing('bogus');

        self::assertSame(0, $this->countRows('bogus'));
    }

    // ---------------------------------------------------------------------
    // Read path
    // ---------------------------------------------------------------------

    /**
     * An empty column/filter list is a SUCCESSFUL state, not a failure and not a cue to
     * seed something. It is what a fresh install has, and the browser renders its built-in
     * layout for it. This used to self-seed a "Default" row and, if that produced nothing,
     * fail the whole Media Table request.
     */
    public function testGettingColumnPresetsOnAnEmptyTableReturnsAnEmptyStateWithoutSeeding(): void
    {
        self::assertSame(0, $this->countRows('column'));

        $result = $this->repo->getColumnPresets();

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(0, $this->countRows('column'), 'Nothing may be seeded for column.');
        self::assertSame([], $this->presetsOf($result->getValue()));
        self::assertSame(['presets'], array_keys(self::assertSucceeded($result)));
    }

    public function testGettingFilterPresetsOnAnEmptyTableReturnsAnEmptyState(): void
    {
        $result = $this->repo->getFilterPresets();

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(0, $this->countRows('filter'));
        self::assertSame([], $this->presetsOf($result->getValue()));
    }

    public function testSystemPresetsSortBeforeUserPresetsAndThenById(): void
    {
        // ORDER BY is_system DESC, id ASC. Insert deliberately out of that order.
        $this->insertRow('column', 'User A', isSystem: 0);
        $this->insertRow('column', 'System', isSystem: 1);
        $this->insertRow('column', 'User B', isSystem: 0);

        $state = $this->repo->getColumnPresets()->getValue();

        self::assertSame(['System', 'User A', 'User B'], $this->namesOf($state));
    }

    /** A read that leaves a hidden preset out breaks every tab, link, and workspace that names it. */
    public function testHiddenPresetsStayInTheStateAndCarryTheFlag(): void
    {
        $this->insertRow('column', 'Shown', isSystem: 0);
        $this->insertRow('column', 'Hidden', isSystem: 0, isHidden: 1);

        $state = $this->repo->getColumnPresets()->getValue();

        self::assertSame(['Shown', 'Hidden'], $this->namesOf($state));
        self::assertSame([false, true], array_map(
            static fn(mixed $preset): bool => $preset instanceof UiPreset && $preset->isHidden,
            $this->presetsOf($state),
        ));
    }

    /** @return array<string, array{'column'|'filter'|'style'}> */
    public static function hideableTypes(): array
    {
        return ['column' => ['column'], 'filter' => ['filter'], 'style' => ['style']];
    }

    /** @return Result<array<mixed>> */
    private function setHidden(string $type, string $presetId, bool $hidden): Result
    {
        return match ($type) {
            'column' => $this->repo->setColumnPresetHidden($presetId, $hidden),
            'filter' => $this->repo->setFilterPresetHidden($presetId, $hidden),
            default  => $this->repo->setStylePresetHidden($presetId, $hidden),
        };
    }

    #[DataProvider('hideableTypes')]
    public function testHidingAndShowingChangesOnlyTheFlag(string $type): void
    {
        $this->insertRow($type, 'Mine', isSystem: 0, configJson: '{"rules":[]}');
        $before = $this->rowByName($type, 'Mine');
        $id = (string) self::intAt($before, 'id');

        $hidden = $this->setHidden($type, $id, true);
        self::assertFalse($hidden->isFailure(), $hidden->getMessage());
        self::assertSame(array_replace($before, ['is_hidden' => 1]), $this->rowByName($type, 'Mine'));
        self::assertContains('Mine', $this->namesOf($hidden->getValue()), 'The answer lists the hidden preset.');

        $shown = $this->setHidden($type, $id, false);
        self::assertFalse($shown->isFailure(), $shown->getMessage());
        self::assertSame($before, $this->rowByName($type, 'Mine'));
    }

    #[DataProvider('hideableTypes')]
    public function testHidingAnIdOfAnotherTypeOrNoneFailsAndChangesNothing(string $type): void
    {
        $other = $type === 'column' ? 'filter' : 'column';
        $this->insertRow($other, 'Neighbor', isSystem: 0);
        $id = (string) self::intAt($this->rowByName($other, 'Neighbor'), 'id');

        foreach ([$id, '9999', '', 'abc', '0'] as $bad) {
            self::assertTrue($this->setHidden($type, $bad, true)->isFailure(), 'id "' . $bad . '"');
        }
        self::assertSame(0, self::intAt($this->rowByName($other, 'Neighbor'), 'is_hidden'));
    }

    public function testALeftoverSystemColumnCanBeHidden(): void
    {
        $this->insertRow('column', 'Old default', isSystem: 1);
        $column = $this->rowByName('column', 'Old default');
        self::assertFalse($this->repo->setColumnPresetHidden((string) self::intAt($column, 'id'), true)->isFailure());
        self::assertSame(1, self::intAt($this->rowByName('column', 'Old default'), 'is_hidden'));
    }

    public function testSavingAnEditKeepsAPresetHidden(): void
    {
        $this->insertRow('column', 'Mine', isSystem: 0, isHidden: 1);
        $id = (string) self::intAt($this->rowByName('column', 'Mine'), 'id');

        $this->save($this->repo->saveColumnPreset('Renamed', self::COLS_TWO, $id));

        self::assertSame(1, self::intAt($this->rowByName('column', 'Renamed'), 'is_hidden'));
    }

    /** A copy is made to be used, so it is listed whatever its source was. */
    #[DataProvider('hideableTypes')]
    public function testTheCopyOfAHiddenPresetIsShownAndTheSourceStaysHidden(string $type): void
    {
        $this->insertRow($type, 'Mine', isSystem: 0, isHidden: 1, configJson: '{"rules":[]}');
        $id = (string) self::intAt($this->rowByName($type, 'Mine'), 'id');

        $copied = match ($type) {
            'column' => $this->repo->duplicateColumnPreset($id),
            'filter' => $this->repo->duplicateFilterPreset($id),
            default  => $this->repo->duplicateStylePreset($id),
        };

        self::assertFalse($copied->isFailure(), $copied->getMessage());
        self::assertSame(0, self::intAt($this->rowByName($type, 'Mine (Copy)'), 'is_hidden'));
        self::assertSame(1, self::intAt($this->rowByName($type, 'Mine'), 'is_hidden'));
    }

    /** A preset file describes the preset and not this install's menus, so importing one lists it. */
    #[DataProvider('hideableTypes')]
    public function testAnExportedPresetFileCarriesNoHiddenFlag(string $type): void
    {
        $this->insertRow($type, 'Mine', isSystem: 0, isHidden: 1, configJson: '{"rules":[]}');
        $id = (string) self::intAt($this->rowByName($type, 'Mine'), 'id');

        $exported = $this->repo->exportPreset($type, $id);

        self::assertFalse($exported->isFailure(), $exported->getMessage());
        self::assertSame(['version', 'made_with', 'preset_type', 'name', 'config'], array_keys($exported->getValue()));
        self::assertSame([1, 'dev'], [$exported->getValue()['version'], $exported->getValue()['made_with']]);
    }

    /** A remembered selection can name a hidden preset, so the bundle's name lookup lists it. */
    public function testPresetIdentitiesIncludeHiddenPresets(): void
    {
        $this->insertRow('filter', 'Mine', isSystem: 0, isHidden: 1);

        $identities = $this->repo->listPresetIdentities();

        self::assertFalse($identities->isFailure(), $identities->getMessage());
        self::assertSame(['Mine'], array_column($identities->getValue(), 'name'));
    }

    public function testAnImportedRowsHiddenFlagIsAppliedAndAMissingOneKeepsTheRowAsItWas(): void
    {
        $column = ['type' => 'column', 'name' => 'Mine', 'config' => [['key' => 'file.filename']]];

        self::assertSame(1, $this->repo->importUserPresets([$column])->getValue());
        self::assertSame(0, self::intAt($this->rowByName('column', 'Mine'), 'is_hidden'), 'A new preset is shown.');

        self::assertSame(1, $this->repo->importUserPresets([$column + ['hidden' => true]])->getValue());
        self::assertSame(1, self::intAt($this->rowByName('column', 'Mine'), 'is_hidden'));

        self::assertSame(1, $this->repo->importUserPresets([$column])->getValue());
        self::assertSame(1, self::intAt($this->rowByName('column', 'Mine'), 'is_hidden'), 'A row with no flag leaves it hidden.');

        self::assertSame(1, $this->repo->importUserPresets([$column + ['hidden' => false]])->getValue());
        self::assertSame(0, self::intAt($this->rowByName('column', 'Mine'), 'is_hidden'));
    }

    /** A rename preset has no toolbar menu, so a hand-edited bundle cannot hide one. */
    public function testAHiddenFlagOnATypeWithNoMenuIsIgnored(): void
    {
        $row = ['type' => 'rename', 'name' => 'Mine', 'config' => ['mode' => 'current_name', 'rules' => []], 'hidden' => true];

        self::assertSame(1, $this->repo->importUserPresets([$row])->getValue());
        self::assertSame(0, self::intAt($this->rowByName('rename', 'Mine'), 'is_hidden'));
    }

    /**
     * Duplicate gives a second copy the name of the first, so a file can hold two presets of one
     * name. Each row of a file goes to a preset of its own, and a second import of the same file
     * writes over those two and adds none.
     */
    public function testTwoPresetsOfOneNameInAFileStayTwoPresets(): void
    {
        $first = self::assertSucceeded($this->repo->saveColumnPreset('Mine', [['key' => 'file.filename']]));
        $copy = self::assertSucceeded($this->repo->duplicateColumnPreset(self::stringOf($first['saved_preset_id'] ?? '')));
        $again = self::assertSucceeded($this->repo->duplicateColumnPreset(self::stringOf($first['saved_preset_id'] ?? '')));
        self::assertSucceeded($this->repo->saveColumnPreset('Mine (Copy)', [['key' => 'file.file_size']], self::stringOf($again['saved_preset_id'] ?? '')));
        self::assertNotSame($copy['saved_preset_id'] ?? '', $again['saved_preset_id'] ?? '');

        $file = [];
        foreach (self::assertSucceeded($this->repo->exportUserPresets()) as $preset) {
            self::assertInstanceOf(UiPreset::class, $preset);
            $file[] = ['type' => $preset->type, 'name' => $preset->name, 'config' => $preset->config];
        }
        self::assertSame(['Mine', 'Mine (Copy)', 'Mine (Copy)'], array_column($file, 'name'));
        $this->db->exec("DELETE FROM ui_presets WHERE kind = 'column'");

        foreach (['a new installation', 'a second import'] as $run) {
            self::assertSame(3, $this->repo->importUserPresets($file)->getValue(), $run);
            self::assertSame(
                [['Mine', 'file.filename'], ['Mine (Copy)', 'file.file_size'], ['Mine (Copy)', 'file.filename']],
                $this->columnPresetsWithFirstKey(),
                $run,
            );
        }
    }

    /** @return list<array{string, string}> Each column preset's name and first column, sorted. */
    private function columnPresetsWithFirstKey(): array
    {
        $found = [];
        $rows = $this->db->query("SELECT name, config_json FROM ui_presets WHERE kind = 'column'");
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $first = $this->decodedConfig($row)[0] ?? null;
            $found[] = [self::stringAt($row, 'name'), self::stringOf(is_array($first) ? $first['key'] ?? '' : '')];
        }
        sort($found);

        return $found;
    }

    /** Settings, Media Table names the default preset, so the stored presets name none. */
    public function testThePresetStateNamesNoDefault(): void
    {
        $this->insertRow('column', 'Plain', isSystem: 0);
        $this->insertRow('filter', 'Chosen', isSystem: 0);

        foreach ([$this->repo->getColumnPresets(), $this->repo->getFilterPresets(), $this->repo->getStylePresets()] as $state) {
            self::assertSame(['presets'], array_keys(self::assertSucceeded($state)));
        }
        $presets = self::assertSucceeded($this->repo->getFilterPresets())['presets'] ?? null;
        self::assertIsArray($presets);
        foreach ($presets as $preset) {
            self::assertInstanceOf(UiPreset::class, $preset);
            self::assertArrayNotHasKey('is_default', $preset->jsonSerialize());
        }
    }

    // ---------------------------------------------------------------------
    // Write path
    // ---------------------------------------------------------------------

    public function testSavingWithoutAnIdInsertsAndSavingWithOneUpdatesInPlace(): void
    {
        $insert = $this->repo->saveColumnPreset('Mine', self::COLS_TWO);
        self::assertFalse($insert->isFailure(), $insert->getMessage());

        $userRow = $this->rowByName('column', 'Mine');
        self::assertSame(self::COLS_TWO_KEYS, $this->configKeys($userRow));

        $before = $this->countRows('column');
        $update = $this->repo->saveColumnPreset('Renamed', self::COLS_ONE, (string) self::intAt($userRow, 'id'));
        self::assertFalse($update->isFailure(), $update->getMessage());

        self::assertSame($before, $this->countRows('column'), 'An id must UPDATE, never INSERT a second row.');
        $updated = $this->rowById(self::intAt($userRow, 'id'));
        self::assertSame('Renamed', self::stringAt($updated, 'name'));
        self::assertSame(self::COLS_ONE_KEYS, $this->configKeys($updated));
    }

    /**
     * A column list that survives normalization as NOTHING is rejected, not silently
     * swapped for the default layout.
     *
     * normalizePresetColumns() drops every key it does not know, then used to treat
     * "nothing survived" as "the caller gave me nothing" and substitute the default layout.
     * so a preset saved entirely with typo'd keys became a *different* preset, with no
     * failure Result reaching the caller.
     *
     * The fallback still exists and is still right on the RENDER path, where a preset whose
     * keys were later renamed out of the catalog must still draw a table rather than a
     * zero-column one ({@see MediaTableContextResolver}). Only the write path opts out; see
     * MediaColumnReferenceCatalogTest for both halves of that switch.
     */
    public function testColumnKeysThatAllNormalizeToNothingAreRejected(): void
    {
        $result = $this->repo->saveColumnPreset('Typos', [['key' => 'title'], ['key' => 'not_a_column']]);

        self::assertTrue($result->isFailure(), 'Unknown keys must not silently save something else.');
        self::assertStringContainsString('no known columns', $result->getMessage());
        self::assertSame([], $this->rowByName('column', 'Typos'), 'Nothing was written.');
    }

    /** One good key among the junk is enough. Only the junk is dropped. */
    public function testUnknownColumnKeysAreDroppedWhenAtLeastOneIsKnown(): void
    {
        $this->save($this->repo->saveColumnPreset('Mixed', [['key' => 'not_a_column'], ['key' => 'file.filename']]));

        self::assertSame(['file.filename'], $this->configKeys($this->rowByName('column', 'Mixed')));
    }

    /**
     * A column preset with no column cannot draw a table, so a save of an empty list is refused
     * with the reason, as a filter with no rule is, and the preset it was meant to change keeps
     * its columns rather than taking the default layout.
     */
    public function testSavingAnEmptyColumnListIsRefusedAndKeepsThePreset(): void
    {
        $saved = self::assertSucceeded($this->repo->saveColumnPreset('Mine', self::COLS_TWO));
        $id = self::stringOf($saved['saved_preset_id'] ?? '');

        foreach (['an edit' => $id, 'a new preset' => null] as $case => $presetId) {
            $result = $this->repo->saveColumnPreset('Mine', [], $presetId);
            self::assertTrue($result->isInvalidArgumentFailure(), $case);
            self::assertSame('A column preset needs at least one column, so add a column before you save it.', $result->getMessage(), $case);
        }
        self::assertSame(array_column(self::COLS_TWO, 'key'), $this->configKeys($this->rowByName('column', 'Mine')));
        self::assertSame(1, (int) $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'column'"));
    }

    /**
     * A settings file whose column preset holds no list of columns, or an empty one, leaves that
     * preset out and says why, so the preset of the same name here keeps its columns.
     */
    public function testAnImportedColumnPresetWithNoColumnsIsLeftOutAndKeepsThePresetHere(): void
    {
        self::assertSucceeded($this->repo->saveColumnPreset('Mine', self::COLS_TWO));

        foreach (['not a list' => 'columns', 'an empty list' => []] as $case => $config) {
            $skipped = [];
            $refused = [];
            self::assertSame(0, $this->repo->importUserPresets([['type' => 'column', 'name' => 'Mine', 'config' => $config]], $skipped, $refused)->getValue(), $case);
            self::assertSame(['Column preset "Mine" was left out. The preset has no list of columns.'], $skipped, $case);
            self::assertSame(['column' => ['Mine']], $refused, $case);
        }
        self::assertSame(array_column(self::COLS_TWO, 'key'), $this->configKeys($this->rowByName('column', 'Mine')));
    }

    public function testAnEmptyPresetNameIsRejected(): void
    {
        $result = $this->repo->saveColumnPreset('   ', self::COLS_ONE);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('name is required', $result->getMessage());
    }

    /**
     * A save that writes nothing must SAY so.
     *
     * `UPDATE... WHERE id=:id AND type=:type` with an id belonging to another type matches
     * zero rows. SQLite counts a zero-row UPDATE as a successful write, so upsertPreset()
     * used to take the success branch and hand back a success Result whose saved_preset_id
     * pointed at a preset of a DIFFERENT type. The caller was told the save worked while
     * the user's edit was silently gone.
     *
     * upsertPreset() is shared by all three types, so this covers column/filter/style alike.
     *
     * The type scoping is what keeps this merely useless rather than destructive: without
     * `AND type=:type` this call would overwrite the filter preset instead of missing it.
     * That is why the filter row is asserted too. This test is the one that goes red if
     * that clause is ever dropped (the original mutation that exposed the whole defect).
     */
    public function testSavingWithAnIdOfAnotherTypeFailsInsteadOfLosingTheEdit(): void
    {
        $this->insertRow('filter', 'A filter', isSystem: 0);
        $filter = $this->rowByName('filter', 'A filter');
        $filterId = self::intAt($filter, 'id');

        $result = $this->repo->saveColumnPreset('Hijack', self::COLS_ONE, (string) $filterId);

        self::assertTrue($result->isFailure(), 'A zero-row UPDATE must not report success.');
        self::assertStringContainsString('no such column preset', $result->getMessage());
        self::assertSame([], $this->rowByName('column', 'Hijack'), 'No column preset was created.');
        self::assertSame(
            'A filter',
            self::stringAt($this->rowById($filterId), 'name'),
            'The other type must be untouched — this is what AND type=:type buys.',
        );
    }

    /** The same guard catches an id that simply does not exist. */
    public function testSavingWithAnIdThatDoesNotExistFails(): void
    {
        $result = $this->repo->saveColumnPreset('Ghost', self::COLS_ONE, '9999');

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->rowByName('column', 'Ghost'), 'A missing id must not resurrect as an INSERT.');
    }

    /** A real id still updates in place. The guard must not fire on the happy path. */
    public function testSavingWithAnIdOfTheRightTypeStillSucceeds(): void
    {
        $this->save($this->repo->saveColumnPreset('Mine', self::COLS_TWO));
        $id = self::intAt($this->rowByName('column', 'Mine'), 'id');

        $result = $this->repo->saveColumnPreset('Mine renamed', self::COLS_ONE, (string) $id);

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame('Mine renamed', self::stringAt($this->rowById($id), 'name'));
    }

    /**
     * SQLite counts a row as changed when an UPDATE matches it, even if every value is
     * identical. So re-saving a preset unchanged still reports one affected row and must
     * not trip the zero-row guard. This pins the assumption the guard rests on.
     */
    public function testResavingAPresetWithIdenticalValuesStillSucceeds(): void
    {
        $this->save($this->repo->saveColumnPreset('Same', self::COLS_ONE));
        $id = self::intAt($this->rowByName('column', 'Same'), 'id');

        $result = $this->repo->saveColumnPreset('Same', self::COLS_ONE, (string) $id);

        self::assertFalse($result->isFailure(), 'An idempotent re-save is still a matched row.');
    }

    public function testAnUnparseableIdIsTreatedAsAnInsertRatherThanAnError(): void
    {
        // parseNumericId() returns null for anything non-digit, and upsert reads null as
        // "no id given". So a junk id quietly creates a preset instead of failing.
        $this->save($this->repo->saveColumnPreset('Junk', self::COLS_ONE, 'not-a-number'));

        self::assertNotSame([], $this->rowByName('column', 'Junk'));
    }

    public function testDuplicatingCopiesTheConfigUnderANewIdAndLeavesTheOriginal(): void
    {
        $this->save($this->repo->saveColumnPreset('Original', self::COLS_TWO));
        $original = $this->rowByName('column', 'Original');

        $result = $this->repo->duplicateColumnPreset((string) self::intAt($original, 'id'));
        self::assertFalse($result->isFailure(), $result->getMessage());

        $names = $this->namesOf($this->repo->getColumnPresets()->getValue());
        self::assertContains('Original', $names, 'The source preset must survive.');

        $copies = array_values(array_filter($names, static fn(string $n): bool => $n !== 'Original' && $n !== 'Default'));
        self::assertCount(1, $copies);

        $copy = $this->rowByName('column', $copies[0]);
        self::assertSame(self::stringAt($original, 'config_json'), self::stringAt($copy, 'config_json'), 'The copy carries the same config.');
        self::assertNotSame(self::intAt($original, 'id'), self::intAt($copy, 'id'));
        self::assertSame(0, self::intAt($copy, 'is_system'), 'A copy is never a system preset.');
    }

    /**
     * The duplicate lookup is `WHERE id=:id AND type=:type`. Without the type half, a filter
     * preset's id handed to duplicateColumnPreset() would copy the filter's config into a new
     * *column* preset. Found by mutation: nothing failed when that clause was dropped.
     */
    public function testDuplicatingAnIdOfAnotherTypeIsRejected(): void
    {
        $this->insertRow('filter', 'A filter', isSystem: 0, configJson: '[{"id":"rule_x"}]');
        $filter = $this->rowByName('filter', 'A filter');

        $result = $this->repo->duplicateColumnPreset((string) self::intAt($filter, 'id'));

        self::assertTrue($result->isFailure(), 'A filter id is not a column preset.');
        self::assertSame(0, $this->countRows('column'), 'No column preset was conjured from it.');
        self::assertSame(1, $this->countRows('filter'), 'And the filter was not duplicated either.');
    }

    public function testDeletingRemovesThePresetAndReportsTheRemainingState(): void
    {
        $this->save($this->repo->saveColumnPreset('Keep', self::COLS_ONE));
        $this->save($this->repo->saveColumnPreset('Drop', self::COLS_TWO));
        $drop = $this->rowByName('column', 'Drop');

        $result = $this->repo->deleteColumnPreset((string) self::intAt($drop, 'id'));

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertNotContains('Drop', $this->namesOf($result->getValue()));
        self::assertSame([], $this->rowByName('column', 'Drop'));
    }

    /** The is_system guard still protects a type that ships a built-in ROW. */
    public function testASystemPresetOfATypeThatShipsOneCannotBeDeleted(): void
    {
        $this->repo->seedSystemPresetsIfMissing('rename');
        $system = $this->rowByName('rename', 'Scene cleanup');

        $result = $this->repo->deleteRenamePreset((string) self::intAt($system, 'id'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('system preset', $result->getMessage());
        self::assertSame(5, $this->countRows('rename'), 'Nothing was deleted.');
    }

    /**
     * A leftover is_system column/filter row is an ordinary preset now.
     *
     * Long-lived databases still carry the rows the retired seeding wrote, and users edited
     * them: on the production database the "system" filter preset is called *Opus* and
     * holds real rules. Column and filter no longer ship a built-in row at all, so keeping
     * the undeletable flag on those would strand a preset nobody can remove. While
     * deleting them in a migration would destroy the user's own work.
     */
    public function testALeftoverSystemColumnPresetIsDeletableBecauseColumnShipsNoBuiltIn(): void
    {
        $this->insertRow('column', 'Default', isSystem: 1);
        $leftover = $this->rowByName('column', 'Default');

        $result = $this->repo->deleteColumnPreset((string) self::intAt($leftover, 'id'));

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(0, $this->countRows('column'));
    }

    /**
     * Deleting the last one is allowed: the browser falls back to its built-in layout,
     * which is exactly where a fresh install starts. The old "at least one preset must
     * remain" rule only existed because a seeded row was assumed to be there.
     */
    public function testTheLastVisiblePresetCanBeDeleted(): void
    {
        $this->insertRow('column', 'Only one', isSystem: 0);
        $only = $this->rowByName('column', 'Only one');

        $result = $this->repo->deleteColumnPreset((string) self::intAt($only, 'id'));

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(0, $this->countRows('column'));
    }

    public function testDeletingAnUnknownOrInvalidIdFailsWithoutTouchingAnything(): void
    {
        $this->insertRow('column', 'A', isSystem: 0);
        $this->insertRow('column', 'B', isSystem: 0);

        self::assertTrue($this->repo->deleteColumnPreset('9999')->isFailure(), 'Unknown id.');
        self::assertTrue($this->repo->deleteColumnPreset('abc')->isFailure(), 'Non-numeric id.');
        self::assertTrue($this->repo->deleteColumnPreset('')->isFailure(), 'Empty id.');
        self::assertSame(2, $this->countRows('column'));
    }

    /** A preset id is scoped by type: you cannot delete a filter through the column API. */
    public function testAPresetOfAnotherTypeIsNotReachableById(): void
    {
        $this->insertRow('column', 'A', isSystem: 0);
        $this->insertRow('column', 'B', isSystem: 0);
        $this->insertRow('filter', 'Filter one', isSystem: 0);
        $filter = $this->rowByName('filter', 'Filter one');

        $result = $this->repo->deleteColumnPreset((string) self::intAt($filter, 'id'));

        self::assertTrue($result->isFailure());
        self::assertSame(1, $this->countRows('filter'), 'The filter preset is untouched.');
    }

    // ---------------------------------------------------------------------
    // Normalization
    // ---------------------------------------------------------------------

    public function testFilterRulesKeepACallerSuppliedIdAndAreStrippedToKnownKeys(): void
    {
        $this->save($this->repo->saveFilterPreset('F', [[
            'id'       => 'rule_fixed',
            'source'   => 'audio',
            'field'    => 'format',
            'operator' => 'eq',
            'values'   => ['Opus'],
            'bogus'    => 'dropped',
        ]]));

        $config = $this->storedFilterRules($this->rowByName('filter', 'F'));
        self::assertIsArray($config[0]);

        self::assertSame('rule_fixed', self::stringOf($config[0]['id']), 'A supplied id is preserved, not regenerated.');
        self::assertArrayNotHasKey('bogus', $config[0], 'Unknown keys are stripped.');
        self::assertSame(['Opus'], $config[0]['values']);
    }

    /** Entropy: an absent id is minted, so only its shape can be pinned. */
    public function testAFilterRuleWithoutAnIdGetsAGeneratedOne(): void
    {
        $this->save($this->repo->saveFilterPreset('F', [[
            'source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['Opus'],
        ]]));

        $config = $this->storedFilterRules($this->rowByName('filter', 'F'));
        self::assertIsArray($config[0]);

        self::assertStringStartsWith('rule_', self::stringOf($config[0]['id']));
        self::assertNotSame('rule_', self::stringOf($config[0]['id']));
    }

    public function testTwoGeneratedRuleIdsDoNotCollide(): void
    {
        $this->save($this->repo->saveFilterPreset('F', [
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['Opus']],
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['HEVC']],
        ]));

        $config = $this->storedFilterRules($this->rowByName('filter', 'F'));
        self::assertIsArray($config[0]);

        self::assertIsArray($config[1]);
        self::assertNotSame(self::stringOf($config[0]['id']), self::stringOf($config[1]['id']));
    }

    public function testFieldComparisonRoundTripsThroughSavedPreset(): void
    {
        $this->save($this->repo->saveFilterPreset('Compared', [[
            'source' => 'file',
            'field' => 'file_size',
            'operator' => 'percent_below_gte',
            'values' => [],
            'compare_to' => ['source' => 'general', 'field' => 'file_size'],
            'percent' => '50',
        ]]));

        $config = $this->storedFilterRules($this->rowByName('filter', 'Compared'));
        $rule = $config[0] ?? null;
        self::assertIsArray($rule);
        self::assertSame(['source' => 'general', 'field' => 'file_size'], $rule['compare_to']);
        self::assertSame('50', $rule['percent']);
        self::assertSame([], $rule['values']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function missingComparisonTargets(): iterable
    {
        foreach (['percent_above_gte', 'percent_below_gte', 'percent_difference_gt'] as $operator) {
            yield $operator . ' with percent' => [$operator, true];
            yield $operator . ' without percent' => [$operator, false];
        }
    }

    #[DataProvider('missingComparisonTargets')]
    public function testMissingComparisonTargetIsRejectedBeforeWriting(string $operator, bool $withPercent): void
    {
        $rule = ['source' => 'file', 'field' => 'file_size', 'operator' => $operator];
        if ($withPercent) {
            $rule['percent'] = '10';
        }
        $result = $this->repo->saveFilterPreset('Invalid comparison', [
            ['id' => 'literal', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['fixture.mkv']],
            $rule,
        ]);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Rule 2: Select a comparison field.', $result->getMessage());
        self::assertSame(0, $this->countRows('filter'));
    }

    public function testMissingComparisonTargetDoesNotOverwriteAnExistingPreset(): void
    {
        $literal = [
            'id' => 'literal', 'source' => 'file', 'field' => 'file_size', 'operator' => 'gte',
            'values' => ['10'], 'enabled' => false, 'connector' => 'or',
        ];
        $state = self::assertSucceeded($this->repo->saveFilterPreset('Literal', [$literal]));
        $presetId = $state['saved_preset_id'];
        self::assertIsString($presetId);
        $before = $this->rowByName('filter', 'Literal');
        self::assertSame([$literal], $this->storedFilterRules($before));

        $result = $this->repo->saveFilterPreset('Invalid replacement', [[
            'source' => 'file', 'field' => 'file_size', 'operator' => 'percent_above_gte', 'percent' => '10',
        ]], $presetId);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame($before, $this->rowByName('filter', 'Literal'));
        self::assertSame(1, $this->countRows('filter'));
    }

    public function testInvalidFieldComparisonIsRejectedInsteadOfSavedAsLiteral(): void
    {
        $result = $this->repo->saveFilterPreset('Invalid', [[
            'source' => 'file', 'field' => 'file_size', 'operator' => 'eq',
            'values' => ['10'], 'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ]]);

        self::assertTrue($result->isFailure());
        self::assertSame(0, $this->countRows('filter'));
    }

    // ---------------------------------------------------------------------
    // Export / import
    // ---------------------------------------------------------------------

    public function testExportingAnUnknownPresetFails(): void
    {
        $export = $this->repo->exportPreset('column', '9999');
        self::assertTrue($export->isFailure(), 'An unknown id must not export.');
    }

    // ---------------------------------------------------------------------
    // Rename presets (bulk-rename dialog)
    // ---------------------------------------------------------------------

    /**
     * The seeding trap: fetchPresetState() self-seeds a zero-row type
     * that DECLARES built-ins and retries once. So getRenamePresets() on a fresh DB only
     * works because systemRenamePresets() + the 'rename' match arm are wired. Deleting that
     * wiring turns this green test red. Which is the point. (Column and filter declare
     * none, so the same call there returns an empty list instead; see
     * {@see testGettingColumnPresetsOnAnEmptyTableReturnsAnEmptyStateWithoutSeeding}.)
     */
    public function testGettingRenamePresetsOnAnEmptyTableSelfSeedsTheSystemPreset(): void
    {
        self::assertSame(0, $this->countRows('rename'));

        $result = $this->repo->getRenamePresets();

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame(5, $this->countRows('rename'), 'fetchPresetState seeds and retries once.');

        $row = $this->firstRow('rename');
        self::assertSame('Scene cleanup', self::stringAt($row, 'name'));
        self::assertSame(1, self::intAt($row, 'is_system'));
    }

    public function testSeedingRenameUsesTheRenameDefaultsNotAnotherType(): void
    {
        $this->repo->seedSystemPresetsIfMissing('rename');

        $config = $this->decodedConfig($this->firstRow('rename'));
        self::assertArrayHasKey('rules', $config);
        self::assertIsArray($config['rules']);
        self::assertArrayHasKey('cleanup_problematic_chars', $config['rules']);
        self::assertSame('-', $config['rules']['cleanup_problematic_replacement'] ?? null);
    }

    public function testSavingARenamePresetWhitelistsRulesAndWrapsThemWithAVersion(): void
    {
        $this->save($this->repo->saveRenamePreset('Dots', [
            'find'           => '.',
            'replace_with'   => ' ',
            'case_transform' => 'title',
            'not_a_rule'     => 'dropped',
        ]));

        $config = $this->decodedConfig($this->rowByName('rename', 'Dots'));
        self::assertSame(1, $config['version'] ?? null, 'Stored as {version, rules}.');
        self::assertSame('current_name', $config['mode'] ?? null);
        self::assertIsArray($config['rules']);

        $rules = $config['rules'];
        self::assertSame('.', $rules['find'] ?? null);
        self::assertSame(' ', $rules['replace_with'] ?? null);
        self::assertSame('title', $rules['case_transform'] ?? null);
        self::assertArrayNotHasKey('not_a_rule', $rules, 'Unknown keys are dropped by RenameRules::fromArray.');
        // Whitelist is complete: a full rule set round-trips (every engine field present).
        self::assertArrayHasKey('ext_transform', $rules);
        self::assertArrayHasKey('match_mode', $rules);
        self::assertArrayHasKey('occurrence', $rules);
        self::assertArrayHasKey('number_separator', $rules);
        self::assertArrayHasKey('normalize_diacritics', $rules);
        self::assertArrayHasKey('replace_symbols', $rules);
        self::assertArrayHasKey('symbol_replacement', $rules);
    }

    public function testSavingATemplateRenamePresetStoresModeAndTemplate(): void
    {
        $this->save($this->repo->saveRenamePreset(
            'TRaSH copy',
            ['cleanup_collapse_spaces' => true],
            null,
            'template',
            '{Series Title}',
        ));

        $config = $this->decodedConfig($this->rowByName('rename', 'TRaSH copy'));
        self::assertSame('template', $config['mode'] ?? null);
        self::assertSame('{Series Title}', $config['template'] ?? null);
        $rules = $config['rules'] ?? null;
        self::assertIsArray($rules);
        self::assertTrue($rules['cleanup_collapse_spaces'] ?? false);
    }

    public function testSavingATemplatePresetWithoutATemplateFails(): void
    {
        $result = $this->repo->saveRenamePreset('Empty', [], null, 'template', '  ');
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('template string', $result->getMessage());
    }

    public function testGetRenamePresetByIdReturnsTheRow(): void
    {
        $this->save($this->repo->saveRenamePreset('TRaSH copy', [], null, 'template', '{Series Title}'));
        $id = self::intAt($this->rowByName('rename', 'TRaSH copy'), 'id');

        $result = $this->repo->getRenamePresetById($id);
        self::assertFalse($result->isFailure(), $result->getMessage());
        $preset = $result->getValue();
        self::assertInstanceOf(UiPreset::class, $preset);
        self::assertSame('TRaSH copy', $preset->name);
        self::assertSame('template', $preset->config['mode'] ?? null);
        self::assertSame('{Series Title}', $preset->config['template'] ?? null);
    }

    public function testARenamePresetWithoutEditsStoresNoEditsKey(): void
    {
        $this->save($this->repo->saveRenamePreset('Plain', ['find' => 'a'], null, 'current_name', ''));

        self::assertArrayNotHasKey('edits', $this->decodedConfig($this->rowByName('rename', 'Plain')));
        $preset = $this->repo->getRenamePresetById(self::intAt($this->rowByName('rename', 'Plain'), 'id'))->getValue();
        self::assertInstanceOf(UiPreset::class, $preset);
        self::assertArrayNotHasKey('edits', $preset->jsonSerialize());
    }

    public function testImportedRenamePresetsDropEveryEditsKey(): void
    {
        $valid = ['items' => [['anchor' => 'end', 'offset' => 2, 'remove' => 1, 'insert' => 'x']], 'include_extension' => false];
        $result = $this->repo->importUserPresets([
            ['type' => 'rename', 'name' => 'Imported', 'config' => ['mode' => 'current_name', 'rules' => [], 'edits' => $valid]],
            ['type' => 'rename', 'name' => 'Broken', 'config' => ['mode' => 'current_name', 'rules' => [], 'edits' => ['items' => [['anchor' => 'middle']]]]],
            ['type' => 'rename', 'name' => 'Not an object', 'config' => ['mode' => 'current_name', 'rules' => [], 'edits' => 'remove 15']],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3, $result->getValue());
        foreach (['Imported', 'Broken', 'Not an object'] as $name) {
            self::assertArrayNotHasKey('edits', $this->decodedConfig($this->rowByName('rename', $name)));
        }
    }

    public function testGetRenamePresetByIdRejectsUnknownAndZero(): void
    {
        self::assertTrue($this->repo->getRenamePresetById(9999)->isFailure());
        self::assertTrue($this->repo->getRenamePresetById(0)->isFailure());
    }

    /**
     * The stored payload IS the preset: whatever key is missing from it is a rename
     * setting the user configured and the engine will never see again. Every one of the
     * keys could be dropped individually with the suite green. The assertions above
     * check a handful of values and then only that the *keys exist*, which an
     * `'insert_text' > $r->insertText` typo satisfies just as well as the real thing.
     * Same shape as the narrowed-payload class this codebase has hit before.
     *
     * Every value below is deliberately NOT the field's default, so a key that silently
     * fell back cannot pass for the one that was saved.
     */
    public function testTheStoredRenameRulePayloadCarriesEveryEngineField(): void
    {
        $this->save($this->repo->saveRenamePreset('Everything', [
            'find'                            => 'Find me',
            'replace_with'                    => 'Replaced',
            'case_sensitive'                  => true,
            'match_mode'                      => 'regex',
            'occurrence'                      => 'last',
            'remove_position'                 => 3,
            'remove_count'                    => 4,
            'remove_from'                     => 'end',
            'prefix'                          => 'PRE-',
            'suffix'                          => '-SUF',
            'insert_text'                     => 'INS',
            'insert_pos'                      => 5,
            'insert_from'                     => 'end',
            'cleanup_problematic_chars'       => true,
            'cleanup_problematic_replacement' => '_',
            'cleanup_empty_brackets'          => true,
            'cleanup_collapse_spaces'         => true,
            'cleanup_trim'                    => true,
            'normalize_diacritics'            => true,
            'replace_symbols'                 => true,
            'symbol_replacement'              => '+',
            'case_transform'                  => 'title',
            'number_enabled'                  => true,
            'number_start'                    => 7,
            'number_increment'                => 2,
            'number_padding'                  => 3,
            'number_separator'                => ' - ',
            'number_placement'                => 'prefix',
            'number_pos'                      => 9,
            'number_pos_from'                 => 'end',
            'number_restart_per_folder'       => true,
            'number_order'                    => 'season_episode',
            'pad_numbers'                     => true,
            'pad_numbers_width'               => 3,
            'include_extension'               => true,
            'ext_transform'                   => 'replace',
            'ext_replace'                     => '.mp4',
        ]));

        self::assertSame([
            'find'                            => 'Find me',
            'replace_with'                    => 'Replaced',
            'case_sensitive'                  => true,
            'match_mode'                      => 'regex',
            'occurrence'                      => 'last',
            'remove_position'                 => 3,
            'remove_count'                    => 4,
            'remove_from'                     => 'end',
            'prefix'                          => 'PRE-',
            'suffix'                          => '-SUF',
            'insert_text'                     => 'INS',
            'insert_pos'                      => 5,
            'insert_from'                     => 'end',
            'cleanup_problematic_chars'       => true,
            'cleanup_problematic_replacement' => '_',
            'cleanup_empty_brackets'          => true,
            'cleanup_collapse_spaces'         => true,
            'cleanup_trim'                    => true,
            'normalize_diacritics'            => true,
            'replace_symbols'                 => true,
            'symbol_replacement'              => '+',
            'case_transform'                  => 'title',
            'number_enabled'                  => true,
            'number_start'                    => 7,
            'number_increment'                => 2,
            'number_padding'                  => 3,
            'number_separator'                => ' - ',
            'number_placement'                => 'prefix',
            'number_pos'                      => 9,
            'number_pos_from'                 => 'end',
            'number_restart_per_folder'       => true,
            'number_order'                    => 'season_episode',
            'pad_numbers'                     => true,
            'pad_numbers_width'               => 3,
            'include_extension'               => true,
            'ext_transform'                   => 'replace',
            'ext_replace'                     => '.mp4',
        ], $this->decodedConfig($this->rowByName('rename', 'Everything'))['rules']);
    }

    public function testSavingARenamePresetWithAnIdUpdatesInPlace(): void
    {
        $this->save($this->repo->saveRenamePreset('Mine', ['find' => 'a', 'replace_with' => 'b']));
        $id = self::intAt($this->rowByName('rename', 'Mine'), 'id');

        $before = $this->countRows('rename');
        $this->save($this->repo->saveRenamePreset('Renamed', ['find' => 'x', 'replace_with' => 'y'], (string) $id));

        self::assertSame($before, $this->countRows('rename'), 'An id must UPDATE, never INSERT.');
        self::assertSame('Renamed', self::stringAt($this->rowById($id), 'name'));
    }

    public function testSavingARenamePresetWithAnUnknownIdFails(): void
    {
        $result = $this->repo->saveRenamePreset('Ghost', ['find' => 'a'], '9999');

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->rowByName('rename', 'Ghost'), 'A missing id must not resurrect as an INSERT.');
    }

    public function testAnEmptyRenamePresetNameIsRejected(): void
    {
        $result = $this->repo->saveRenamePreset('  ', ['find' => 'a']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('name is required', $result->getMessage());
    }

    public function testTheSeededSystemRenamePresetCannotBeDeleted(): void
    {
        $this->repo->seedSystemPresetsIfMissing('rename');
        $this->save($this->repo->saveRenamePreset('Spare', ['find' => 'a']));
        $system = $this->rowByName('rename', 'Scene cleanup');

        $result = $this->repo->deleteRenamePreset((string) self::intAt($system, 'id'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('system preset', $result->getMessage());
        self::assertSame(6, $this->countRows('rename'), 'Nothing was deleted.');
    }

    public function testDeletingAUserRenamePresetRemovesIt(): void
    {
        $this->repo->seedSystemPresetsIfMissing('rename');
        $this->save($this->repo->saveRenamePreset('Drop', ['find' => 'a']));
        $drop = $this->rowByName('rename', 'Drop');

        $result = $this->repo->deleteRenamePreset((string) self::intAt($drop, 'id'));

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertSame([], $this->rowByName('rename', 'Drop'));
    }

    public function testTagWorkspaceBundlesStableFilterAndBrowserPresets(): void
    {
        $saved = $this->repo->saveTagWorkspace(
            'Anime Workspace',
            'anime',
            '12',
            ['7', '8', '7', 'bad'],
            'tree',
        );
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $workspaces = $this->repo->getTagWorkspaces();
        self::assertTrue($workspaces->isSuccess(), $workspaces->getMessage());
        self::assertCount(1, $workspaces->getValue());
        $workspace = $workspaces->getValue()[0];
        self::assertSame('tag_workspace', $workspace->type);
        self::assertSame('anime', $workspace->config['tag_key'] ?? null);
        self::assertSame('12', $workspace->config['column_preset_id'] ?? null);
        self::assertSame(['7', '8'], $workspace->config['style_preset_ids'] ?? null);
        self::assertSame('tree', $workspace->config['view'] ?? null);
        $filterRules = $workspace->config['filter_rules'] ?? null;
        self::assertIsArray($filterRules);
        $firstRule = $filterRules[0] ?? null;
        self::assertIsArray($firstRule);
        self::assertSame(['anime'], $firstRule['values'] ?? null);
    }

    /**
     * "All styles" is the `__all__` sentinel {@see \App\Web\Models\MediaQueryState}
     * already reads, not a preset id. So the digits-only filter dropped it and the
     * option could never be stored at all. It is exclusive: storing it beside two
     * ids would make the row describe a narrower set than it opens with.
     */
    public function testTagWorkspaceStoresTheAllStylesSentinelAndNothingBesideIt(): void
    {
        $saved = $this->repo->saveTagWorkspace('Everything', 'anime', null, ['__all__', '7'], 'folder');
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $workspace = $this->repo->getTagWorkspaces()->getValue()[0];
        self::assertSame(['__all__'], $workspace->config['style_preset_ids'] ?? null);
        self::assertSame('folder', $workspace->config['view'] ?? null);
    }

    public function testTagWorkspaceUpdatesInPlaceAndCanBeDeleted(): void
    {
        $created = $this->repo->saveTagWorkspace('First', 'anime', null, [], 'flat');
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $workspace = $this->repo->getTagWorkspaces()->getValue()[0];

        $updated = $this->repo->saveTagWorkspace(
            'Renamed',
            'anime',
            '4',
            ['9'],
            'folder',
            (string) $workspace->id,
        );
        self::assertTrue($updated->isSuccess(), $updated->getMessage());
        self::assertSame(1, $this->countRows('tag_workspace'));
        self::assertSame('Renamed', $this->repo->getTagWorkspaces()->getValue()[0]->name);
        // Folder is the browser's default first view. It was not in the whitelist,
        // so a workspace saved from it silently became Flat.
        self::assertSame('folder', $this->repo->getTagWorkspaces()->getValue()[0]->config['view'] ?? null);

        $deleted = $this->repo->deleteTagWorkspace((string) $workspace->id);
        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame([], $this->repo->getTagWorkspaces()->getValue());
    }

    public function testTitleTagOperatorsSurviveFilterAndStylePresetSanitizing(): void
    {
        $filter = $this->repo->saveFilterPreset('Tags', [[
            'id' => 'tag-filter',
            'source' => 'title',
            'field' => 'title_tags',
            'operator' => 'has_exactly',
            'values' => ['anime'],
            'enabled' => true,
        ]]);
        self::assertTrue($filter->isSuccess(), $filter->getMessage());
        $style = $this->repo->saveStylePreset('Tag style', [
            'version' => 1,
            'styles' => [[
                'id' => 'tag-style',
                'columns' => [['source' => 'title', 'field' => 'title_tags']],
                'operator' => 'is_tagged',
                'values' => [],
                'enabled' => true,
                'decoration' => [],
            ]],
        ]);
        self::assertTrue($style->isSuccess(), $style->getMessage());

        $filterConfig = $this->storedFilterRules($this->rowByName('filter', 'Tags'));
        $filterRule = $filterConfig[0] ?? null;
        self::assertIsArray($filterRule);
        self::assertSame('has_exactly', $filterRule['operator'] ?? null);
        $styleConfig = $this->decodedConfig($this->rowByName('style', 'Tag style'));
        $styles = $styleConfig['styles'] ?? null;
        self::assertIsArray($styles);
        $styleRule = $styles[0] ?? null;
        self::assertIsArray($styleRule);
        self::assertSame('is_tagged', $styleRule['operator'] ?? null);
    }

    /**
     * A style's display is stored with its own keys alone, and a style without one, as every
     * style before it was, stores none.
     */
    public function testAStylesDisplaySurvivesSanitizingAndAnEarlierStyleGainsNone(): void
    {
        $style = static fn(string $id, array $decoration): array => [
            'id' => $id, 'columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'is_not_null', 'values' => [], 'enabled' => true, 'decoration' => $decoration,
        ];
        $saved = $this->repo->saveStylePreset('Display style', ['version' => 2, 'styles' => [
            $style('bar', ['display' => ['as' => 'bar', 'from' => '0', 'to' => '20GB', 'color' => 'style-teal', 'junk' => 1]]),
            $style('earlier', ['textColor' => 'style-red']),
        ]]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $styles = $this->decodedConfig($this->rowByName('style', 'Display style'))['styles'] ?? null;
        self::assertIsArray($styles);
        $displays = array_map(static function (mixed $stored): mixed {
            self::assertIsArray($stored);
            self::assertIsArray($stored['decoration'] ?? null);

            return $stored['decoration']['display'] ?? null;
        }, $styles);
        self::assertSame([
            ['as' => 'bar', 'form' => 'beside', 'number' => true, 'from' => '0', 'to' => '20GB', 'color' => 'style-teal'],
            null,
        ], $displays);
    }

    /**
     * A filter or style rule keeps its track position through the save, which rebuilds the
     * rule from known keys. A position on a source without tracks is dropped.
     */
    public function testATrackPositionSurvivesFilterAndStylePresetSanitizing(): void
    {
        $rules = [
            ['id' => 'a', 'source' => 'audio', 'field' => 'language', 'operator' => 'eq', 'values' => ['en'], 'track' => 2],
            ['id' => 'b', 'source' => 'text', 'field' => 'format', 'operator' => 'eq', 'values' => ['ASS'], 'track' => 'last'],
            ['id' => 'c', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x'], 'track' => 2],
        ];
        self::assertTrue($this->repo->saveFilterPreset('Tracks', $rules)->isSuccess());
        self::assertTrue($this->repo->saveStylePreset('Track style', [
            'version' => 1,
            'styles' => array_map(self::styleOf(...), $rules),
        ])->isSuccess());

        $tracksOf = static fn(array $stored): array => array_map(
            static fn(mixed $rule): mixed => is_array($rule) ? ($rule['track'] ?? null) : 'not a rule',
            $stored,
        );
        self::assertSame([2, 'last', null], $tracksOf($this->storedFilterRules($this->rowByName('filter', 'Tracks'))));
        $styles = $this->decodedConfig($this->rowByName('style', 'Track style'))['styles'] ?? null;
        self::assertIsArray($styles);
        self::assertSame([2, 'last', null], $tracksOf($styles));
    }

    /**
     * A rule on a run's recorded value has no catalog entry, so the save checks its shape:
     * a field a run can record, and an operator a field of that name can offer.
     */
    public function testAResultRuleOfTheRightShapeSurvivesBothPresetKinds(): void
    {
        $rules = [
            ['id' => 'a', 'source' => 'task_result', 'field' => 'deviation_pct', 'operator' => 'gt', 'values' => ['50']],
            ['id' => 'b', 'source' => 'task_result', 'field' => 'match', 'operator' => 'eq', 'values' => ['match']],
        ];
        $unusable = [
            ['id' => 'c', 'source' => 'task_result', 'field' => 'match', 'operator' => 'gt', 'values' => ['1']],
            ['id' => 'd', 'source' => 'task_result', 'field' => 'Bad Key', 'operator' => 'eq', 'values' => ['x']],
            ['id' => 'e', 'source' => 'task_result', 'field' => "match\n", 'operator' => 'eq', 'values' => ['x']],
        ];
        foreach ($unusable as $rule) {
            self::assertTrue($this->repo->saveFilterPreset('Results', [$rule])->isInvalidArgumentFailure());
            self::assertTrue($this->repo->saveStylePreset('Result style', ['styles' => [self::styleOf($rule)]])->isInvalidArgumentFailure());
        }
        self::assertTrue($this->repo->saveFilterPreset('Results', $rules)->isSuccess());
        self::assertTrue($this->repo->saveStylePreset('Result style', [
            'version' => 1,
            'styles' => array_map(self::styleOf(...), $rules),
        ])->isSuccess());
        self::assertTrue($this->repo->saveFilterPreset('Compared', [[
            'id' => 'e', 'source' => 'task_result', 'field' => 'deviation_pct', 'operator' => 'eq', 'values' => [],
            'compare_to' => ['source' => 'file', 'field' => 'file_size'],
        ]])->isFailure(), 'A recorded value is no comparison operand.');

        $idsOf = static fn(array $stored): array => array_map(
            static fn(mixed $rule): mixed => is_array($rule) ? ($rule['id'] ?? null) : 'not a rule',
            $stored,
        );
        self::assertSame(['a', 'b'], $idsOf($this->storedFilterRules($this->rowByName('filter', 'Results'))));
        $styles = $this->decodedConfig($this->rowByName('style', 'Result style'))['styles'] ?? null;
        self::assertIsArray($styles);
        self::assertSame(['a', 'b'], $idsOf($styles));
    }

    /**
     * The rules the table cannot evaluate: a blank source, field, or operator, a field that is
     * not in the source's allowlist, and an operator that field does not offer.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unusableStyleRules(): array
    {
        $valid = [
            'id'       => 'r',
            'source'   => 'title',
            'field'    => 'title_tags',
            'operator' => 'is_tagged',
            'values'   => [],
            'enabled'  => true,
        ];

        return [
            'no source'        => [['source' => ''] + $valid],
            'no field'         => [['field' => ''] + $valid],
            'no operator'      => [['operator' => ''] + $valid],
            'unknown source'   => [['source' => 'not_a_source'] + $valid],
            'unknown field'    => [['field' => 'not_a_field'] + $valid],
            'unknown operator' => [['operator' => 'not_an_operator'] + $valid],
        ];
    }

    /** @param array<string, mixed> $rule */
    #[DataProvider('unusableStyleRules')]
    public function testAnUnusableRuleIsRefusedInBothPresetKinds(array $rule): void
    {
        self::assertTrue($this->repo->saveStylePreset('Style', ['version' => 1, 'styles' => [self::styleOf($rule)]])->isInvalidArgumentFailure());
        self::assertTrue($this->repo->saveFilterPreset('Filter', [$rule])->isInvalidArgumentFailure());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM ui_presets'));
    }

    /**
     * The decoration is what the row actually looks like on screen. Its four fields are
     * trimmed on the way in. A color with a stray space is not a color. And each trim
     * was unheld.
     */
    public function testStyleDecorationFieldsAreTrimmedOnTheWayIn(): void
    {
        $saved = $this->repo->saveStylePreset('Decorated', [
            'version' => 1,
            'styles'  => [[
                'id'         => 'deco',
                'columns'    => [['source' => 'title', 'field' => 'title_tags']],
                'operator'   => 'is_tagged',
                'values'     => [],
                'enabled'    => true,
                'decoration' => [
                    'icon'        => '  fa-star  ',
                    'iconColor'   => '  #ff0000  ',
                    'borderColor' => '  #00ff00  ',
                    'fillColor'   => '  style-yellow  ',
                    'fillSoft'    => true,
                    'textColor'   => '  #0000ff  ',
                    'iconOnly'    => true,
                ],
            ]],
        ]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        $styles = $this->decodedConfig($this->rowByName('style', 'Decorated'))['styles'];
        self::assertIsArray($styles);
        $first = $styles[0];
        self::assertIsArray($first);
        self::assertSame([
            'icon'        => 'fa-star',
            'iconColor'   => '#ff0000',
            'borderColor' => '#00ff00',
            'fillColor'   => 'style-yellow',
            'fillSoft'    => true,
            'textColor'   => '#0000ff',
            'iconOnly'    => true,
        ], $first['decoration']);
    }

    /** A style holds each of its columns once. */
    public function testAStyleHoldsAColumnOnce(): void
    {
        $audio = ['source' => 'audio', 'field' => 'language'];
        $text = ['source' => 'text', 'field' => 'language'];
        self::assertSucceeded($this->repo->saveStylePreset('Columns', ['styles' => [
            ['id' => 'kept', 'columns' => [$audio, $text, $audio], 'operator' => 'starts_with', 'values' => ['en']],
        ]]));

        $styles = $this->decodedConfig($this->rowByName('style', 'Columns'))['styles'];
        self::assertIsArray($styles);
        self::assertSame([[$audio, $text]], array_column($styles, 'columns'));
    }

    /** Only When rules are stored as a filter's are, and one that cannot be applied refuses the style. */
    public function testOnlyWhenRulesAreStoredAsFilterRules(): void
    {
        $rule = ['id' => 'a', 'source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => [1], 'track' => 'same', 'connector' => 'or', 'junk' => 1];
        $save = fn(array $when): Result => $this->repo->saveStylePreset('When', ['styles' => [[
            'id' => 's', 'columns' => [['source' => 'audio', 'field' => 'language']], 'operator' => 'is_not_null', 'values' => [], 'when' => $when,
        ]]]);
        self::assertTrue($save([$rule])->isSuccess());

        $styles = $this->decodedConfig($this->rowByName('style', 'When'))['styles'];
        self::assertIsArray($styles);
        self::assertSame([[[
            'id' => 'a', 'source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1'],
            'enabled' => true, 'connector' => 'or', 'track' => 'same',
        ]]], array_column($styles, 'when'));

        $refused = [
            'junk',
            ['field' => 'nope'] + $rule,
            ['source' => 'task_result', 'field' => 'match'] + $rule,
            ['source' => 'file', 'field' => 'file_size', 'values' => [], 'compare_to' => ['source' => 'sqlite_master', 'field' => 'sql']] + $rule,
        ];
        foreach ($refused as $unusable) {
            self::assertTrue($save([$rule, $unusable])->isInvalidArgumentFailure());
        }
    }

    /** A style on the title tags among other columns, and an Only When rule on them, hold a tag reference. */
    public function testATagIsFoundAndReplacedInAStyleAndItsOnlyWhenRules(): void
    {
        self::assertTrue($this->repo->saveStylePreset('Tagged', ['styles' => [
            ['id' => 'a', 'columns' => [['source' => 'title', 'field' => 'title_tags']], 'operator' => 'has_any', 'values' => ['source']],
            ['id' => 'b', 'columns' => [['source' => 'title', 'field' => 'title']], 'operator' => 'eq', 'values' => ['source'],
                'when' => [['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => ['source']]]],
        ]])->isSuccess());

        $count = $this->repo->countTitleTagReferences('source');
        self::assertTrue($count->isSuccess(), $count->getMessage());
        self::assertSame(1, $count->getValue());
        self::assertTrue($this->repo->replaceTitleTagReferences('source', 'target')->isSuccess());

        $styles = $this->decodedConfig($this->rowByName('style', 'Tagged'))['styles'];
        self::assertIsArray($styles);
        self::assertSame([['target'], ['source']], array_column($styles, 'values'));
        self::assertIsArray($styles[1]);
        self::assertIsArray($styles[1]['when']);
        self::assertSame([['target']], array_column($styles[1]['when'], 'values'));
    }

    /**
     * The style whose one column a filter rule names.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function styleOf(array $rule): array
    {
        return ['columns' => [['source' => $rule['source'] ?? null, 'field' => $rule['field'] ?? null]], 'decoration' => []]
            + array_diff_key($rule, ['source' => 0, 'field' => 0]);
    }

    public function testTitleTagReferenceReplacementIsScopedAndDeduplicatesValues(): void
    {
        $filter = $this->repo->saveFilterPreset('Tags', [[
            'id' => 'tag-filter',
            'source' => 'title',
            'field' => 'title_tags',
            'operator' => 'has_all',
            'values' => ['source', 'target'],
            'enabled' => true,
        ], [
            'id' => 'ordinary-filter',
            'source' => 'title',
            'field' => 'title',
            'operator' => 'eq',
            'values' => ['source'],
            'enabled' => true,
        ]]);
        self::assertTrue($filter->isSuccess(), $filter->getMessage());
        $workspace = $this->repo->saveTagWorkspace('Source', 'source', null, [], 'flat');
        self::assertTrue($workspace->isSuccess(), $workspace->getMessage());

        $count = $this->repo->countTitleTagReferences('source');
        self::assertTrue($count->isSuccess(), $count->getMessage());
        self::assertSame(2, $count->getValue());
        $replaced = $this->repo->replaceTitleTagReferences('source', 'target');
        self::assertTrue($replaced->isSuccess(), $replaced->getMessage());
        self::assertSame(2, $replaced->getValue());

        $rules = $this->storedFilterRules($this->rowByName('filter', 'Tags'));
        $tagRule = $rules[0] ?? null;
        self::assertIsArray($tagRule);
        self::assertSame(['target'], $tagRule['values'] ?? null);
        $ordinaryRule = $rules[1] ?? null;
        self::assertIsArray($ordinaryRule);
        self::assertSame(['source'], $ordinaryRule['values'] ?? null);
        $savedWorkspace = $this->repo->getTagWorkspaces();
        self::assertTrue($savedWorkspace->isSuccess(), $savedWorkspace->getMessage());
        $workspacePreset = $savedWorkspace->getValue()[0] ?? null;
        self::assertInstanceOf(UiPreset::class, $workspacePreset);
        self::assertSame('target', $workspacePreset->config['tag_key'] ?? null);
        $workspaceRules = $workspacePreset->config['filter_rules'] ?? null;
        self::assertIsArray($workspaceRules);
        $workspaceRule = $workspaceRules[0] ?? null;
        self::assertIsArray($workspaceRule);
        self::assertSame(['target'], $workspaceRule['values'] ?? null);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Assert a write succeeded, then drop the Result.
     *
     * Every repository method returns one, and the codebase's own PHPStan rule forbids
     * discarding it. Rightly, for a fixture too: setup that silently failed would leave an
     * empty table and turn every later assertion into nonsense. This asserts rather than
     * ignores.
     *
     * @param Result<array<mixed>> $result
     */
    private function save(Result $result): void
    {
        self::assertFalse($result->isFailure(), 'Fixture setup failed: ' . $result->getMessage());
    }

    /**
     * The saved column keys, in order. Asserting keys rather than the raw config_json keeps
     * these tests about the repository: normalizePresetColumns() decorates every key with
     * label/format/width/pinned/wrap/enabled, and that catalog's shape is its own concern.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function configKeys(array $row): array
    {
        $keys = [];
        foreach ($this->decodedConfig($row) as $col) {
            self::assertIsArray($col);
            self::assertArrayHasKey('key', $col);
            $keys[] = self::stringOf($col['key']);
        }

        return $keys;
    }

    /**
     * A filter preset row's rules, read from the stored `{rules, additional_files}` object.
     *
     * @param array<string, mixed> $row
     * @return array<int|string, mixed>
     */
    private function storedFilterRules(array $row): array
    {
        $config = $this->decodedConfig($row);
        self::assertSame(['rules', 'additional_files'], array_keys($config), 'A filter preset stores its rules and its default Also Show mode.');
        self::assertIsArray($config['rules']);

        return $config['rules'];
    }

    /**
     * The row's config_json, decoded.
     *
     * @param array<string, mixed> $row
     * @return array<int|string, mixed>
     */
    private function decodedConfig(array $row): array
    {
        $decoded = json_decode(self::stringAt($row, 'config_json'), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    // ---------------------------------------------------------------------
    // Track title formats (Edit Tracks)
    // ---------------------------------------------------------------------

    public function testTrackTitleFormatsListIsEmptyWithoutSeedingOrError(): void
    {
        // Unlike the seeded preset types, an empty title-format list is a success.
        // there are no system defaults to seed and no retry-forever guard to trip.
        $result = $this->repo->getTrackTitleFormats();
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testSaveTrackTitleFormatInsertsAndReturnsTheList(): void
    {
        $saved = $this->repo->saveTrackTitleFormat('My Format', '{language_name} ({properties})');
        self::assertTrue($saved->isSuccess());
        $value = $saved->getValue();
        self::assertNotSame('', $value['saved_preset_id']);
        self::assertSame([
            ['id' => $value['saved_preset_id'], 'name' => 'My Format', 'template' => '{language_name} ({properties})'],
        ], $value['formats']);

        // Persisted with the {version, template} config shape.
        $row = $this->rowByName(UiPresetRepository::TYPE_TRACK_TITLE_FORMAT, 'My Format');
        $config = json_decode(self::stringAt($row, 'config_json'), true);
        self::assertSame(['version' => 1, 'template' => '{language_name} ({properties})'], $config);
        self::assertSame(0, self::intAt($row, 'is_system'));
    }

    public function testSaveTrackTitleFormatUpdatesAnExistingRow(): void
    {
        $id = $this->repo->saveTrackTitleFormat('Name', '{codec}')->getValue()['saved_preset_id'];
        $updated = $this->repo->saveTrackTitleFormat('Renamed', '{codec_full} {channels}', $id);
        self::assertTrue($updated->isSuccess());
        self::assertSame([
            ['id' => $id, 'name' => 'Renamed', 'template' => '{codec_full} {channels}'],
        ], $updated->getValue()['formats']);
        self::assertSame(1, $this->countRows(UiPresetRepository::TYPE_TRACK_TITLE_FORMAT));
    }

    public function testSaveTrackTitleFormatRejectsBlankNameOrTemplate(): void
    {
        self::assertTrue($this->repo->saveTrackTitleFormat('  ', '{codec}')->isFailure());
        self::assertTrue($this->repo->saveTrackTitleFormat('Name', '   ')->isFailure());
        self::assertSame(0, $this->countRows(UiPresetRepository::TYPE_TRACK_TITLE_FORMAT));
    }

    public function testUpdatingAnUnknownTitleFormatIdFails(): void
    {
        $result = $this->repo->saveTrackTitleFormat('Name', '{codec}', '9999');
        self::assertTrue($result->isFailure());
    }

    public function testDeleteTrackTitleFormatRemovesTheRowAndReturnsTheList(): void
    {
        $a = $this->repo->saveTrackTitleFormat('A', '{codec}')->getValue()['saved_preset_id'];
        $b = $this->repo->saveTrackTitleFormat('B', '{language_name}')->getValue()['saved_preset_id'];

        $deleted = $this->repo->deleteTrackTitleFormat($a);
        self::assertTrue($deleted->isSuccess());
        self::assertSame([
            ['id' => $b, 'name' => 'B', 'template' => '{language_name}'],
        ], $deleted->getValue()['formats']);
        self::assertSame(1, $this->countRows(UiPresetRepository::TYPE_TRACK_TITLE_FORMAT));
    }

    /**
     * Narrowing accessors. SQLite3::fetchArray() yields `mixed` values, so every read below
     * would otherwise be a phpstan `Cannot cast mixed to …`. These assert the narrowing in
     * the test rather than widening the production types to suit it.
     *
     * @param array<string, mixed> $row
     */
    private static function stringAt(array $row, string $key): string
    {
        self::assertArrayHasKey($key, $row);

        return self::stringOf($row[$key]);
    }

    /** @param array<string, mixed> $row */
    private static function intAt(array $row, string $key): int
    {
        self::assertArrayHasKey($key, $row);
        $value = $row[$key];
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), $key . ' is not an int');

        return (int) $value;
    }

    private static function stringOf(mixed $value): string
    {
        self::assertTrue(is_string($value) || is_int($value) || is_float($value), 'not stringable');

        /** @var string|int|float $value */
        return (string) $value;
    }

    /** @phpstan-impure */
    private function countRows(string $type): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) AS c FROM ui_presets WHERE kind = :t');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':t', $type, SQLITE3_TEXT);
        $res = $stmt->execute();
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return self::intAt($row, 'c');
    }

    /** @return array<string, mixed> */
    private function firstRow(string $type): array
    {
        $stmt = $this->db->prepare('SELECT * FROM ui_presets WHERE kind = :t ORDER BY id ASC LIMIT 1');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':t', $type, SQLITE3_TEXT);
        $res = $stmt->execute();
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);

        return $row === false ? [] : $row;
    }

    /** @return array<string, mixed> */
    private function rowByName(string $type, string $name): array
    {
        $stmt = $this->db->prepare('SELECT * FROM ui_presets WHERE kind = :t AND name = :n LIMIT 1');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':t', $type, SQLITE3_TEXT);
        $stmt->bindValue(':n', $name, SQLITE3_TEXT);
        $res = $stmt->execute();
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);

        return $row === false ? [] : $row;
    }

    /** @return array<string, mixed> */
    private function rowById(int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM ui_presets WHERE id = :i');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':i', $id, SQLITE3_INTEGER);
        $res = $stmt->execute();
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);

        return $row === false ? [] : $row;
    }

    private function insertRow(
        string $type,
        string $name,
        int $isSystem,
        int $isHidden = 0,
        string $configJson = '[]',
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO ui_presets (kind, name, is_system, is_hidden, config_json, created_at, updated_at)
             VALUES (:t, :n, :s, :h, :c, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':t', $type, SQLITE3_TEXT);
        $stmt->bindValue(':n', $name, SQLITE3_TEXT);
        $stmt->bindValue(':s', $isSystem, SQLITE3_INTEGER);
        $stmt->bindValue(':h', $isHidden, SQLITE3_INTEGER);
        $stmt->bindValue(':c', $configJson, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    /**
     * @param mixed $state
     * @return list<mixed>
     */
    private function presetsOf(mixed $state): array
    {
        self::assertIsArray($state);
        self::assertArrayHasKey('presets', $state);
        self::assertIsArray($state['presets']);

        return array_values($state['presets']);
    }

    /**
     * @param mixed $state
     * @return list<string>
     */
    private function namesOf(mixed $state): array
    {
        $names = [];
        foreach ($this->presetsOf($state) as $preset) {
            self::assertInstanceOf(UiPreset::class, $preset);
            $names[] = $preset->name;
        }

        return $names;
    }
}
