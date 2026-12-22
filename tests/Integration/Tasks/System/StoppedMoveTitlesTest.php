<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\MediaManagerChangeSink;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\StoppedMoveTitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run of Move Files that is stopped before its end never tells Sonarr and Radarr the new folder of
 * the titles it moved whole, so Tabularr tells them once the run is over. A title moved in part is
 * not told, and a run that told them itself leaves nothing to tell.
 */
final class StoppedMoveTitlesTest extends TestCase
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
        $dir = $this->createTemporaryDirectory('stopped-move-titles');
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

    public function testTheTitlesAStoppedRunMovedWholeAreToldOnceAndTheOthersAreNot(): void
    {
        $old = $this->root . '/TV';
        $new = $this->root . '/Disk2/TV';
        $plan = $this->plan($old, $new, ['Whole (2020)' => ['S01E01.mkv', 'S01E02.mkv'], 'Half (2021)' => ['S01E01.mkv', 'S01E02.mkv']]);
        $this->place($new . '/Whole (2020)/Season 01/S01E01.mkv', $new . '/Whole (2020)/Season 01/S01E02.mkv', $new . '/Half (2021)/Season 01/S01E01.mkv', $old . '/Half (2021)/Season 01/S01E02.mkv');
        $titles = $this->titles($plan);

        self::assertTrue($titles->open(self::JOB)->isSuccess());
        $titles->tellOf(self::JOB);
        $titles->tellOf(self::JOB);

        self::assertSame([[[['kind' => 'folder', 'oldPath' => $old . '/Whole (2020)', 'newPath' => $new . '/Whole (2020)']], true]], $this->told);
        self::assertSame(0, $this->owedRows());
    }

    public function testARunThatToldItsTitlesItselfLeavesNothingToTell(): void
    {
        $old = $this->root . '/TV';
        $new = $this->root . '/Disk2/TV';
        $plan = $this->plan($old, $new, ['Whole (2020)' => ['S01E01.mkv']]);
        $this->place($new . '/Whole (2020)/Season 01/S01E01.mkv');
        $titles = $this->titles($plan);

        self::assertTrue($titles->open(self::JOB)->isSuccess());
        self::assertTrue($titles->close(self::JOB)->isSuccess());
        $titles->tellOf(self::JOB);

        self::assertSame([], $this->told);
    }

    /** A run that asked no connection gives the title its new folder in Tabularr alone, as its end would. */
    public function testARunThatAskedNoConnectionTellsNoMediaManager(): void
    {
        $old = $this->root . '/Films';
        $new = $this->root . '/Disk2/Films';
        $plan = $this->plan($old, $new, ['Film (2001)' => ['Film (2001).mkv']], askConnections: false);
        $this->place($new . '/Film (2001)/Season 01/Film (2001).mkv');
        $titles = $this->titles($plan);

        self::assertTrue($titles->open(self::JOB)->isSuccess());
        $titles->tellOf(self::JOB);

        self::assertSame([[[['kind' => 'folder', 'oldPath' => $old . '/Film (2001)', 'newPath' => $new . '/Film (2001)']], false]], $this->told);
    }

    /**
     * A run stopped while it moved files into a share that gives no answer keeps its row, and the share is
     * asked only through the guard, so the background runner that asks this goes on with its other work.
     */
    public function testARunStoppedOnASilentShareKeepsItsRowUntilTheShareAnswers(): void
    {
        $share = '//nas882/media';
        $plan = $this->plan($this->root . '/TV', $share . '/TV', ['Whole (2020)' => ['S01E01.mkv']]);
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $titles = $this->titles($plan, \Tests\Support\Files\ProbeGuardFactory::silentShare($share, $disk));

        self::assertTrue($titles->open(self::JOB)->isSuccess());
        $titles->tellOf(self::JOB);

        self::assertSame([], $this->told);
        self::assertSame(1, $this->owedRows(), 'The run keeps its row until the share answers.');
        self::assertContains($share, $disk->asked);
    }

    /**
     * @param array<string, list<string>> $titles The files of each title folder, in its Season 01.
     * @return array<string, mixed>
     */
    private function plan(string $old, string $new, array $titles, bool $askConnections = true): array
    {
        $entries = [];
        $roots = [];
        foreach ($titles as $folder => $files) {
            $roots[] = $old . '/' . $folder;
            foreach ($files as $file) {
                $entries[] = ['media_file_id' => count($entries) + 1, 'path' => $old . '/' . $folder . '/Season 01/' . $file, 'new_path' => $new . '/' . $folder . '/Season 01/' . $file];
            }
        }

        return ['version' => 1, 'destination_dir' => $new, 'ask_connections_to_rescan' => $askConnections, 'entries' => $entries, 'prune_roots' => $roots];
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
    private function titles(array $plan, ?\App\Core\Files\UnreachableRootGuard $guard = null): StoppedMoveTitles
    {
        $logger = self::createStub(LoggerInterface::class);
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject(
            TaskJob::fromRow(['id' => self::JOB, 'task_key' => '61183c70', 'status' => 'canceled', 'plan_json' => Json::encodeValue($plan)])->getValue(),
        ));
        $jobs->method('planEntries')->willReturn(\App\Tasks\Jobs\JobPlanEntryRepository::on((new SqliteRunnerFactory())->createStatementRunner($this->db, $logger)));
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
            $guard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    private function owedRows(): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = '" . OwedWorkLedger::STOPPED_MOVE . "'");
    }
}
