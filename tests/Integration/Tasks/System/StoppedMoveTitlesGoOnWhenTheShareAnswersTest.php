<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\MediaManagerChangeSink;
use App\Tasks\Jobs\JobPlanEntryRepository;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\StoppedMoveTitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/System/StoppedMoveTitles.php
 *
 * A run of Move Files stopped while it moved titles whole into a share that gives no answer keeps its
 * row, and once the share answers again the next pass, through the same guard, tells Sonarr and Radarr
 * the new folder of each title and takes the row away. The share is a folder of the test that the
 * guard takes for a network mount, so the pass reads real files.
 */
final class StoppedMoveTitlesGoOnWhenTheShareAnswersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int JOB = 7;

    private SqliteConnection $db;
    private MainDatabase $main;
    private string $root;

    /** @var list<array{array<array-key, mixed>, bool}> */
    private array $told = [];

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('stopped-move-titles-share');
        $this->root = PathNormalizer::normalize($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->db = new SqliteConnection($dir . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($dir . '/tabularr.db');
        $this->main = $main;
        (new SchemaMigrator(new SystemMonotonicClock(), $main, $logger, new RuntimeDatabase($logger, $dir), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testARunKeptForASilentShareTellsItsTitlesOnceTheShareAnswers(): void
    {
        $share = $this->root . '/nas';
        $old = $this->root . '/TV';
        $new = $share . '/TV';
        $plan = $this->plan($old, $new, ['Whole (2020)' => ['S01E01.mkv']]);
        $this->place($new . '/Whole (2020)/Season 01/S01E01.mkv');
        mkdir($old . '/Whole (2020)', 0777, true);
        $disk = new InProcessDiskQuestions();
        $guard = $this->shareGuard($share, $disk);
        $root = $guard->rootOf($new);
        $disk->hold($root);
        $titles = $this->titles($plan, $guard);

        self::assertTrue($titles->open(self::JOB)->isSuccess());
        $titles->tellOf(self::JOB);
        self::assertSame([], $this->told);
        self::assertSame(1, $this->owedRows(), 'The run keeps its row while the share is silent.');
        self::assertContains($root, $disk->asked);

        $disk->release($root);
        $titles->tellOf(self::JOB);

        self::assertSame([[[['kind' => 'folder', 'oldPath' => $old . '/Whole (2020)', 'newPath' => $new . '/Whole (2020)']], true]], $this->told, 'The share answers, so the title moved whole is told.');
        self::assertSame(0, $this->owedRows());
    }

    /** A guard that takes `$share` for a network mount, and on Windows its drive for a network drive. */
    private function shareGuard(string $share, InProcessDiskQuestions $disk): UnreachableRootGuard
    {
        $mounts = $this->root . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\nnas:/media " . PathNormalizer::toUnix($share) . " nfs4 rw 0 0\n");

        return new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), $disk, new MountTable($mounts), HostPlatform::current(), static fn(string $root): int => 4);
    }

    /**
     * @param array<string, list<string>> $titles The files of each title folder, in its Season 01.
     * @return array<string, mixed>
     */
    private function plan(string $old, string $new, array $titles): array
    {
        $entries = [];
        $roots = [];
        foreach ($titles as $folder => $files) {
            $roots[] = $old . '/' . $folder;
            foreach ($files as $file) {
                $entries[] = ['media_file_id' => count($entries) + 1, 'path' => $old . '/' . $folder . '/Season 01/' . $file, 'new_path' => $new . '/' . $folder . '/Season 01/' . $file];
            }
        }

        return ['version' => 1, 'destination_dir' => $new, 'ask_connections_to_rescan' => true, 'entries' => $entries, 'prune_roots' => $roots];
    }

    private function place(string ...$paths): void
    {
        foreach ($paths as $path) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'x');
        }
    }

    /** @param array<string, mixed> $plan */
    private function titles(array $plan, UnreachableRootGuard $guard): StoppedMoveTitles
    {
        $logger = self::createStub(LoggerInterface::class);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject(
            TaskJob::fromRow(['id' => self::JOB, 'task_key' => '61183c70', 'status' => 'canceled', 'plan_json' => Json::encodeValue($plan)])->getValue(),
        ));
        $jobs->method('planEntries')->willReturn(JobPlanEntryRepository::on((new SqliteRunnerFactory())->createStatementRunner($this->db, $logger)));
        $managers = self::createStub(MediaManagerChangeSink::class);
        $managers->method('afterMoveOrRename')->willReturnCallback(function (array $changes, bool $update): void {
            $this->told[] = [$changes, $update];
        });

        return new StoppedMoveTitles(
            $this->main,
            new SqliteRunnerFactory(),
            new OwedWorkLedger($this->main, $logger, new SqliteRunnerFactory()),
            $jobs,
            $managers,
            new ResultHandler($logger),
            $logger,
            $guard,
        );
    }

    private function owedRows(): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = '" . OwedWorkLedger::STOPPED_MOVE . "'");
    }
}
