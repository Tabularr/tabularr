<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Database\Migration\MigrationRunnerStartClaim;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * One start of the app launches one migration runner.
 *
 * One lab run logged six `Starting migration runner` lines from one process within
 * 21 ms, and five of those runners exited because another held the lock. The claim is what
 * the worker boots and requests of that window now meet first.
 */
final class MigrationRunnerStartClaimTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int WINDOW = 15;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('migration-runner-start-claim') . '/nested/runtime/'
            . MigrationRunnerStartClaim::FILE_NAME;
    }

    public function testTheFirstClaimStartsARunnerAndTheNextOnesInsideTheWindowDoNot(): void
    {
        $claim = new MigrationRunnerStartClaim($this->path, self::WINDOW);

        self::assertNull($claim->claim(1_000), 'Nothing was started, so this caller starts the runner.');
        self::assertSame(0, $claim->claim(1_000), 'A second caller in the same second must not start another.');
        self::assertSame(14, $claim->claim(1_014), 'The last second of the window still belongs to the first start.');
    }

    public function testAStartOlderThanTheWindowIsReplaced(): void
    {
        $claim = new MigrationRunnerStartClaim($this->path, self::WINDOW);
        self::assertNull($claim->claim(1_000));

        self::assertNull(
            $claim->claim(1_015),
            'A runner that never took the lock within the window died, and the next caller replaces it.',
        );
        self::assertSame(1, $claim->claim(1_016), 'The replacement is the new start the window counts from.');
    }

    public function testEveryInstanceReadsTheSameRecord(): void
    {
        self::assertNull((new MigrationRunnerStartClaim($this->path, self::WINDOW))->claim(1_000));

        self::assertSame(
            3,
            (new MigrationRunnerStartClaim($this->path, self::WINDOW))->claim(1_003),
            'Two worker threads hold two instances, and the record has to be the file rather than the object.',
        );
    }

    public function testAClockThatSteppedBackwardsDoesNotHoldTheStartForever(): void
    {
        $claim = new MigrationRunnerStartClaim($this->path, self::WINDOW);
        self::assertNull($claim->claim(5_000));

        self::assertNull($claim->claim(4_000), 'A record from the future proves nothing about a runner.');
    }

    public function testAnUnreadableRecordIsReplaced(): void
    {
        mkdir(dirname($this->path), 0o777, true);
        file_put_contents($this->path, "not a time\n");

        self::assertNull((new MigrationRunnerStartClaim($this->path, self::WINDOW))->claim(1_000));
        self::assertSame(1, (new MigrationRunnerStartClaim($this->path, self::WINDOW))->claim(1_001), 'The new start is recorded.');
    }

    public function testARecordThatCannotBeWrittenStillLetsTheRunnerStart(): void
    {
        $blocker = $this->createTemporaryDirectory('migration-runner-start-claim-blocked') . '/file';
        file_put_contents($blocker, '');

        self::assertNull(
            (new MigrationRunnerStartClaim($blocker . '/' . MigrationRunnerStartClaim::FILE_NAME, self::WINDOW))->claim(1_000),
            'A broken runtime directory must not keep the migration from starting. The runner lock still admits one.',
        );
    }

    public function testTheDefaultClaimLivesInTheRuntimeDirectoryWithTheRegistryWindow(): void
    {
        $root = $this->createTemporaryDirectory('migration-runner-start-claim-default');
        $previous = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $root);
        AppDataRoot::resetForTests();
        try {
            $claim = MigrationRunnerStartClaim::atDefaultPath();
            self::assertSame(AppDataRoot::runtimeDir() . '/' . MigrationRunnerStartClaim::FILE_NAME, $claim->path());

            self::assertNull($claim->claim(1_000));
            self::assertSame(
                SettingsRegistry::MIGRATION_RUNNER_START_WINDOW_SECONDS - 1,
                $claim->claim(1_000 + SettingsRegistry::MIGRATION_RUNNER_START_WINDOW_SECONDS - 1),
            );
            self::assertNull($claim->claim(1_000 + SettingsRegistry::MIGRATION_RUNNER_START_WINDOW_SECONDS));
        } finally {
            putenv($previous === false ? 'TABULARR_DATA_DIR' : 'TABULARR_DATA_DIR=' . $previous);
            AppDataRoot::resetForTests();
        }
    }

    /**
     * The update was killed eight seconds after its runner started, and Tabularr starts again a second
     * later: the runner is gone, so the update goes on at once. The runner that replaces it keeps its claim
     * for the whole window, so one that ends each time it starts is not started by every request.
     */
    public function testAStartAfterAKilledRunnerGoesOnAtOnce(): void
    {
        $this->startedRunner('here');

        self::assertNull($this->claimWhoseRunnerIs(ProcessPresence::Gone, 'here')->claim(1_009));
        $this->claimWhoseRunnerIs(ProcessPresence::Gone, 'here')->startedAs(1_009, new ProcessIdentity(78, 'later'));
        self::assertSame(2, $this->claimWhoseRunnerIs(ProcessPresence::Gone, 'here')->claim(1_011));
        self::assertNull($this->claimWhoseRunnerIs(ProcessPresence::Gone, 'here')->claim(1_009 + self::WINDOW));
    }

    /** @return iterable<string, array{ProcessPresence, string}> What the runner reads as, and the place of the process that asks. */
    public static function runnersThatKeepTheClaim(): iterable
    {
        yield 'one that runs' => [ProcessPresence::Running, 'here'];
        yield 'one whose start mark cannot be read' => [ProcessPresence::Unconfirmed, 'here'];
        yield 'one in another container, whose pid names nothing here' => [ProcessPresence::Gone, 'here, in another container'];
        yield 'one on another computer' => [ProcessPresence::Gone, 'another computer'];
    }

    #[DataProvider('runnersThatKeepTheClaim')]
    public function testARunnerThatIsNotKnownToBeGoneKeepsTheClaim(ProcessPresence $presence, string $place): void
    {
        $this->startedRunner('here');

        self::assertSame(9, $this->claimWhoseRunnerIs($presence, $place)->claim(1_009));
    }

    /** Between the claim and the spawn no runner is recorded, so nothing says that it is gone. */
    public function testAClaimWithNoRunnerYetIsKept(): void
    {
        self::assertNull($this->claimWhoseRunnerIs(ProcessPresence::Gone, 'here')->claim(1_000));

        self::assertSame(1, $this->claimWhoseRunnerIs(ProcessPresence::Gone, 'here')->claim(1_001));
    }

    /** A process of its own that was killed reads as gone through the real probe, and this one reads as running. */
    public function testTheProcessTableAnswersForAKilledRunner(): void
    {
        $runner = new Process([PHP_BINARY, '-r', 'sleep(60);']);
        $runner->start();
        $identity = ProcessIdentity::of((int) $runner->getPid());
        $claim = new MigrationRunnerStartClaim($this->path, self::WINDOW);
        self::assertNull($claim->claim(1_000));
        $claim->startedAs(1_000, $identity);
        self::assertSame(1, $claim->claim(1_001), 'the runner runs');

        $runner->stop(0);

        self::assertNull($claim->claim(1_002));
    }

    private function startedRunner(string $place): void
    {
        $claim = $this->claimWhoseRunnerIs(ProcessPresence::Running, $place);
        self::assertNull($claim->claim(1_000));
        $claim->startedAs(1_000, new ProcessIdentity(77, 'mark'));
    }

    private function claimWhoseRunnerIs(ProcessPresence $presence, string $place): MigrationRunnerStartClaim
    {
        return new MigrationRunnerStartClaim($this->path, self::WINDOW, static fn(ProcessIdentity $runner): ProcessPresence => $presence, $place);
    }

    /**
     * Separate processes racing for the claim at once, as the worker boots of one start do.
     * Exactly one of them may start the runner.
     */
    public function testConcurrentCallersStartOneRunner(): void
    {
        $script = $this->createTemporaryDirectory('migration-runner-start-claim-race') . '/claim.php';
        file_put_contents($script, sprintf(
            "<?php\nrequire %s;\n\$go = %s;\nwhile (!is_file(\$go)) { usleep(1000); }\n"
            . "echo (new %s(%s, 15))->claim(2_000) === null ? 'started' : 'skipped';\n",
            var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true),
            var_export($this->path . '.go', true),
            '\\' . MigrationRunnerStartClaim::class,
            var_export($this->path, true),
        ));
        mkdir(dirname($this->path), 0o777, true);

        $children = [];
        for ($i = 0; $i < 6; $i++) {
            $child = new Process([PHP_BINARY, $script]);
            $child->setTimeout(60);
            $child->start();
            $children[] = $child;
        }
        file_put_contents($this->path . '.go', '');

        $outcomes = [];
        foreach ($children as $child) {
            $child->wait();
            self::assertSame(0, $child->getExitCode(), $child->getErrorOutput());
            $outcomes[] = $child->getOutput();
        }

        sort($outcomes);
        self::assertSame(['skipped', 'skipped', 'skipped', 'skipped', 'skipped', 'started'], $outcomes);
    }
}
