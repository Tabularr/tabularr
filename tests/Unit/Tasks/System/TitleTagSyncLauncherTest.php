<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\TitleTagSyncLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;
use Tests\Support\Tasks\TaskKeys;

/**
 * After an app's sync, one reconcile is queued for the connections of that app whose tag sync
 * is on and runs with the app. Off, an own schedule and another app's connection stay out.
 */
final class TitleTagSyncLauncherTest extends TestCase
{
    private SqliteConnection $db;

    private TagSyncFixture $sync;

    /** @var list<array<array-key, mixed>> */
    private array $launches = [];

    private TitleTagSyncLauncher $launcher;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        self::assertTrue($this->db->exec(
            "INSERT INTO connections (id, config_key, name, type) VALUES
                (1, 'sonarr_main', 'Sonarr Main', 'sonarr'),
                (2, 'sonarr_anime', 'Sonarr Anime', 'sonarr'),
                (3, 'radarr_main', 'Radarr Main', 'radarr'),
                (4, 'plex_main', 'Plex Main', 'plex'),
                (5, 'lidarr', 'Lidarr', 'lidarr')",
        ));
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $this->sync = TagSyncFixture::create(
            $mainDatabase,
            $logger,
            $factory,
            new MediaWriteTransaction($mainDatabase, $logger, $factory),
            $config,
        );

        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launches[] = $input;

            return Result::successWithArray(['job_id' => 7], 'Queued.');
        });
        $this->launcher = new TitleTagSyncLauncher($this->sync->settings, $tasks, new TaskRegistry());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testOneLaunchCoversEveryServarrConnectionThatSyncsWithItsApp(): void
    {
        $this->save(1, ['mode' => 'automatic']);
        $this->save(2, ['mode' => 'review']);
        $this->save(3, ['mode' => 'automatic', 'schedule' => 'own', 'interval_minutes' => 60]);
        $this->save(4, ['mode' => 'automatic']);

        $queued = $this->launcher->afterAppSync(ConnectionRole::MediaManager->types());

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        // In the settings list's order: provider, then name.
        self::assertSame([2, 1], $queued->getValue());
        self::assertSame(
            [['task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class), 'trigger_source' => 'auto', 'options' => ['connection_ids' => [2, 1]]]],
            $this->launches,
        );
    }

    public function testAPlexSyncQueuesOnlyThePlexConnections(): void
    {
        $this->save(1, ['mode' => 'automatic']);
        $this->save(4, ['mode' => 'review']);

        $queued = $this->launcher->afterAppSync(['plex']);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame([4], $queued->getValue());
        self::assertSame(
            [['task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class), 'trigger_source' => 'auto', 'options' => ['connection_ids' => [4]]]],
            $this->launches,
        );
    }

    /** A Jellyfin sync is not Plex's app sync, so it queues no Plex connection's tag sync. */
    public function testAnotherMediaServersSyncQueuesNoPlexConnection(): void
    {
        $this->save(4, ['mode' => 'automatic']);

        $queued = $this->launcher->afterAppSync(['jellyfin', 'emby']);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame([], $queued->getValue());
        self::assertSame([], $this->launches);
    }

    public function testTheSyncsConnectionsNarrowTheLaunch(): void
    {
        $this->save(1, ['mode' => 'automatic']);
        $this->save(2, ['mode' => 'automatic']);

        $queued = $this->launcher->afterAppSync(ConnectionRole::MediaManager->types(), [2]);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame([2], $queued->getValue());
    }

    public function testNothingIsQueuedWhenEveryConnectionIsOff(): void
    {
        $queued = $this->launcher->afterAppSync(ConnectionRole::allTypes());

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame([], $queued->getValue());
        self::assertSame([], $this->launches);
    }

    /** @param array<string, mixed> $input */
    private function save(int $connectionId, array $input): void
    {
        $saved = $this->sync->settings->save($connectionId, $input);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }
}
