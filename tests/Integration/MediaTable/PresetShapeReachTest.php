<?php

declare(strict_types=1);

namespace Tests\Integration\MediaTable;

use App\Config\Config;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\PresetShapeMigration;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Http\Request;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\MediaTablePresetService;
use PHPUnit\Framework\TestCase;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\StrictLogger;
use Tests\Support\AssertsResults;
use Tests\Support\Presets\MadeUpColumnShape;

/**
 * One made-up change of a preset's shape reaches the migration, the builder's Import, and the
 * preset website, and all three answer the same columns.
 */
final class PresetShapeReachTest extends TestCase
{
    use AssertsResults;

    private const string ROOT = __DIR__ . '/../../..';

    private const array OLD = [['made_up' => 'file.filename', 'label' => 'Name'], ['made_up' => 'title.title', 'label' => 'Title']];

    private SqliteConnection $db;

    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
        (new CurrentSchema($main, $this->ddl))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheMigrationConvertsEverySavedPresetOfTheKind(): void
    {
        $this->insert(50, 'column', (string) json_encode(self::OLD));
        $this->insert(51, 'column', '[ {"key": "file.filename"} ]');
        $this->insert(52, 'filter', '[ {"made_up": "file.filename"} ]');
        $this->insert(53, 'column', 'not json');
        $this->insert(54, 'column', "[{\"made_up\": \"Ã\"}]");

        foreach ([1, 2] as $run) {
            $logger = self::createStub(LoggerInterface::class);
            self::assertSucceeded(PresetShapeMigration::apply(new MadeUpColumnShape(), $this->db, $this->ddl, $logger));
            self::assertSame(['file.filename', 'title.title'], array_column((array) json_decode($this->config(50), true), 'key'), 'run ' . $run);
            self::assertSame('[ {"key": "file.filename"} ]', $this->config(51));
            self::assertSame('[ {"made_up": "file.filename"} ]', $this->config(52));
            self::assertSame('not json', $this->config(53));
        }
    }

    public function testAMigrationThatCannotWriteChangesNothing(): void
    {
        $this->insert(50, 'column', (string) json_encode(self::OLD));
        $this->insert(51, 'column', (string) json_encode(self::OLD));
        self::assertTrue($this->db->exec("CREATE TRIGGER refuse BEFORE UPDATE ON ui_presets WHEN NEW.id = 51 BEGIN SELECT RAISE(ABORT, 'refused'); END"));

        $applied = @PresetShapeMigration::apply(new MadeUpColumnShape(), $this->db, $this->ddl, self::createStub(LoggerInterface::class));

        self::assertTrue($applied->isFailure());
        self::assertStringContainsString('refused', $applied->getMessage());
        self::assertSame(json_encode(self::OLD), $this->config(50));
        self::assertTrue($this->db->exec('BEGIN IMMEDIATE'), 'The failed migration left its transaction open.');
        self::assertTrue($this->db->exec('ROLLBACK'));
    }

    public function testTheBuildersImportConvertsAnOldFile(): void
    {
        $check = fn(string $json): mixed => self::assertSucceeded($this->service()->checkImportedPreset(new Request('POST', '/', body: ['type' => 'column', 'file' => $json])));

        foreach ([self::file(1), self::file(null)] as $old) {
            $checked = $check($old);
            self::assertIsArray($checked);
            self::assertSame(['file.filename', 'title.title'], array_column((array) ($checked['config'] ?? []), 'key'));
            self::assertSame([], $checked['notes']);
        }
        // A file of the present version is read as it is.
        $present = $this->service()->checkImportedPreset(new Request('POST', '/', body: ['type' => 'column', 'file' => self::file(2)]));
        self::assertTrue($present->isInvalidArgumentFailure());
        self::assertStringStartsWith('No column of this preset can be used.', $present->getMessage());
        $later = $this->service()->checkImportedPreset(new Request('POST', '/', body: ['type' => 'column', 'file' => self::file(3)]));
        self::assertTrue($later->isInvalidArgumentFailure());
        self::assertSame('The preset is in format 3, and this version reads up to format 2.', $later->getMessage());
    }

    public function testThePresetWebsiteConvertsAnOldFileAndSaysTheSameWords(): void
    {
        $site = CatalogBuilderFactory::create(self::ROOT . '/presets', self::ROOT, new StrictLogger(), 1_800_000_000, new PresetShapes([new MadeUpColumnShape()]));

        $read = self::assertSucceeded($site->read(self::file(1)));
        self::assertSame(['column', 'Old columns', []], [$read->kind, $read->name, $read->notes]);
        self::assertSame(['file.filename', 'title.title'], array_column($read->config, 'key'));
        self::assertSame(['file.filename', 'title.title'], array_column(self::assertSucceeded($site->preview()->table($read->config))->columns, 'key'));
        foreach ([self::file(2), self::file(3), '{', '[]', '{"preset_type":"tracks","config":{}}'] as $refused) {
            self::assertSame(
                $this->service()->checkImportedPreset(new Request('POST', '/', body: ['type' => str_contains($refused, 'column') ? 'column' : '', 'file' => $refused]))->getMessage(),
                $site->read($refused)->getMessage(),
                $refused,
            );
        }
    }

    private static function file(?int $version): string
    {
        return json_encode(array_filter(['version' => $version, 'preset_type' => 'column', 'name' => 'Old columns', 'config' => self::OLD], static fn(mixed $part): bool => $part !== null), JSON_THROW_ON_ERROR);
    }

    private function service(): MediaTablePresetService
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $repository = self::createStub(UiPresetRepository::class);

        return new MediaTablePresetService(
            $repository,
            new StylePresetRepository($repository, self::createStub(VersionedCache::class), $handler),
            new PresetTemplateRepository(self::createStub(Config::class), $logger),
            new PresetFileReader(new PresetShapes([new MadeUpColumnShape()]), null),
            \Tests\Support\References\ReferenceDirectories::holding([]),
            new FilterValueChoicesReader(new ShippedExtensionGroups(), self::createConfiguredStub(LibraryRepository::class, ['listLibraries' => Result::successWithArray([['id' => 3, 'name' => 'Movies']]), 'listLibrariesWithPaths' => Result::successWithArray([['id' => 3, 'name' => 'Movies', 'paths' => [['id' => 7, 'path' => '/media/Movies']]]])]), $handler),
            self::createStub(\App\Web\Services\PresetSources::class),
            new \App\Web\Services\TemplateCopyFollow($repository, new PresetTemplateRepository(self::createStub(Config::class), $logger), $handler),
            $handler,
            $logger,
            \Tests\Support\Config\FixedLibraryRegistry::withMusic(),
        );
    }

    private function insert(int $id, string $kind, string $config): void
    {
        $statement = $this->db->prepare('INSERT INTO ui_presets (id, kind, name, config_json) VALUES (:id, :kind, :name, :config)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':name', 'Preset ' . $id, SQLITE3_TEXT);
        $statement->bindValue(':config', $config, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    private function config(int $id): string
    {
        $config = $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . $id);
        self::assertIsString($config);

        return $config;
    }
}
