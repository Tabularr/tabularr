<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Controllers\TaskPinsController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Controllers/TaskPinsController.php
 */
final class TaskPinsControllerTest extends TestCase
{
    private SqliteConnection $db;
    private TaskPinsController $controller;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL UNIQUE,
                setting_value TEXT NOT NULL,
                value_type TEXT NOT NULL DEFAULT 'string',
                category TEXT NOT NULL DEFAULT 'general',
                description TEXT,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(0));
        $resultHandler = new ResultHandler($logger);

        $definitions = [
            'scan'    => self::definition('scan', 'Scan library'),
            'convert' => self::definition('convert', 'Convert audio'),
        ];
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn($definitions);
        $registry->method('get')->willReturnCallback(static fn(string $id): ?TaskDefinition => $definitions[$id] ?? null);

        $service = new PinnedTaskService(
            new AppSettingsRepository($mainDatabase, $logger, new SqliteRunnerFactory(), $versionedCache, $resultHandler),
            $registry,
            $resultHandler,
        );
        $this->controller = new TaskPinsController($service, $resultHandler, $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testPinAnswersWithTheWholeListInDisplayOrder(): void
    {
        $this->controller->pin($this->post(['task_key' => 'scan']));
        $response = $this->controller->pin($this->post(['task_key' => 'convert']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'data' => ['order' => 'alphabetical', 'task_keys' => ['convert', 'scan']]], self::json($response));
    }

    /** The page posts the dragged order as one JSON form field. */
    public function testReorderAcceptsTheListAsAJsonField(): void
    {
        $this->controller->pin($this->post(['task_key' => 'scan']));
        $this->controller->pin($this->post(['task_key' => 'convert']));

        $response = $this->controller->reorder($this->post(['task_keys' => '["scan","convert"]']));

        self::assertSame(['order' => 'custom', 'task_keys' => ['scan', 'convert']], self::json($response)['data'] ?? null);
    }

    public function testReorderAcceptsAJsonBodyArray(): void
    {
        $this->controller->pin($this->post(['task_key' => 'scan']));
        $this->controller->pin($this->post(['task_key' => 'convert']));

        $response = $this->controller->reorder($this->post(['task_keys' => ['scan', 'convert']]));

        self::assertSame(['order' => 'custom', 'task_keys' => ['scan', 'convert']], self::json($response)['data'] ?? null);
    }

    public function testSortAlphabeticallyAndUnpinAnswerWithTheList(): void
    {
        $this->controller->pin($this->post(['task_key' => 'scan']));
        $this->controller->pin($this->post(['task_key' => 'convert']));
        $this->controller->reorder($this->post(['task_keys' => ['scan', 'convert']]));

        $sorted = $this->controller->sortAlphabetically($this->post([]));
        self::assertSame(['order' => 'alphabetical', 'task_keys' => ['convert', 'scan']], self::json($sorted)['data'] ?? null);

        $unpinned = $this->controller->unpin($this->post(['task_key' => 'convert']));
        self::assertSame(['order' => 'alphabetical', 'task_keys' => ['scan']], self::json($unpinned)['data'] ?? null);
        self::assertSame(['order' => 'alphabetical', 'task_keys' => ['scan']], self::json($this->controller->list(new Request('GET', '/ui/task-pins')))['data'] ?? null);
    }

    public function testAnUnknownTaskIsRefusedWithA400(): void
    {
        $response = $this->controller->pin($this->post(['task_key' => 'no-such-task']));

        self::assertSame(400, $response->getStatusCode());
        self::assertFalse(self::json($response)['ok'] ?? true);
    }

    public function testAMissingTaskKeyOrListIsRefusedWithA400(): void
    {
        self::assertSame(400, $this->controller->pin($this->post([]))->getStatusCode());
        self::assertSame(400, $this->controller->unpin($this->post(['task_key' => ' ']))->getStatusCode());
        self::assertSame(400, $this->controller->reorder($this->post(['task_keys' => 'scan']))->getStatusCode());
    }

    public function testWhitespaceIdsAndReorderValuesReachTheStoredList(): void
    {
        self::assertSame(200, $this->controller->pin($this->post(['task_key' => '  scan  ']))->getStatusCode());
        $this->controller->pin($this->post(['task_key' => 'convert']));
        self::assertSame(
            ['ok' => true, 'data' => ['order' => 'custom', 'task_keys' => ['scan', 'convert']]],
            self::json($this->controller->reorder($this->post(['task_keys' => ['  scan  ', ' convert ']]))),
        );
        self::assertSame(
            ['ok' => true, 'data' => ['order' => 'custom', 'task_keys' => ['scan', 'convert']]],
            self::json($this->controller->list(new Request('GET', '/ui/task-pins'))),
        );
    }

    public function testMissingInputsCarryTheCompleteErrorEnvelope(): void
    {
        foreach (['pin', 'unpin'] as $action) {
            $response = $this->controller->$action($this->post(['task_key' => '  ']));
            self::assertSame(400, $response->getStatusCode());
            self::assertSame(['ok' => false, 'error' => 'task_key is required'], self::json($response));
        }
        $response = $this->controller->reorder($this->post(['task_keys' => 'invalid json']));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['ok' => false, 'error' => 'task_keys must be an array'], self::json($response));
    }

    public function testAStorageFailureReturns500AndKeepsItsError(): void
    {
        $this->db->exec("CREATE TRIGGER refuse_pin_insert BEFORE INSERT ON app_settings BEGIN SELECT RAISE(ABORT, 'pins refused'); END");
        $response = $this->controller->pin($this->post(['task_key' => 'scan']));
        self::assertSame(500, $response->getStatusCode());
        $body = self::json($response);
        self::assertFalse($body['ok']);
        self::assertIsString($body['error']);
        self::assertStringContainsString('The pinned tasks could not be saved:', $body['error']);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM app_settings'));
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/task-pins', [], [], $body);
    }

    /** @return array<mixed> */
    private static function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private static function definition(string $id, string $label): TaskDefinition
    {
        return new TaskDefinition(
            key: $id,
            className: 'Fixture\\' . $id,
            label: $label,
            description: '',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: 'user',
            optionsSchema: [],
            defaultOptions: [],
        );
    }
}
