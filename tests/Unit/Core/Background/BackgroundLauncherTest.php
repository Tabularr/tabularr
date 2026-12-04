<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\AppDataRoot;
use App\Core\Background\BackgroundLauncher;
use App\Core\Logging\ConsoleOutput;
use App\Core\Process\ServerProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Logging\SpyLogger;

/**
 * Fences {@see BackgroundLauncher}'s environment hand-off.
 *
 * `launch()` itself spawns a detached background process, so it is not called here.
 * What is fenced is the variable set it forwards, because that is the part that breaks
 * silently and expensively: the runner is detached, so it does NOT inherit the parent's
 * environment. Any variable missing from this list is simply absent in the child, which
 * then resolves a *different* data root and a different database. And keeps running.
 * It schedules happily, enqueues scans happily, and writes them into a database nobody
 * is reading. Nothing errors; the library just stops updating.
 *
 * The same list is also what the task workers the runner later launches inherit, so one
 * missing entry propagates down the whole chain.
 */
final class BackgroundLauncherTest extends TestCase
{
    /** Variables saved in setUp and restored in tearDown, so the suite is unaffected. */
    private const array MANAGED = [
        'TABULARR_DB_PATH',
        'MERCURE_HUB_URL',
        'MERCURE_JWT',
        'MERCURE_PUBLISHER_JWT_KEY',
    ];

    /** @var array<string, string|false> */
    private array $saved = [];

    private BackgroundLauncher $launcher;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->managedNames() as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $this->launcher = new BackgroundLauncher(new SpyLogger());
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            if ($value === false) {
                putenv($name);
                continue;
            }
            putenv($name . '=' . $value);
        }
        parent::tearDown();
    }

    /**
     * The whole set, forwarded when all are present. This is the regression fence: add
     * a variable the watcher needs and forget it here, or drop one during a refactor,
     * and the child silently resolves different infrastructure.
     */
    public function testEveryVariableTheDetachedChildNeedsIsForwarded(): void
    {
        foreach ($this->managedNames() as $name) {
            putenv($name . '=value-for-' . $name);
        }

        self::assertEqualsCanonicalizing(
            [...$this->managedNames(), ConsoleOutput::ENV_VAR],
            array_keys($this->passthroughEnv()),
        );
    }

    /**
     * The data root specifically. A detached child with no TABULARR_DATA_DIR falls back to
     * `<app>/data`, creates its own empty database on first boot, and watches a
     * library with zero rows in it. The exact failure the data-root doc warns about.
     */
    public function testTheDataRootVariableIsForwarded(): void
    {
        putenv(AppDataRoot::ENV_VAR . '=C:/somewhere/data');

        self::assertSame(
            ['C:/somewhere/data'],
            array_values(array_intersect_key(
                $this->passthroughEnv(),
                [AppDataRoot::ENV_VAR => true],
            )),
            'Without the data root the child boots a fresh empty database of its own.',
        );
    }

    /** Unset variables are omitted rather than forwarded as empty strings. */
    public function testUnsetVariablesAreOmittedEntirely(): void
    {
        putenv('TABULARR_DB_PATH=/data/media.db');

        $env = $this->passthroughEnv();

        // ConsoleOutput::ENV_VAR is not a passthrough. It is set to a literal on every
        // detached spawn, so it is present regardless of this process's environment.
        self::assertSame(
            ['TABULARR_DB_PATH' => '/data/media.db', ConsoleOutput::ENV_VAR => '1'],
            $env,
        );
    }

    /**
     * An empty or whitespace-only value is dropped, not passed through. Forwarding
     * `MERCURE_HUB_URL=` would override a value the child could otherwise resolve for
     * itself, turning a missing setting into an actively wrong one.
     */
    public function testBlankAndWhitespaceOnlyValuesAreDropped(): void
    {
        putenv('TABULARR_DB_PATH=/data/media.db');
        putenv('MERCURE_HUB_URL=');
        putenv('MERCURE_JWT=   ');

        $env = $this->passthroughEnv();

        self::assertArrayHasKey('TABULARR_DB_PATH', $env);
        self::assertArrayNotHasKey('MERCURE_HUB_URL', $env);
        self::assertArrayNotHasKey('MERCURE_JWT', $env, 'Whitespace-only is not a value.');
    }

    /** Values are forwarded verbatim. Trimmed of surrounding space, never re-encoded. */
    public function testValuesAreForwardedVerbatimApartFromSurroundingWhitespace(): void
    {
        putenv('MERCURE_JWT=  eyJhbGciOiJIUzI1NiJ9.abc  ');

        self::assertSame('eyJhbGciOiJIUzI1NiJ9.abc', $this->passthroughEnv()['MERCURE_JWT'] ?? null);
    }

    /**
     * With nothing set, nothing is FORWARDED. No empty-valued placeholders. The console
     * silencer remains, because it describes how the child is being started rather than
     * anything about this process's environment.
     */
    public function testNothingSetForwardsNothing(): void
    {
        self::assertSame([ConsoleOutput::ENV_VAR => '1'], $this->passthroughEnv());
    }

    /**
     * The detached child must never inherit an audible console. Its stdout is a log file
     * that nothing rotates, and leaving it audible is what grew worker-bootstrap.log to
     * 321 MB of successfully-completed jobs on a production server.
     */
    public function testTheDetachedChildIsAlwaysSilenced(): void
    {
        self::assertSame('1', $this->passthroughEnv()[ConsoleOutput::ENV_VAR] ?? null);
    }

    /**
     * The MERCURE_* reads are deliberately written out one per line rather than looped
     * over a variable, so `NoMercureEnvAccessRule` can see them and this class can be
     * allowlisted as a subprocess hand-off point. A refactor to a loop would pass every
     * test above while defeating that PHPStan rule, so the shape is pinned here too.
     */
    public function testTheMercureReadsStayLiteralSoTheStaticRuleCanSeeThem(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 4) . '/src/Core/Background/BackgroundLauncher.php',
        );
        self::assertIsString($source);

        foreach (['MERCURE_HUB_URL', 'MERCURE_JWT', 'MERCURE_PUBLISHER_JWT_KEY'] as $name) {
            self::assertStringContainsString(
                "getenv('" . $name . "')",
                $source,
                $name . ' must be read literally — a loop would hide it from NoMercureEnvAccessRule.',
            );
        }
    }

    //  The lease-token hand-off

    /**
     *  The token the supervisor claimed the lease under must reach the child's
     * environment, because that hand-off is the only thing that makes holding the claim
     * across the spawn survivable.
     *
     * Both ends of it are fenced elsewhere. The supervisor passes a token
     * ({@see \Tests\Unit\Core\Background\BackgroundSupervisorTest}) and the runner adopts
     * one ({@see BackgroundRunnerTest}). And neither notices if this middle step drops
     * it. The failure then is permanent and completely silent: the supervisor holds a
     * fresh heartbeat, the child mints a token of its own, loses every acquire attempt
     * against that heartbeat, and exits 0 saying another runner holds the lease. Nothing
     * is ever wrong in the log; there is simply no background tier, one staleness window
     * after another, forever.
     */
    public function testTheLeaseTokenIsHandedToTheChildThroughItsEnvironment(): void
    {
        $env = $this->spawnEnv('supervisor-0123456789abcdef');

        self::assertSame(
            'supervisor-0123456789abcdef',
            $env[BackgroundLauncher::LEASE_TOKEN_ENV] ?? null,
            'Without this the child cannot adopt the claim the supervisor is still holding.',
        );
    }

    /** A hand-started launch carries no token, and must not invent an empty one. */
    public function testNoTokenIsForwardedWhenTheCallerHasNone(): void
    {
        self::assertArrayNotHasKey(BackgroundLauncher::LEASE_TOKEN_ENV, $this->spawnEnv(null));
        self::assertArrayNotHasKey(BackgroundLauncher::LEASE_TOKEN_ENV, $this->spawnEnv(''));
    }

    /** The token is added to the passthrough set, never in place of it. */
    public function testHandingOverATokenDoesNotDisplaceThePassthroughEnvironment(): void
    {
        putenv(AppDataRoot::ENV_VAR . '=C:/somewhere/data');

        $env = $this->spawnEnv('supervisor-abc');

        self::assertSame('C:/somewhere/data', $env[AppDataRoot::ENV_VAR] ?? null);
        self::assertSame('supervisor-abc', $env[BackgroundLauncher::LEASE_TOKEN_ENV] ?? null);
    }

    /** The server rides beside the token, so the runner can end when that server has ended. */
    public function testTheServerIsHandedToTheChildThroughItsEnvironment(): void
    {
        $env = $this->spawnEnv('supervisor-abc', new ServerProcess(4242, 'boot:17'));

        self::assertSame('4242', $env[ServerProcess::PID_ENV] ?? null);
        self::assertSame('boot:17', $env[ServerProcess::START_MARK_ENV] ?? null);
        self::assertSame('supervisor-abc', $env[BackgroundLauncher::LEASE_TOKEN_ENV] ?? null);
    }

    /** A launch of no server hands over none. */
    /**
     * A Windows runner writes its log unless another runner may hold it: after a takeover,
     * or when the log cannot be opened, its output goes to NUL.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('windowsLogCases')]
    public function testAWindowsRunnerBesideALiveOneWritesToNul(bool $replacesALiveRunner, bool $canAppend, string $expected): void
    {
        $probed = [];
        $logFile = BackgroundLauncher::windowsLogFile('C:/data/runtime/background/background-runner.log', $replacesALiveRunner, static function (string $path) use ($canAppend, &$probed): bool {
            $probed[] = $path;

            return $canAppend;
        });

        self::assertSame($expected, $logFile);
        self::assertContains($probed, [[], ['C:/data/runtime/background/background-runner.log']]);
    }

    /** @return array<string, array{0: bool, 1: bool, 2: string}> */
    public static function windowsLogCases(): array
    {
        return [
            'no live runner, log free'   => [false, true, 'C:/data/runtime/background/background-runner.log'],
            'no live runner, log held'   => [false, false, 'NUL'],
            'after a takeover, log free' => [true, true, 'NUL'],
            'after a takeover, log held' => [true, false, 'NUL'],
        ];
    }

    public function testNoServerIsForwardedWhenTheCallerHasNone(): void
    {
        self::assertArrayNotHasKey(ServerProcess::PID_ENV, $this->spawnEnv('supervisor-abc'));
    }

    //  Helpers

    /** @return array<string, string> */
    private function spawnEnv(?string $leaseToken, ?ServerProcess $server = null): array
    {
        $method = new ReflectionMethod(BackgroundLauncher::class, 'spawnEnv');
        $env = $method->invoke($this->launcher, $leaseToken, $server);
        self::assertIsArray($env);

        /** @var array<string, string> $env */
        return $env;
    }

    /** @return list<string> */
    private function managedNames(): array
    {
        return [...self::MANAGED, AppDataRoot::ENV_VAR];
    }

    /** @return array<string, string> */
    private function passthroughEnv(): array
    {
        $method = new ReflectionMethod(BackgroundLauncher::class, 'passthroughEnv');
        $env = $method->invoke($this->launcher);
        self::assertIsArray($env);

        /** @var array<string, string> $env */
        return $env;
    }
}
