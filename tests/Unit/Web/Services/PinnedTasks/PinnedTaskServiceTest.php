<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\PinnedTasks;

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
use App\Web\Services\PinnedTasks\PinnedTaskOrder;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Services/PinnedTasks/PinnedTaskService.php
 *
 * The pins are read and written through a real `AppSettingsRepository` over an in-memory
 * `app_settings` table, so the stored JSON is what a page reload would read back.
 */
final class PinnedTaskServiceTest extends TestCase
{
    private SqliteConnection $db;
    private AppSettingsRepository $settings;
    private PinnedTaskService $service;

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

        $this->settings = new AppSettingsRepository(
            $mainDatabase,
            $logger,
            new SqliteRunnerFactory(),
            $versionedCache,
            new ResultHandler($logger),
        );

        $definitions = [
            'scan'      => self::definition('scan', 'Scan library'),
            'convert'   => self::definition('convert', 'Convert audio'),
            'rename'    => self::definition('rename', 'rename titles'),
            'move'      => self::definition('move', 'Move files', requiresPlan: true),
            'unattended' => self::definition('unattended', 'Prune history', showInTaskPicker: false),
        ];
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn($definitions);
        $registry->method('get')->willReturnCallback(static fn(string $id): ?TaskDefinition => $definitions[$id] ?? null);

        $this->service = new PinnedTaskService($this->settings, $registry, new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testNothingIsPinnedAndTheOrderIsAlphabeticalByDefault(): void
    {
        $list = $this->service->current();

        self::assertSame(PinnedTaskOrder::Alphabetical, $list->order);
        self::assertSame([], $list->taskKeys);
    }

    public function testAlphabeticalOrderSortsByLabelIgnoringCase(): void
    {
        foreach (['scan', 'rename', 'convert'] as $id) {
            self::assertTrue($this->service->pin($id)->isSuccess());
        }

        self::assertSame(['convert', 'rename', 'scan'], $this->service->current()->taskKeys);
    }

    public function testADraggedOrderIsKeptAndSwitchesToCustom(): void
    {
        $this->pinAll('scan', 'rename', 'convert');

        $result = $this->service->reorder(['scan', 'convert', 'rename']);

        self::assertTrue($result->isSuccess());
        self::assertSame(PinnedTaskOrder::Custom, $result->getValue()->order);
        self::assertSame(['scan', 'convert', 'rename'], $this->service->current()->taskKeys);
    }

    /** The order the user made comes first, so a new pin cannot land inside it. */
    public function testATaskPinnedUnderACustomOrderGoesToTheBottom(): void
    {
        $this->pinAll('scan', 'rename');
        $this->service->reorder(['scan', 'rename'])->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $this->service->pin('convert')->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame(['scan', 'rename', 'convert'], $this->service->current()->taskKeys);
    }

    /** A tab that loaded before another tab pinned a task must not drop that pin. */
    public function testAReorderFromAnOlderListKeepsThePinsItDidNotSend(): void
    {
        $this->pinAll('scan', 'rename', 'convert');

        $this->service->reorder(['rename', 'scan', 'not-pinned'])->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame(['rename', 'scan', 'convert'], $this->service->current()->taskKeys);
    }

    public function testSortingAlphabeticallyDropsTheCustomOrder(): void
    {
        $this->pinAll('scan', 'rename', 'convert');
        $this->service->reorder(['scan', 'rename', 'convert'])->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $result = $this->service->sortAlphabetically();

        self::assertTrue($result->isSuccess());
        self::assertSame(PinnedTaskOrder::Alphabetical, $result->getValue()->order);
        self::assertSame(['convert', 'rename', 'scan'], $this->service->current()->taskKeys);
    }

    public function testUnpinRemovesOnlyThatTask(): void
    {
        $this->pinAll('scan', 'rename');

        $this->service->unpin('scan')->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame(['rename'], $this->service->current()->taskKeys);
    }

    public function testPinningTwiceKeepsOnePin(): void
    {
        $this->pinAll('scan', 'scan');

        self::assertSame(['scan'], $this->service->current()->taskKeys);
    }

    public function testATaskTheModalCannotLaunchCannotBePinned(): void
    {
        foreach (['move', 'unattended', 'no-such-task'] as $id) {
            $result = $this->service->pin($id);
            self::assertTrue($result->isInvalidArgumentFailure(), $id);
        }

        self::assertSame([], $this->service->current()->taskKeys);
    }

    /** A task removed from the registry, or no longer launchable, stops being listed. */
    public function testAStoredPinTheRegistryNoLongerOffersIsDropped(): void
    {
        $this->settings->upsertJson(PinnedTaskService::SETTING_KEY, [
            'order'    => 'custom',
            'task_keys' => ['gone', 'scan', 'move', 'scan', ''],
        ])->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame(['scan'], $this->service->current()->taskKeys);
    }

    public function testAMalformedStoredValueReadsAsTheDefault(): void
    {
        $this->settings->upsertRaw(PinnedTaskService::SETTING_KEY, '{not json')
            ->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        $list = $this->service->current();

        self::assertSame(PinnedTaskOrder::Alphabetical, $list->order);
        self::assertSame([], $list->taskKeys);
    }

    public function testTheStoredDocumentIsTheShapeThePageReceives(): void
    {
        $this->pinAll('scan', 'convert');

        $stored = $this->settings->getByKey(PinnedTaskService::SETTING_KEY)->getValue()['value'] ?? null;

        self::assertSame(['order' => 'alphabetical', 'task_keys' => ['convert', 'scan']], $stored);
        self::assertSame($stored, $this->service->current()->toArray());
    }

    private function pinAll(string ...$ids): void
    {
        foreach ($ids as $id) {
            $this->service->pin($id)->log(new ResultHandler(self::createStub(LoggerInterface::class)));
        }
    }

    private static function definition(
        string $id,
        string $label,
        bool $requiresPlan = false,
        bool $showInTaskPicker = true,
    ): TaskDefinition {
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
            requiresPlan: $requiresPlan,
            showInTaskPicker: $showInTaskPicker,
        );
    }
}
