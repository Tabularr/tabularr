<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\ImportEntry;
use App\Tasks\Plans\ImportPlan;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\ImportLauncher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * How an import waits for a source still being written. A launch holds the job back while a
 * source is busy, and a run that deferred a file queues it again, each time a little later,
 * until the import has waited {@see ImportLauncher::GIVE_UP_AFTER_SECONDS}.
 */
final class ImportLauncherTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('importlauncher');
    }

    public function testSettledSourcesLaunchAtOnce(): void
    {
        $src = $this->makeFile('a.mkv', time() - 600);

        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launchDelayed');
        $taskHandler->expects(self::once())->method('launch')
            ->with(self::callback(static fn(array $input): bool => is_array($input['plan'])
                && !isset($input['plan']['waiting_since'])
                && $input['task_key'] === TaskKeys::of(ImportFiles::class)))
            ->willReturn(Result::successWithArray(['job_id' => 3, 'status' => 'starting']));

        $result = $this->launcher($taskHandler, self::freeInspector())->launch($this->rawPlan([$src]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue()['waiting']);
        self::assertSame('', $result->getValue()['starts_after']);
        self::assertSame(3, $result->getValue()['job']['job_id']);
    }

    public function testABusySourceHoldsTheWholeImportUntilItSettles(): void
    {
        $now = time();
        $busy = $this->makeFile('busy.mkv', $now - 30);
        $settled = $this->makeFile('settled.mkv', $now - 600);

        $captured = null;
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launch');
        $taskHandler->expects(self::once())->method('launchDelayed')
            ->willReturnCallback(function (array $input, int $delay) use (&$captured): Result {
                $captured = ['input' => $input, 'delay' => $delay];

                return Result::successWithArray(['job_id' => 4, 'status' => 'queued', 'not_before' => '2026-11-09 12:01:32']);
            });

        $result = $this->launcher($taskHandler, self::busyInspector([$busy]))
            ->launch($this->rawPlan([$busy, $settled]), $now);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $result->getValue()['waiting']);
        self::assertSame('2026-11-09 12:01:32', $result->getValue()['starts_after']);
        self::assertIsArray($captured);
        // Modified 30 s ago, so 90 s are left of the window, plus the margin.
        self::assertSame(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS - 30 + 2, $captured['delay']);
        $plan = $captured['input']['plan'];
        self::assertIsArray($plan);
        self::assertIsArray($plan['entries']);
        self::assertCount(2, $plan['entries'], 'The settled file waits with the busy one, as one import.');
        self::assertSame($now, $plan['waiting_since']);
        self::assertSame(0, $plan['wait_round']);
        /** @var array<string, mixed> $plan */
        self::assertTrue(ImportPlan::fromArray($plan)->isSuccess());
    }

    /** With the check off the run would not defer the file, so the launch does not wait. */
    public function testTheCheckTurnedOffLaunchesAtOnce(): void
    {
        $src = $this->makeFile('a.mkv', time());

        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launchDelayed');
        $taskHandler->expects(self::once())->method('launch')
            ->willReturn(Result::successWithArray(['job_id' => 5]));

        $result = $this->launcher($taskHandler, self::busyInspector([$src]), checkFileUse: false)
            ->launch($this->rawPlan([$src]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(0, $result->getValue()['waiting']);
    }

    public function testADeferredEntryIsQueuedAgainInTheNextRound(): void
    {
        $now = time();
        $src = $this->makeFile('a.mkv', $now - 5);
        $plan = $this->plan([$src], ['waiting_since' => $now - 300, 'wait_round' => 2]);

        $captured = null;
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::once())->method('launchDelayed')
            ->willReturnCallback(function (array $input, int $delay) use (&$captured): Result {
                $captured = ['input' => $input, 'delay' => $delay];

                return Result::successWithArray(['job_id' => 6, 'not_before' => 'later']);
            });

        $result = $this->launcher($taskHandler, self::freeInspector())
            ->queueDeferred($plan, $plan->entries(), ['check_file_use' => true], $now);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertIsArray($captured);
        self::assertSame(['check_file_use' => true], $captured['input']['options']);
        $plan = $captured['input']['plan'];
        self::assertIsArray($plan);
        self::assertSame($now - 300, $plan['waiting_since'], 'The wait keeps its start.');
        self::assertSame(3, $plan['wait_round']);
        // Round 3 waits at least four windows.
        self::assertSame(SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS * 4 + 2, $captured['delay']);
    }

    public function testAnImportStopsWaitingAfterTheLimit(): void
    {
        $now = time();
        $src = $this->makeFile('a.mkv', $now);
        $plan = $this->plan([$src], ['waiting_since' => $now - ImportLauncher::GIVE_UP_AFTER_SECONDS, 'wait_round' => 14]);

        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launchDelayed');

        $result = $this->launcher($taskHandler, self::freeInspector())
            ->queueDeferred($plan, $plan->entries(), [], $now);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Stopped waiting after 6 hours', $result->getMessage());
        self::assertStringContainsString($src, $result->getMessage(), 'The message names the file left behind.');
    }

    /** @return array<string, array{int, int, int}> age in seconds, round, expected wait */
    public static function waits(): array
    {
        $window = SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS;

        return [
            'just written, at launch'       => [0, 0, $window + 2],
            'half the window, at launch'    => [60, 0, $window - 60 + 2],
            'settled but busy, at launch'   => [600, 0, $window + 2],
            'just written, first deferral'  => [0, 1, $window + 2],
            'settled, second deferral'      => [600, 2, $window * 2 + 2],
            'late round hits the ceiling'   => [0, 9, ImportLauncher::WAIT_STEP_CEILING_SECONDS + 2],
            'huge round stays at the ceiling' => [0, 400, ImportLauncher::WAIT_STEP_CEILING_SECONDS + 2],
        ];
    }

    #[DataProvider('waits')]
    public function testTheWaitFollowsTheFileAndTheRound(int $age, int $round, int $expected): void
    {
        $now = time();
        $src = $this->makeFile('a.mkv', $now - $age);

        self::assertSame($expected, ImportLauncher::waitFor([new ImportEntry($src, $src . '.out')], $round, $now));
    }

    private function launcher(TaskHandler $taskHandler, FileUseInspector $inspector, bool $checkFileUse = true): ImportLauncher
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnMap([['tasks.default_check_file_use', $checkFileUse]]);

        return new ImportLauncher($taskHandler, new TaskRegistry(), $inspector, $config, self::createStub(ResultHandler::class));
    }

    private static function freeInspector(): FileUseInspector
    {
        return new FileUseInspector([]);
    }

    /** @param list<string> $busyPaths */
    private static function busyInspector(array $busyPaths): FileUseInspector
    {
        return new FileUseInspector([new class ($busyPaths) implements FileUseProbe {
            /** @param list<string> $busyPaths */
            public function __construct(private readonly array $busyPaths) {}

            public function probe(string $path): FileUseVerdict
            {
                return in_array($path, $this->busyPaths, true)
                    ? FileUseVerdict::inUse('test', 'modified just now', FileUseCause::RecentModification)
                    : FileUseVerdict::free('test');
            }
        }]);
    }

    /**
     * @param list<string>         $sources
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function rawPlan(array $sources, array $extra = []): array
    {
        return [
            'version'         => 1,
            'mode'            => ImportPlan::MODE_COPY,
            'destination_dir' => $this->tmp . '/lib',
            'entries'         => array_map(fn(string $s): array => ['path' => $s, 'new_path' => $this->tmp . '/lib/' . basename($s)], $sources),
        ] + $extra;
    }

    /**
     * @param list<string>         $sources
     * @param array<string, mixed> $extra
     */
    private function plan(array $sources, array $extra = []): ImportPlan
    {
        $plan = ImportPlan::fromArray($this->rawPlan($sources, $extra))->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);

        return $plan;
    }

    private function makeFile(string $name, int $mtime): string
    {
        $path = $this->tmp . '/drop/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'content');
        touch($path, $mtime);
        clearstatcache(true, $path);

        return $path;
    }
}
