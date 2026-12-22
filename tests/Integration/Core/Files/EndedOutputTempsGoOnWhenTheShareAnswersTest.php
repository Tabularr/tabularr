<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\EndedOutputTemps;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\MountTable;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Files/EndedOutputTemps.php
 *
 * The unfinished output of a stopped move into a share that gives no answer keeps its row, and once the
 * share answers again a later removal through the same guard removes the file and its row. The share is
 * a folder of the test that the guard takes for a network mount, so the removal reads a real file.
 */
final class EndedOutputTempsGoOnWhenTheShareAnswersTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /** Above every Linux pid_max, so no process has it. */
    private const int DEAD_PID = 4194304;

    private string $root;
    private SqliteConnection $db;
    private TempFileRegistry $registry;

    protected function setUp(): void
    {
        $this->root = PathNormalizer::normalize($this->createTemporaryDirectory('ended-output-temps-share'));
        $logger = self::createStub(LoggerInterface::class);
        $this->db = (new SqliteConnectionFactory())->open($this->root . '/main.db', $logger);
        self::assertSucceeded((new RuntimeDatabase($logger, $this->root))->ensureAttached($this->db));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->registry = new TempFileRegistry($main, new SqliteRunnerFactory(), new RuntimeProcessContext(), $logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
        parent::tearDown();
    }

    public function testAnOutputKeptForASilentShareIsRemovedOnceTheShareAnswers(): void
    {
        $share = $this->root . '/nas';
        $tmp = $share . '/Show/Season 01/.tmp';
        mkdir($tmp, 0777, true);
        $output = $tmp . '/Show - S01E01.3fa9c2d1.mkv';
        self::assertNotFalse(file_put_contents($output, 'partial output'));
        $this->record($output, self::DEAD_PID);
        $disk = new InProcessDiskQuestions();
        $guard = $this->shareGuard($share, $disk);
        $root = $guard->rootOf($output);
        $disk->hold($root);
        $ended = $this->ended($guard);

        self::assertSame(0, $ended->removeOutputsOf(self::DEAD_PID)->count());
        self::assertFileExists($output);
        self::assertSame([$output => self::DEAD_PID], self::assertSucceeded($this->registry->recordedBy(self::DEAD_PID)), 'The row stays while the share is silent.');
        self::assertContains($root, $disk->asked);

        $disk->release($root);

        self::assertSame(1, $ended->removeRecordedBefore(DbClock::fromTimestamp(time() + 1)), 'The share answers, so the next removal takes the output.');
        self::assertFileDoesNotExist($output);
        self::assertSame([], self::assertSucceeded($this->registry->recordedBy(self::DEAD_PID)));
    }

    /** A guard that takes `$share` for a network mount, and on Windows its drive for a network drive. */
    private function shareGuard(string $share, InProcessDiskQuestions $disk): UnreachableRootGuard
    {
        $mounts = $this->root . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\nnas:/media " . PathNormalizer::toUnix($share) . " nfs4 rw 0 0\n");

        return new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), $disk, new MountTable($mounts), HostPlatform::current(), static fn(string $root): int => 4);
    }

    private function ended(UnreachableRootGuard $guard): EndedOutputTemps
    {
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::successWithArray([]));
        $policy = self::createStub(WritePolicy::class);
        $policy->method('verdictFor')->willReturn(WriteVerdict::allowed());
        $logger = self::createStub(LoggerInterface::class);

        return new EndedOutputTemps($this->registry, $held, $policy, FileTransferFactory::crossDevice(), new ResultHandler($logger), $logger, $guard);
    }

    /** Records `$path` as handed to `$pid`, as the worker's own registry does before it writes. */
    private function record(string $path, int $pid): void
    {
        $statement = $this->db->prepare('INSERT INTO runtime.temp_files VALUES (:path, :source, :token, :pid, :created)');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':source', dirname($path, 2) . '/source.mkv', SQLITE3_TEXT);
        $statement->bindValue(':token', (string) $pid, SQLITE3_TEXT);
        $statement->bindValue(':pid', $pid, SQLITE3_INTEGER);
        $statement->bindValue(':created', DbClock::now(), SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
    }
}
