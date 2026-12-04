<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\TaskPresetRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class TaskPresetRepositoryMutationTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TaskPresetRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($this->db->exec('DELETE FROM task_presets'));
        $this->repository = new TaskPresetRepository($main, new SqliteRunnerFactory(), $logger, resultHandler: new \App\Core\Utils\ResultHandler($logger), taskRegistry: new \App\Tasks\Execution\TaskRegistry());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testUpdateAndImportPreserveUnicodeAndUnescapedPathsInStorage(): void
    {
        $id = self::assertSucceeded($this->repository->createPreset('Nightly', 'scan'));
        $options = ['source' => '/media/é', 'name' => '日本語'];
        self::assertSucceeded($this->repository->updatePreset($id, [
            'preset_name' => 'Nightly', 'task_key' => 'scan', 'description' => '  Trimmed  ', 'options' => $options,
        ]));
        $preset = self::assertSucceeded($this->repository->getById($id));
        self::assertSame('Trimmed', $preset->description);
        self::assertSame('{"source":"/media/é","name":"日本語"}', $this->db->querySingle('SELECT options_json FROM task_presets'));
        self::assertSame(2, self::assertSucceeded($this->repository->importPresets([
            ['preset_name' => 'nightly', 'task_key' => 'scan', 'description' => 'Updated', 'options' => $options, 'config' => ['wrong' => true]],
            ['preset_name' => 'Second', 'task_key' => 'scan', 'options' => $options],
        ])));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
        self::assertSame('{"source":"/media/é","name":"日本語"}', $this->db->querySingle("SELECT options_json FROM task_presets WHERE preset_name = 'Nightly'"));
        self::assertSame('{"source":"/media/é","name":"日本語"}', $this->db->querySingle("SELECT options_json FROM task_presets WHERE preset_name = 'Second'"));
        self::assertSame($options, self::assertSucceeded($this->repository->getById($id))->options);
    }

    public function testAnEmptyOrderedSelectionDoesNotReadTheDatabase(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE task_presets'));
        self::assertSame([], self::assertSucceeded($this->repository->getByIdsOrdered([])));
    }

    public function testMissingPresetsNameTheRequestedId(): void
    {
        $result = $this->repository->getById(91);
        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame('Preset not found: 91', $result->getMessage());
        $result = $this->repository->getByIdsOrdered([92]);
        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame('Preset not found: 92', $result->getMessage());
        $result = $this->repository->deletePreset(93);
        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame('Preset not found: 93', $result->getMessage());
    }
}
