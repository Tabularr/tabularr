<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Executes preset boundaries against the current schema in memory. */
final class UiPresetRepositoryMemoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private UiPresetRepository $repo;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repo = new UiPresetRepository($main, $logger, new ResultHandler($logger), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Returns one saved configuration after its public save boundary.
     * @return array<int|string, mixed>
     */
    private function savedConfig(string $name): array
    {
        $statement = $this->db->prepare('SELECT config_json FROM ui_presets WHERE name = :name');
        self::assertNotFalse($statement);
        self::assertTrue($statement->bindValue(':name', $name, SQLITE3_TEXT));
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertNotFalse($row);
        $config = RowCast::jsonToMap($row['config_json'], $jsonProblem);
        $result->finalize();
        $statement->close();
        return $config;
    }

    public function testAStyleImportContinuesPastJunkAndKeepsDecorationAndValueTypes(): void
    {
        $skipped = [];
        self::assertSame(1, self::assertSucceeded($this->repo->importUserPresets([['type' => 'style', 'name' => ' Étoile ', 'config' => ['version' => '7', 'styles' => [
            null, [], ['columns' => [['source' => 'unknown', 'field' => 'filename']], 'operator' => 'eq'],
            ['columns' => [['source' => 'file', 'field' => 'unknown']], 'operator' => 'eq'],
            ['columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'unknown'],
            ['id' => 42, 'enabled' => 0, 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'eq',
                'values' => [3 => 12, 8 => 'été/a'], 'decoration' => ['icon' => ' fa-star ', 'iconColor' => ' red ',
                    'borderColor' => ' blue ', 'fillColor' => ' green ', 'textColor' => ' black ', 'iconOnly' => true]],
            ['id' => 'empty', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_null',
                'decoration' => ['icon' => ' ', 'fillColor' => ' ', 'fillSoft' => true, 'iconOnly' => true]],
            ['id' => 'valueless', 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'eq',
                'decoration' => ['icon' => 'fa-star']],
            ['id' => 'part', 'columns' => [['source' => 'file', 'field' => 'filename'], ['source' => 'file', 'field' => 'file_size']], 'operator' => 'neq',
                'values' => ['garbage'], 'decoration' => ['icon' => 'fa-star']],
        ]]]], $skipped)));
        self::assertCount(1, $skipped);
        self::assertStringStartsWith('Style preset "Étoile" was changed. Style 1 is not a style. The style was left out. Style 3: “unknown.filename” is not', $skipped[0]);
        self::assertStringEndsWith(
            'Style 8 has no value. The style was left out. Style 9: “file.file_size” cannot read its value, because “garbage” is not a size. The column was left out.',
            $skipped[0],
        );
        self::assertSame(['version' => 2, 'styles' => [
            ['id' => '42', 'enabled' => false, 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'eq',
                'values' => ['12', 'été/a'], 'when' => [], 'decoration' => ['icon' => 'fa-star', 'iconColor' => 'red',
                    'borderColor' => 'blue', 'fillColor' => 'green', 'fillSoft' => false, 'textColor' => 'black', 'iconOnly' => true]],
            ['id' => 'empty', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'is_null',
                'values' => [], 'when' => [], 'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => '',
                    'fillColor' => '', 'fillSoft' => false, 'textColor' => '', 'iconOnly' => false]],
            ['id' => 'part', 'enabled' => true, 'columns' => [['source' => 'file', 'field' => 'filename']], 'operator' => 'neq',
                'values' => ['garbage'], 'when' => [], 'decoration' => ['icon' => 'fa-star', 'iconColor' => '', 'borderColor' => '',
                    'fillColor' => '', 'fillSoft' => false, 'textColor' => '', 'iconOnly' => false]],
        ]], $this->savedConfig('Étoile'));
        self::assertSucceeded($this->repo->saveStylePreset('Default version', ['styles' => []]));
        self::assertSame(['version' => 2, 'styles' => []], $this->savedConfig('Default version'));
    }

    public function testWorkspacePayloadRejectsZeroColumnIdsAndKeepsItsEnabledFilter(): void
    {
        foreach (['0', 'bad', '-1'] as $columnId) {
            self::assertSucceeded($this->repo->saveTagWorkspace($columnId, 'tag', $columnId, [' 7 ', '0', '7', '8'], 'folder'));
            self::assertSame(['version' => 1, 'tag_key' => 'tag', 'filter_rules' => [[
                'source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => ['tag'],
                'connector' => 'and', 'enabled' => true,
            ]], 'column_preset_id' => '', 'style_preset_ids' => ['7', '8'], 'view' => 'folder'], $this->savedConfig($columnId));
        }
    }

    public function testInvalidComparisonAfterJunkRefusesTheEntireSave(): void
    {
        $result = $this->repo->saveFilterPreset('Rejected', [[], ['source' => 'file', 'field' => 'file_size',
            'operator' => 'percent_above_gte', 'percent' => '10']]);
        self::assertTrue($result->isFailure());
        self::assertSame('invalid_argument_failure', $result->getSubtype()?->value);
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE name = 'Rejected'"));
    }

    public function testPresetIdsTrimWhitespaceAndRejectZeroAndNondigits(): void
    {
        self::assertSucceeded($this->repo->saveColumnPreset('Column', [['key' => 'file.filename']]));
        $id = RowCast::int($this->db->querySingle("SELECT id FROM ui_presets WHERE name = 'Column'"));
        self::assertSucceeded($this->repo->saveColumnPreset('Updated', [['key' => 'file.file_size']], ' ' . $id . ' '));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'column'"));
        foreach (['0', '-1', 'bad', ''] as $invalid) {
            self::assertTrue($this->repo->deleteColumnPreset($invalid)->isFailure());
        }
        self::assertSucceeded($this->repo->deleteColumnPreset(' ' . $id . ' '));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM ui_presets WHERE kind = 'column'"));
    }

    public function testRecursiveTagReferencesIgnoreUnrelatedSourcesAndDeduplicateReplacements(): void
    {
        $config = ['tag_key' => 'old', 'nested' => [null,
            ['source' => 'file', 'field' => 'title_tags', 'values' => ['other']],
            ['source' => 'title', 'field' => 'title', 'values' => ['other']],
            ['source' => 'title', 'field' => 'title_tags', 'values' => [3 => 'old', 8 => 'new', 9 => 'old', 10 => 99, 11 => '']],
        ]];
        $statement = $this->db->prepare("INSERT INTO ui_presets (kind, name, config_json, created_at, updated_at) VALUES ('filter', 'Nested', :config, '2026-01-01', '2026-01-01')");
        self::assertNotFalse($statement);
        self::assertTrue($statement->bindValue(':config', json_encode($config, JSON_THROW_ON_ERROR), SQLITE3_TEXT));
        self::assertNotFalse($statement->execute());
        $statement->close();
        self::assertSame(1, self::assertSucceeded($this->repo->countTitleTagReferences('old')));
        self::assertSame(0, self::assertSucceeded($this->repo->countTitleTagReferences('other')));
        self::assertSame(0, self::assertSucceeded($this->repo->countTitleTagReferences('99')));
        self::assertSame([['kind' => 'filter', 'name' => 'Nested']], self::assertSucceeded($this->repo->presetsMatchingTitleTag('old')));
        self::assertSame(1, self::assertSucceeded($this->repo->replaceTitleTagReferences('old', 'new')));
        $expected = $config;
        $expected['tag_key'] = 'new';
        $expected['nested'][3]['values'] = ['new', 99, ''];
        self::assertSame($expected, $this->savedConfig('Nested'));
        self::assertSame(0, self::assertSucceeded($this->repo->countTitleTagReferences('old')));
        self::assertSame(0, self::assertSucceeded($this->repo->replaceTitleTagReferences('old', 'new')));
    }
}
