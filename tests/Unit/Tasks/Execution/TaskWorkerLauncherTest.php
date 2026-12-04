<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\AppDataRoot;
use App\Core\Logging\ConsoleOutput;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Execution\TaskWorkerService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The environment a detached task worker is spawned with, which both platform branches of
 * {@see TaskWorkerLauncher::launch()} take from one place.
 */
final class TaskWorkerLauncherTest extends TestCase
{
    private const array FORWARDED = [
        'TABULARR_DB_PATH',
        AppDataRoot::ENV_VAR,
        'MERCURE_HUB_URL',
        'MERCURE_JWT',
        'MERCURE_PUBLISHER_JWT_KEY',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::FORWARDED as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /** @return array<string, string> */
    private static function spawnEnv(): array
    {
        /** @var array<string, string> */
        return (new ReflectionMethod(TaskWorkerLauncher::class, 'spawnEnv'))->invoke(null);
    }

    /**
     * The worker names its log `task-worker.log` and tags its lines `task-worker`, so its
     * lifecycle lines are not mistaken for the web process's.
     */
    public function testTheWorkerIsNamedTaskWorker(): void
    {
        self::assertSame('task-worker', TaskWorkerLauncher::SCRIPT_NAME);
        self::assertSame(TaskWorkerLauncher::SCRIPT_NAME, self::spawnEnv()['TASK_SCRIPT_NAME'] ?? null);
    }

    /** The worker script's file is the name plus `.php`, so the two cannot drift apart. */
    public function testTheNameMatchesTheWorkerScript(): void
    {
        self::assertFileExists(dirname(__DIR__, 4) . '/bin/' . TaskWorkerLauncher::SCRIPT_NAME . '.php');
    }

    /**
     * Both platform branches spawn with the shared environment. A branch that builds its
     * own would lose the name, or a forward, on that platform alone.
     */
    public function testBothPlatformBranchesSpawnWithTheSharedEnvironment(): void
    {
        $launch = new ReflectionMethod(TaskWorkerLauncher::class, 'launch');
        $file = $launch->getFileName();
        self::assertIsString($file);
        $lines = file($file);
        self::assertIsArray($lines);

        $body = implode('', array_slice($lines, $launch->getStartLine() - 1, $launch->getEndLine() - $launch->getStartLine() + 1));

        self::assertSame(2, substr_count($body, 'self::spawnEnv()'));
        self::assertStringNotContainsString('TASK_SCRIPT_NAME', $body);
    }

    /**
     * The POSIX branch starts the worker in a session of its own. Without it a worker that
     * another worker starts sits in the starter's session until its boot ends, and a stop of
     * the starter's run in that second ends it too.
     */
    public function testThePosixBranchStartsTheWorkerInASessionOfItsOwn(): void
    {
        $launch = new ReflectionMethod(TaskWorkerLauncher::class, 'launch');
        $file = $launch->getFileName();
        self::assertIsString($file);
        $lines = file($file);
        self::assertIsArray($lines);
        $body = implode('', array_slice($lines, $launch->getStartLine() - 1, $launch->getEndLine() - $launch->getStartLine() + 1));

        self::assertMatchesRegularExpression('/ProcessUtils::detachedShellCommand\([^;]*ownSession: true\)/', $body);
    }

    public function testTheConsoleStreamIsSilencedForADetachedWorker(): void
    {
        self::assertSame('1', self::spawnEnv()[ConsoleOutput::ENV_VAR] ?? null);
    }

    /**
     * A task can launch another while it runs, and its worker starts with the run's variables
     * blank, so it does not boot as the running job's child and write into that job's logs.
     */
    public function testAWorkerLaunchedDuringARunStartsWithTheRunsVariablesBlank(): void
    {
        $this->savedEnv['TASK_JOB_ID'] = getenv('TASK_JOB_ID');
        putenv('TASK_JOB_ID=45806');

        $env = self::spawnEnv();

        foreach (TaskWorkerService::RUN_ENVIRONMENT as $name) {
            self::assertSame('', $env[$name] ?? null, $name . ' is set blank');
        }
        self::assertSame(0, (int) $env['TASK_JOB_ID'], 'a blank job id reads as no job');
    }

    public function testOnlyNonEmptyValuesAreForwarded(): void
    {
        putenv('TABULARR_DB_PATH=   ');
        putenv(AppDataRoot::ENV_VAR . '=/var/lib/tabularr');

        $env = self::spawnEnv();

        self::assertArrayNotHasKey('TABULARR_DB_PATH', $env);
        self::assertSame('/var/lib/tabularr', $env[AppDataRoot::ENV_VAR] ?? null);
    }

    /** A minted JWT is forwarded alone, and the publisher key is not handed out beside it. */
    public function testAJwtTakesThePlaceOfThePublisherKey(): void
    {
        putenv('MERCURE_JWT=minted');
        putenv('MERCURE_PUBLISHER_JWT_KEY=secret');

        $env = self::spawnEnv();

        self::assertSame('minted', $env['MERCURE_JWT'] ?? null);
        self::assertArrayNotHasKey('MERCURE_PUBLISHER_JWT_KEY', $env);
    }

    /** Without a JWT, the publisher key goes out under the name a child reads. */
    public function testThePublisherKeyIsForwarded(): void
    {
        putenv('MERCURE_PUBLISHER_JWT_KEY=secret');

        $env = self::spawnEnv();

        self::assertSame('secret', $env['MERCURE_PUBLISHER_JWT_KEY'] ?? null);
    }
}
