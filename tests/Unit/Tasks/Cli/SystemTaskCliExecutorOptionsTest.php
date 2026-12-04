<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\TaskOptionArgParser;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Cli\SystemTaskCliExecutor;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskWorkerService;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\System\CleanUpAfterUpgradesSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/**
 * `--option key=value` must reach a SYSTEM task, not just a batch one.
 *
 * It did not: {@see \App\Tasks\Cli\CliTaskRunner} parsed the overrides, then routed system
 * tasks through a call that took only the task name and dropped them on the floor. Every
 * knob on every system task was therefore unsettable from the command line. Silently,
 * because a task simply falls back to its declared default and the run looks fine. That is
 * how `get-latest-from-all-plex-libraries --option check_files=true` could run a full sync and never once
 * ask Plex to disk-check a file.
 *
 * The overrides pass through LaunchOptionSanitizer and ride the job's `options_json` over the
 * task's defaults, the options the worker resolves from the job, so the run's card shows every
 * option it used. This pins the payload rather than a second CLI-only resolution path. The sibling
 * {@see BatchTaskCliExecutorOptionsTest} covers the batch front door for the same reason.
 */
final class SystemTaskCliExecutorOptionsTest extends TestCase
{
    private string|false $jobIdBefore = false;

    protected function setUp(): void
    {
        $this->jobIdBefore = getenv('TASK_JOB_ID');
    }

    /**
     * The executor publishes its job id to the process environment, which outlives the test.
     * Left set, every later test on this worker logs as job 4242, and a real logger then
     * writes that job's live file under the test's data root.
     */
    protected function tearDown(): void
    {
        putenv($this->jobIdBefore === false ? 'TASK_JOB_ID' : 'TASK_JOB_ID=' . $this->jobIdBefore);
    }

    /**
 * Runs the executor and hands back the payload it would have created the job with.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
    private function capturedJobPayload(array $overrides, ?string $taskKey = null, bool $runAll = false): array
    {
        $taskKey ??= TaskKeys::sync('plex');
        $captured = [];

        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('createJob')->willReturnCallback(
            function (array $payload) use (&$captured): Result {
                $captured = $payload;
                return Result::successWithInt(4242, 'job created', LogLevel::Debug)->withCategory('test');
            },
        );

        $worker = self::createStub(TaskWorkerService::class);
        $worker->method('runJob')->willReturn(Result::success('ran', LogLevel::Debug)->withCategory('test'));

        $executor = new SystemTaskCliExecutor(
            $jobs,
            $worker,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new TaskRegistry(),
            new LaunchOptionSanitizer(self::createStub(LoggerInterface::class)),
            self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class),
        );

        $result = $executor->execute($taskKey, ['/media'], $overrides, $runAll);
        self::assertTrue($result->isSuccess());

        /** @var array<string, mixed> $captured */
        return $captured;
    }

    public function testAnOptionOverrideIsStoredOnTheJob(): void
    {
        $payload = $this->capturedJobPayload(['check_files' => true]);

        self::assertSame(array_merge(self::defaults(), ['check_files' => true]), $payload['options'] ?? null);
    }

    public function testSeveralOverridesAllSurvive(): void
    {
        $payload = $this->capturedJobPayload(['check_files' => true, 'enrich_leaves' => true]);

        self::assertSame(
            array_merge(self::defaults(), ['check_files' => true, 'enrich_leaves' => true]),
            $payload['options'] ?? null,
        );
    }

    /**
     * With no `--option` the job keeps the task's defaults, as a run launched from the
     * browser keeps every field of the panel, so the card shows what the run used.
     */
    public function testNoOverridesStoresTheTaskDefaults(): void
    {
        $payload = $this->capturedJobPayload([]);

        self::assertNotSame([], self::defaults());
        self::assertSame(self::defaults(), $payload['options'] ?? null);
    }

    /** A scan run here records the kind its task runs, as a launch does, and a task outside the scan family records none. */
    public function testAScanRecordsItsTasksKind(): void
    {
        self::assertSame('scan-and-update', self::option($this->capturedJobPayload([], TaskKeys::scan('scan-and-update')), 'scan_gates'));
        self::assertIsArray($this->capturedJobPayload([])['options'] ?? null);
        self::assertArrayNotHasKey('scan_gates', $this->capturedJobPayload([])['options']);
    }

    /** `--run-all` reaches a task that reads its scope from `run_all`, and no other. */
    public function testRunAllReachesOnlyATaskThatReadsItsScopeFromIt(): void
    {
        self::assertTrue(self::option($this->capturedJobPayload([], TaskKeys::scan('scan'), runAll: true), 'run_all'));
        self::assertFalse(self::option($this->capturedJobPayload([], TaskKeys::scan('scan')), 'run_all'));
        $sync = $this->capturedJobPayload([], runAll: true)['options'] ?? null;
        self::assertIsArray($sync);
        self::assertArrayNotHasKey('run_all', $sync);
    }

    /** @param array<string, mixed> $payload */
    private static function option(array $payload, string $key): mixed
    {
        self::assertIsArray($payload['options'] ?? null);
        self::assertArrayHasKey($key, $payload['options']);

        return $payload['options'][$key];
    }

    /** @return array<string, mixed> The Plex sync's declared defaults. */
    private static function defaults(): array
    {
        $definition = (new TaskRegistry())->get(TaskKeys::sync('plex'));
        self::assertNotNull($definition);
        $defaults = [];
        foreach ($definition->getDefaultOptions() as $key => $value) {
            $defaults[(string) $key] = $value;
        }

        return $defaults;
    }

    /**
 * The overrides are announced by KEY, and only when there are any. The values
 * are deliberately not logged - an option value can be a path or a pattern,
 * and this line goes to the job log a user shares.
 */
    public function testTheOverrideKeysAreAnnouncedAndOnlyWhenThereAreAny(): void
    {
        $quiet = new SpyLogger();
        $this->runWith(['check_files' => true, 'enrich_leaves' => false], $quiet);
        $loud = array_values(array_filter(
            array_map(static fn(array $e): string => is_string($e['message']) ? $e['message'] : '', $quiet->entries),
            static fn(string $m): bool => str_contains($m, '--option overrides'),
        ));
        self::assertSame(['Applied --option overrides: check_files, enrich_leaves'], $loud);

        $silent = new SpyLogger();
        $this->runWith([], $silent);
        foreach ($silent->entries as $entry) {
            self::assertStringNotContainsString(
                '--option overrides',
                is_string($entry['message']) ? $entry['message'] : '',
                'a run with no overrides must not announce any',
            );
        }
    }

    /**
 * The job id reaches the environment, which is how everything the task spawns
 * finds the row it belongs to. Lose the putenv and a subprocess writes its
 * progress against job 0.
 */
    public function testTheCreatedJobIdIsPublishedToTheEnvironment(): void
    {
        $this->runWith([], new SpyLogger());

        self::assertSame('4242', getenv('TASK_JOB_ID'));
    }

    /**
 * The job payload always carries a preset_snapshots key. Drop it and
 * createJob() stores no snapshot column at all, so a CLI job's presets cannot
 * be reconstructed from its own row afterwards.
 */
    public function testTheJobPayloadAlwaysCarriesAPresetSnapshotsKey(): void
    {
        $payload = $this->capturedJobPayload([]);

        self::assertArrayHasKey('preset_snapshots', $payload);
        self::assertSame([], $payload['preset_snapshots']);
    }

    /**
 * A worker that reports failure makes the CLI call fail. Without the return
 * the executor falls through to its success line and `run.php` exits 0 on a
 * task that did not work.
 */
    public function testAWorkerFailureIsReportedAsAFailure(): void
    {
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('createJob')->willReturn(Result::successWithInt(7, 'job created', LogLevel::Debug)->withCategory('test'));

        $worker = self::createStub(TaskWorkerService::class);
        $worker->method('runJob')->willReturn(Result::runtimeFailure('the task blew up'));

        $executor = new SystemTaskCliExecutor(
            $jobs,
            $worker,
            new SpyLogger(),
            self::createStub(ResultHandler::class),
            new TaskRegistry(),
            new LaunchOptionSanitizer(new SpyLogger()),
            self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class),
        );

        self::assertTrue($executor->execute(TaskKeys::sync('plex'), ['/media'])->isFailure());
    }

    /**
 * An unexpected exception out of the worker finalizes the job as failed
 * rather than leaving it 'running' forever, and surfaces as a failure.
 */
    public function testAnUnexpectedExceptionMarksTheJobFinishedAndFails(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->method('createJob')->willReturn(Result::successWithInt(7, 'job created', LogLevel::Debug)->withCategory('test'));
        $jobs->expects($this->once())
            ->method('markFinished')
            ->with(7, 'failed', 'boom')
            ->willReturn(Result::success());

        $worker = self::createStub(TaskWorkerService::class);
        $worker->method('runJob')->willThrowException(new \RuntimeException('boom'));

        $executor = new SystemTaskCliExecutor(
            $jobs,
            $worker,
            new SpyLogger(),
            self::createStub(ResultHandler::class),
            new TaskRegistry(),
            new LaunchOptionSanitizer(new SpyLogger()),
            self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class),
        );

        $result = $executor->execute(TaskKeys::sync('plex'), ['/media']);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('boom', $result->getMessage());
    }

    /**
 * @param array<string, mixed> $overrides
 */
    private function runWith(array $overrides, SpyLogger $logger): void
    {
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('createJob')->willReturn(Result::successWithInt(4242, 'job created', LogLevel::Debug)->withCategory('test'));

        $worker = self::createStub(TaskWorkerService::class);
        $worker->method('runJob')->willReturn(Result::success('ran', LogLevel::Debug)->withCategory('test'));

        $executor = new SystemTaskCliExecutor(
            $jobs,
            $worker,
            $logger,
            self::createStub(ResultHandler::class),
            new TaskRegistry(),
            new LaunchOptionSanitizer($logger),
            self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class),
        );

        self::assertTrue($executor->execute(TaskKeys::sync('plex'), ['/media'], $overrides)->isSuccess());
    }

    /**
 * `--option connection_ids=3` reaches the job as the list `["3"]`. Stored as the scalar
 * the argument parser gives, the reconcile task reads no ids and syncs every connection.
 */
    public function testAScalarConnectionIdReachesTheJobAsAList(): void
    {
        $overrides = (new TaskOptionArgParser())->parse(['connection_ids=3']);
        self::assertSame(['connection_ids' => 3], $overrides, 'the parser hands the executor a scalar');

        $payload = $this->capturedJobPayload($overrides, TaskKeys::of(SyncTitleTagsSystemTask::class));

        self::assertSame(['3'], self::option($payload, 'connection_ids'));
    }

    /** A list option given one id still parses to a list, by its declared type. */
    public function testADeclaredListOptionParsesToAList(): void
    {
        $definition = (new TaskRegistry())->forClass(SyncTitleTagsSystemTask::class);
        self::assertNotNull($definition);

        $overrides = (new TaskOptionArgParser())->parse(['connection_ids=3,4'], LaunchOptionSanitizer::valueShapes($definition));

        self::assertSame(['connection_ids' => ['3', '4']], $overrides);
        self::assertSame(['3', '4'], self::option($this->capturedJobPayload($overrides, $definition->getKey()), 'connection_ids'));
    }

    /**
     * The records of Clean Up After Media Manager Upgrades are a text option holding JSON. Read as a list they
     * reached the task as an array, and it refused the run for having no records.
     */
    public function testATextOptionHoldingJsonReachesTheJobAsWritten(): void
    {
        $definition = (new TaskRegistry())->forClass(CleanUpAfterUpgradesSystemTask::class);
        self::assertNotNull($definition);
        $records = '[{"type":"radarr","file":"/films/A/a.mkv","title":"/films/A","upgrade":"/films/A/b.mkv"}]';

        $overrides = (new TaskOptionArgParser())->parse(['upgrades_json=' . $records], LaunchOptionSanitizer::valueShapes($definition));

        self::assertSame(['upgrades_json' => $records], $overrides);
        $options = $this->capturedJobPayload($overrides, $definition->getKey())['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame($records, $options['upgrades_json'] ?? null);
    }

    public function testAnUndeclaredOptionIsDroppedBeforeTheJobIsCreated(): void
    {
        $payload = $this->capturedJobPayload(
            ['connection_ids' => 3, 'not_an_option' => 'x'],
            TaskKeys::of(SyncTitleTagsSystemTask::class),
        );

        self::assertSame(['3'], self::option($payload, 'connection_ids'));
        self::assertIsArray($payload['options'] ?? null);
        self::assertArrayNotHasKey('not_an_option', $payload['options']);
    }

    /** The drop is logged, and the applied-overrides line names only what survived. */
    public function testTheDropIsLoggedAndTheAppliedLineNamesOnlyTheKeptKeys(): void
    {
        $logger = new SpyLogger();
        $this->runWith(['check_files' => true, 'not_an_option' => 1], $logger);

        $messages = array_map(
            static fn(array $e): string => is_string($e['message']) ? $e['message'] : '',
            $logger->entries,
        );
        self::assertContains('Dropping option "not_an_option": task Get Latest from All Plex Libraries does not declare it.', $messages);
        self::assertContains('Applied --option overrides: check_files', $messages);
    }

    /** A checkbox given the string "1" reaches the job as a real bool. */
    public function testACheckboxValueIsCoercedToABool(): void
    {
        $payload = $this->capturedJobPayload(['check_files' => '1']);

        self::assertTrue(self::option($payload, 'check_files'));
    }

    public function testAnUnknownTaskFailsWithoutCreatingAJob(): void
    {
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($this->never())->method('createJob');

        $executor = new SystemTaskCliExecutor(
            $jobs,
            self::createStub(TaskWorkerService::class),
            new SpyLogger(),
            self::createStub(ResultHandler::class),
            new TaskRegistry(),
            new LaunchOptionSanitizer(new SpyLogger()),
            self::createStub(\App\Tasks\Execution\ExecutableTaskFactory::class),
        );

        self::assertTrue($executor->execute('system-no-such-task', ['/media'])->isFailure());
    }

    /** The rest of the job payload must be unchanged by the new key. */
    public function testTheOtherJobFieldsAreStillPassedThrough(): void
    {
        $payload = $this->capturedJobPayload(['check_files' => true]);

        self::assertSame(TaskKeys::sync('plex'), $payload['task_key'] ?? null);
        self::assertSame('starting', $payload['status'] ?? null);
        self::assertSame(['/media'], $payload['target_paths'] ?? null);
        self::assertSame('cli', $payload['trigger_source'] ?? null);
    }
}
