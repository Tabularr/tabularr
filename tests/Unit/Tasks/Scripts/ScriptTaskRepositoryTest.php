<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Contracts\Task;
use App\Tasks\Scripts\ScriptTask;
use App\Tasks\Scripts\ScriptTaskDeclaration;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskRepository;
use App\Tasks\Scripts\ScriptTaskState;
use PHPUnit\Framework\TestCase;

/** Probe answers recorded on the real schema, with the state each one leaves. */
final class ScriptTaskRepositoryTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;
    private ScriptTaskRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        (new \App\Core\Database\Schema\CacheSchema($logger))->ensure($this->db)->log(new \App\Core\Utils\ResultHandler($logger), __METHOD__);
        $this->repository = new ScriptTaskRepository(
            $mainDatabase,
            new SqliteRunnerFactory(),
            $logger,
            new \App\Core\Cache\VersionedCache(
                new \App\Core\Cache\CacheVersionRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
                $logger,
                new \App\Core\Database\DatabaseEpoch(sys_get_temp_dir() . '/script-task-epoch-never-written'),
            ),
            new \App\Core\Utils\ResultHandler($logger),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    private static function accepted(string $fileName, string $sha256, string $key = '9e0c41aa'): ScriptTaskProbeAnswer
    {
        $task = new Task(key: $key, label: 'Find Sample Files', writesFiles: false, category: 'find', defaults: ['ratio' => 0.5]);

        return new ScriptTaskProbeAnswer($fileName, $sha256, new ScriptTaskDeclaration('Tabularr\ScriptTasks\FindSampleFiles', $task), null);
    }

    public function testAnAcceptedNewFileIsStoredAsNewWithItsDeclaration(): void
    {
        $move = self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        self::assertNull($move->before);
        self::assertSame(ScriptTaskState::New, $move->after);

        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertNotNull($row);
        self::assertSame('9e0c41aa', $row->taskKey);
        self::assertSame(ScriptTaskState::New, $row->state);
        self::assertSame('aa', $row->probeSha256);
        self::assertNull($row->probeError);
        self::assertNull($row->approvedSha256);
        self::assertNotNull($row->probedAt);
        self::assertIsArray($row->probeDefinition);
        $read = ScriptTaskDeclaration::fromArray($row->probeDefinition);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(0.5, $read->getValue()->task->defaults['ratio']);
    }

    public function testARefusedAnswerKeepsTheKeyTheFileDeclaredBefore(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));

        $move = self::assertSucceeded($this->repository->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'bb', 'Line 3 holds an eval.')));

        self::assertSame(ScriptTaskState::Failed, $move->after);
        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertNotNull($row);
        self::assertSame('9e0c41aa', $row->taskKey);
        self::assertSame('bb', $row->probeSha256);
        self::assertSame('Line 3 holds an eval.', $row->probeError);
        self::assertNull($row->probeDefinition);
    }

    public function testAnOnFileThatChangedBecomesChanged(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        $this->db->exec("UPDATE script_tasks SET state = 'on', approved_sha256 = 'aa'");

        $move = self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'bb')));

        self::assertSame(ScriptTaskState::On, $move->before);
        self::assertSame(ScriptTaskState::Changed, $move->after);
        self::assertTrue($move->leftOn());
    }

    /** A file that returns with the fingerprint it had takes back the state it had, so On stays On. */
    public function testAFileThatReturnsUnchangedTakesBackItsState(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        self::assertTrue($this->repository->switchOn('FindSampleFiles.php', 'aa')->isSuccess());
        self::assertSucceeded($this->repository->markMissing([]));

        self::assertTrue($this->repository->markReturned('FindSampleFiles.php', 'bb')->isNoOp());
        self::assertTrue($this->repository->markReturned('FindSampleFiles.php', 'aa')->isSuccess());

        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertSame(ScriptTaskState::On, $row?->state);
        self::assertNull($row->stateBeforeMissing);
    }

    /** A file that returns changed is checked from the state it had, so an On file becomes Changed. */
    public function testAFileThatReturnsChangedIsCheckedFromItsStateBefore(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        self::assertTrue($this->repository->switchOn('FindSampleFiles.php', 'aa')->isSuccess());
        self::assertSucceeded($this->repository->markMissing([]));

        $move = self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'bb')));

        self::assertSame(ScriptTaskState::Missing, $move->before);
        self::assertSame(ScriptTaskState::Changed, $move->after);
        self::assertNull(self::assertSucceeded($this->repository->find('FindSampleFiles.php'))?->stateBeforeMissing);
    }

    public function testAnOnScriptFailsWithTheReasonItIsLeftOut(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        self::assertTrue($this->repository->markFailed('FindSampleFiles.php', 'Taken.')->isNoOp());
        self::assertTrue($this->repository->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        self::assertTrue($this->repository->markFailed('FindSampleFiles.php', 'Taken.')->isSuccess());

        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertSame(ScriptTaskState::Failed, $row?->state);
        self::assertSame('Taken.', $row->probeError);
    }

    public function testAFileThatLeftTheFolderBecomesMissingOnce(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        self::assertSucceeded($this->repository->recordProbe(self::accepted('Other.php', 'cc', 'a1b2c3d4')));

        $moves = self::assertSucceeded($this->repository->markMissing(['Other.php']));
        self::assertCount(1, $moves);
        self::assertSame('FindSampleFiles.php', $moves[0]->fileName);
        self::assertSame(ScriptTaskState::New, $moves[0]->before);
        self::assertSame([], self::assertSucceeded($this->repository->markMissing(['Other.php'])));

        $rows = self::assertSucceeded($this->repository->all());
        self::assertSame(['FindSampleFiles.php', 'Other.php'], array_map(static fn($row): string => $row->fileName, $rows));
        self::assertSame([ScriptTaskState::Missing, ScriptTaskState::New], array_map(static fn($row): ScriptTaskState => $row->state, $rows));
        self::assertSame('9e0c41aa', $rows[0]->taskKey);
    }

    public function testTheStateChangeTimeMovesOnlyWhenTheStateDoes(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        $this->db->exec("UPDATE script_tasks SET state_changed_at = '2020-01-01 00:00:00'");

        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'bb')));
        self::assertSame('2020-01-01 00:00:00', $this->stateChangedAt());

        self::assertSucceeded($this->repository->recordProbe(ScriptTaskProbeAnswer::refused('FindSampleFiles.php', 'cc', 'Refused.')));
        self::assertNotSame('2020-01-01 00:00:00', $this->stateChangedAt());
    }

    public function testSwitchingOnApprovesTheLatestAcceptedCheck(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));

        self::assertSucceeded($this->repository->switchOn('FindSampleFiles.php', 'aa'));

        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertInstanceOf(ScriptTask::class, $row);
        self::assertSame(ScriptTaskState::On, $row->state);
        self::assertSame('aa', $row->approvedSha256);
        self::assertSame($row->probeDefinition, $row->approvedDefinition);
        self::assertNotNull($row->approvedAt);
    }

    public function testARefusedOrMissingFileCannotBeSwitchedOn(): void
    {
        self::assertSucceeded($this->repository->recordProbe(ScriptTaskProbeAnswer::refused('Broken.php', 'aa', 'Refused.')));
        self::assertSucceeded($this->repository->recordProbe(self::accepted('Gone.php', 'bb')));
        self::assertSucceeded($this->repository->markMissing(['Broken.php']));

        foreach (['Broken.php', 'Gone.php', 'Unknown.php'] as $fileName) {
            $switched = $this->repository->switchOn($fileName, $fileName === 'Gone.php' ? 'bb' : 'aa');
            self::assertTrue($switched->isNoOp(), $fileName);
            self::assertSame($fileName . ' cannot be switched on, because its latest check did not accept this version of it.', $switched->getMessage());
        }
    }

    public function testSwitchingOffAndMarkingChangedMoveOnlyAnOnRow(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        $offWhileNew = $this->repository->switchOff('FindSampleFiles.php');
        $changedWhileNew = $this->repository->markChanged('FindSampleFiles.php');
        self::assertTrue($offWhileNew->isNoOp());
        self::assertTrue($changedWhileNew->isNoOp());

        self::assertSucceeded($this->repository->switchOn('FindSampleFiles.php', 'aa'));
        self::assertSucceeded($this->repository->markChanged('FindSampleFiles.php'));
        self::assertSame(ScriptTaskState::Changed, $this->stateOf('FindSampleFiles.php'));

        self::assertSucceeded($this->repository->switchOn('FindSampleFiles.php', 'aa'));
        self::assertSucceeded($this->repository->switchOff('FindSampleFiles.php'));
        self::assertSame(ScriptTaskState::Off, $this->stateOf('FindSampleFiles.php'));
    }

    /** Every state change bumps the namespace the catalog reads through, so other workers see it. */
    public function testEveryStateChangeBumpsTheScriptTasksCache(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        $afterProbe = $this->cacheVersion();
        self::assertSucceeded($this->repository->switchOn('FindSampleFiles.php', 'aa'));
        $afterSwitch = $this->cacheVersion();
        self::assertTrue($this->repository->switchOn('Unknown.php', 'aa')->isNoOp());
        self::assertSucceeded($this->repository->markMissing([]));

        self::assertSame([1, 2, 3], [$afterProbe, $afterSwitch, $this->cacheVersion()]);
    }

    /** Switching on approves only the fingerprint the user was shown, so a newer file stays off. */
    public function testSwitchingOnRefusesAFingerprintTheLatestCheckDidNotRecord(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'bb')));

        $switched = $this->repository->switchOn('FindSampleFiles.php', 'aa');

        self::assertTrue($switched->isNoOp());
        self::assertSame(ScriptTaskState::New, $this->stateOf('FindSampleFiles.php'));
    }

    public function testRemoveDeletesOnlyAMissingRow(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('Kept.php', 'aa')));
        self::assertSucceeded($this->repository->recordProbe(self::accepted('Gone.php', 'bb', '9e0c41ab')));
        self::assertSucceeded($this->repository->markMissing(['Kept.php']));

        self::assertTrue($this->repository->remove('Kept.php')->isNoOp());
        self::assertSucceeded($this->repository->remove('Gone.php'));

        self::assertSame(ScriptTaskState::New, $this->stateOf('Kept.php'));
        self::assertNull($this->stateOf('Gone.php'));
    }

    /**
     * Remove is for good. A later check of the folder writes nothing back, and a file that
     * returns is New again without the switch and the fingerprint it had.
     */
    public function testARemovedRecordDoesNotComeBackAndAReturnedFileWaitsForTheSwitch(): void
    {
        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        self::assertTrue($this->repository->switchOn('FindSampleFiles.php', 'aa')->isSuccess());
        self::assertSucceeded($this->repository->markMissing([]));
        self::assertSucceeded($this->repository->remove('FindSampleFiles.php'));

        self::assertSucceeded($this->repository->markMissing([]));
        self::assertTrue($this->repository->markReturned('FindSampleFiles.php', 'aa')->isNoOp());
        self::assertNull($this->stateOf('FindSampleFiles.php'));

        self::assertSucceeded($this->repository->recordProbe(self::accepted('FindSampleFiles.php', 'aa')));
        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertSame(ScriptTaskState::New, $row?->state);
        self::assertNull($row->approvedSha256);
    }

    private function stateOf(string $fileName): ?ScriptTaskState
    {
        $row = $this->repository->find($fileName);
        self::assertTrue($row->isSuccess(), $row->getMessage());

        return $row->getValue()?->state;
    }

    private function cacheVersion(): int
    {
        $version = $this->db->querySingle("SELECT version FROM cache_versions WHERE namespace = '" . \App\Core\Cache\CacheNamespace::SCRIPT_TASKS . "'");

        return is_int($version) ? $version : 0;
    }

    private function stateChangedAt(): string
    {
        $row = self::assertSucceeded($this->repository->find('FindSampleFiles.php'));
        self::assertInstanceOf(ScriptTask::class, $row);

        return $row->stateChangedAt;
    }
}
