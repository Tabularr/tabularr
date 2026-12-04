<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogOrigin;
use App\Tasks\Execution\TaskWorkerLauncher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which group Settings → Logs files a log under, read from the file's name. */
final class LogOriginTest extends TestCase
{
    /** The system tasks' log names, as the caller passes them from the task registry. */
    private const array SYSTEM_TASK_LOG_NAMES = ['library-scan.log', 'database-optimize.log'];

    #[DataProvider('names')]
    public function testALogIsGroupedByWhatWroteIt(string $name, LogOrigin $expected): void
    {
        self::assertSame($expected, LogOrigin::fromName($name, 'app.log', self::SYSTEM_TASK_LOG_NAMES));
    }

    /** A task log is a system task's only when the caller names it, since a handle carries no scope. */
    public function testATaskLogTheCallerDoesNotNameIsAUserTasks(): void
    {
        self::assertSame(LogOrigin::UserTask, LogOrigin::fromName('database-optimize.log'));
    }

    /** @return array<string, array{string, LogOrigin}> */
    public static function names(): array
    {
        return [
            'main log'               => ['app.log', LogOrigin::Application],
            'web process'            => ['index.log', LogOrigin::Application],
            'task worker'            => ['task-worker.log', LogOrigin::Application],
            'task worker archive'    => ['task-worker.log.20261019-010901.gz', LogOrigin::Application],
            'background runner'      => ['background-runner.log', LogOrigin::Application],
            'migration runner'       => ['migrate.log', LogOrigin::Application],
            'database errors'        => ['database_errors.log', LogOrigin::Application],
            'command errors'         => ['command_errors.log', LogOrigin::Application],
            'notification worker'    => ['notification-worker.log', LogOrigin::Application],
            'system task'            => ['library-scan.log', LogOrigin::SystemTask],
            'system task archive'    => ['library-scan.log.20261019-010901.gz', LogOrigin::SystemTask],
            'user task'              => ['remove-subtitles-in-other-languages.log', LogOrigin::UserTask],
        ];
    }

    /** The task worker's log is the name its launcher gives it. */
    public function testTheTaskWorkersLogIsAnApplicationLog(): void
    {
        self::assertSame(LogOrigin::Application, LogOrigin::fromName(TaskWorkerLauncher::SCRIPT_NAME . '.log'));
    }

    /**
     * Every `bin/` entry point writes `{script}.log`, so a script missing from the list files
     * its own log under User Tasks.
     */
    public function testEveryEntryPointsLogIsAnApplicationLog(): void
    {
        $scripts = glob(dirname(__DIR__, 4) . '/bin/*.php') ?: [];
        $expected = [];
        foreach ($scripts as $script) {
            $name = basename($script, '.php');
            if (!str_starts_with($name, '_')) {
                $expected[] = $name . '.log';
            }
        }
        self::assertNotSame([], $expected);
        self::assertSame([], array_values(array_diff($expected, LogOrigin::APPLICATION_NAMES)));
    }

    public function testARenamedMainLogIsStillAnApplicationLog(): void
    {
        self::assertSame(LogOrigin::Application, LogOrigin::fromName('media.log', 'media.log'));
        self::assertSame(LogOrigin::UserTask, LogOrigin::fromName('media.log'));
    }
}
