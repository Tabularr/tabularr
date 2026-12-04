<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Reading an OS-named environment variable without betting on its spelling.
 *
 * ️ The failure being guarded against cannot be reproduced from inside this suite.
 * PHPUnit runs on the CLI SAPI, which resolves `PATH` and `Path` interchangeably on
 * Windows; the FrankenPHP worker SAPI does not, and that is the only place the app broke.
 * So the rule is pinned through {@see ProcessEnvironment::lookup()}, where the environment
 * and the platform are arguments. A test that went through the real environment would
 * pass no matter what the class did, which is worse than no test at all.
 */
final class ProcessEnvironmentTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** What `proc_close()` reports for a child that died with STATUS_STACK_BUFFER_OVERRUN. */
    private const array STACK_BUFFER_OVERRUN = [-1073740791, 3221226505];

    #[Test]
    public function itReadsAVariableSpelledExactlyAsAsked(): void
    {
        self::assertSame(
            '/opt/bin',
            ProcessEnvironment::lookup('PATH', ['PATH' => '/opt/bin'], false),
        );
    }

    /**
     * The measured production failure: a Windows service inherits `Path` from the Service
     * Control Manager, the app asks for `PATH`, and the worker SAPI matches names exactly.
     */
    #[Test]
    public function itFindsAWindowsVariableTheOsSpelledDifferently(): void
    {
        self::assertSame(
            'C:\\Program Files\\MKVToolNix',
            ProcessEnvironment::lookup('PATH', ['Path' => 'C:\\Program Files\\MKVToolNix'], true),
        );
    }

    /**
     * On POSIX `path` and `PATH` are two variables, so answering one with the other would
     * be a fabrication rather than a repair. The gate is the platform, not the miss.
     */
    #[Test]
    public function itDoesNotFoldCaseOnAPlatformWhereNamesAreCaseSensitive(): void
    {
        self::assertNull(ProcessEnvironment::lookup('PATH', ['Path' => '/opt/bin'], false));
    }

    /** An exact match wins even when a differently-cased twin exists alongside it. */
    #[Test]
    public function itPrefersTheExactSpellingOverACaseFoldedOne(): void
    {
        self::assertSame(
            'exact',
            ProcessEnvironment::lookup('PATH', ['Path' => 'folded', 'PATH' => 'exact'], true),
        );
    }

    /**
     * Absent and empty are different answers. `''` is a real value. A PATH that was
     * explicitly cleared. And collapsing it to null would send `ToolLocator` down the
     * "no PATH at all" branch for a reason it did not have.
     */
    #[Test]
    public function itTellsAnAbsentVariableApartFromAnEmptyOne(): void
    {
        self::assertNull(ProcessEnvironment::lookup('PATH', [], true));
        self::assertSame('', ProcessEnvironment::lookup('PATH', ['PATH' => ''], true));
    }

    /**
     * An environment carrying a variable named with digits alone, such as `1`, reaches the
     * fallback loop as an int array key. The loop compares it as a string, so a later entry
     * still answers rather than the comparison raising a `TypeError`.
     */
    #[Test]
    public function itFoldsCaseOverAnEnvironmentThatCarriesAnIntegerKey(): void
    {
        $environment = [1 => 'one', 'Path' => 'C:\\Program Files\\MKVToolNix'];

        self::assertSame(
            'C:\\Program Files\\MKVToolNix',
            ProcessEnvironment::lookup('PATH', $environment, true),
        );
        self::assertSame('one', ProcessEnvironment::lookup('1', $environment, true));
    }

    /**
     * A name made of digits alone arrives as an int key, and `proc_open()` would write that
     * entry as its bare value, which Windows refuses for the whole block. It is left out.
     */
    #[Test]
    public function itLeavesADigitNamedVariableOutOfAChildsEnvironment(): void
    {
        $shaped = ProcessEnvironment::shapeForChild([231898101 => 'a:7:{...}', 'PATH' => 'C:\\bin']);

        self::assertSame(['PATH' => 'C:\\bin'], $shaped);
    }

    #[Test]
    public function itLetsAnOverrideReplaceAnInheritedVariableAndAddANewOne(): void
    {
        $shaped = ProcessEnvironment::shapeForChild(
            ['TABULARR_DATA_DIR' => 'C:\\old', 'PATH' => 'C:\\bin'],
            ['TABULARR_DATA_DIR' => 'C:\\new', 'SCRIPTS_SCOPE' => 'lane'],
        );

        self::assertSame(['TABULARR_DATA_DIR' => 'C:\\new', 'PATH' => 'C:\\bin', 'SCRIPTS_SCOPE' => 'lane'], $shaped);
    }

    /**
     * The end-to-end half, run for real: a digit-named variable in this process still lets a
     * child spawn with an explicit environment, and the child gets the override.
     */
    #[Test]
    public function itSpawnsAChildWhileThisProcessHoldsADigitNamedVariable(): void
    {
        $name = '231898101';
        putenv($name . '=digits-only-name');
        try {
            $environment = ProcessEnvironment::forChild(['SCRIPTS_CHILD_MARKER' => 'reached']);
            self::assertTrue($environment->isSuccess(), $environment->getMessage());
            $pipes = [];
            $process = @proc_open(
                [PHP_BINARY, '-r', 'echo getenv("SCRIPTS_CHILD_MARKER"), "|", var_export(getenv(' . var_export($name, true) . '), true);'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $environment->getValue(),
                ['bypass_shell' => true],
            );
            self::assertIsResource($process, 'The spawn failed: ' . (error_get_last()['message'] ?? ''));
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            self::assertSame('reached|false', $output);
        } finally {
            putenv($name);
        }
    }

    /**
     * The boundary measured on PHP 8.5.7 against a real spawn: with `SystemRoot` first, a
     * value of 32,735 characters in `B` spawned and 32,736 crashed the spawner.
     */
    #[Test]
    public function itRefusesTheFirstBlockThatWouldOverflowPhpsWindowsBuffer(): void
    {
        $fits = ['SystemRoot' => 'C:\\Windows', 'B' => str_repeat('a', 32_735)];
        $overflows = ['SystemRoot' => 'C:\\Windows', 'B' => str_repeat('a', 32_736)];

        $accepted = ProcessEnvironment::spawnableOn($fits, true);
        self::assertTrue($accepted->isSuccess(), $accepted->getMessage());
        self::assertSame($fits, $accepted->getValue());

        $refused = ProcessEnvironment::spawnableOn($overflows, true);
        self::assertTrue($refused->isCommandFailure());
        self::assertStringContainsString('would crash this process', $refused->getMessage());
        self::assertStringContainsString('largest variable is B with a 32,736-byte value', $refused->getMessage());
        self::assertStringContainsString('The environment is 32,761 bytes', $refused->getMessage());
    }

    /**
     * The room left is the whole buffer less every entry before, so a variable second in
     * line stops the copy once twice its entry and the 22-unit `SystemRoot` entry reach the
     * buffer's end.
     */
    #[Test]
    public function itRefusesTheFirstBlockWherePhpWouldStopCopyingAfterALaterVariable(): void
    {
        $block = static fn(int $length): array => [
            'SystemRoot' => 'C:\\Windows',
            'BIG' => str_repeat('a', $length),
            'PATH' => 'C:\\bin',
            'TABULARR_DATA_DIR' => 'C:\\data',
        ];

        $accepted = ProcessEnvironment::spawnableOn($block(16_363), true);
        self::assertTrue($accepted->isSuccess(), $accepted->getMessage());

        $refused = ProcessEnvironment::spawnableOn($block(16_364), true);
        self::assertTrue($refused->isCommandFailure());
        self::assertStringContainsString('leave out the 2 variables after BIG', $refused->getMessage());
    }

    /**
     * PHP stops copying once the entry it just copied would not fit in the room left, and
     * the child starts without everything after it.
     */
    #[Test]
    public function itRefusesABlockWherePhpWouldLeaveOutTheLaterVariables(): void
    {
        $result = ProcessEnvironment::spawnableOn(
            ['BIG_VAR' => str_repeat('a', 20_000), 'PATH' => 'C:\\bin', 'TABULARR_DATA_DIR' => 'C:\\data'],
            true,
        );

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('leave out the 2 variables after BIG_VAR', $result->getMessage());
        self::assertStringContainsString('largest variable is BIG_VAR with a 20,000-byte value', $result->getMessage());
    }

    /**
     * The limit counts the name as well as the value, so a longer name lowers it. Measured
     * beside `SystemRoot`, a 32,729-character `BIG_VAR` spawned and 32,730 crashed.
     */
    #[Test]
    public function itCountsTheNameOfTheVariableTowardTheLimit(): void
    {
        $value = str_repeat('a', 32_729);

        self::assertTrue(ProcessEnvironment::spawnableOn(['SystemRoot' => 'C:\\Windows', 'BIG_VAR' => $value], true)->isSuccess());
        self::assertTrue(ProcessEnvironment::spawnableOn(['SystemRoot' => 'C:\\Windows', 'BIG_VARS' => $value], true)->isFailure());
    }

    /** PHP writes no entry for an empty value, so an empty variable takes no room. */
    #[Test]
    public function itLeavesAVariableWithAnEmptyValueOutOfTheCount(): void
    {
        $result = ProcessEnvironment::spawnableOn(
            ['SystemRoot' => 'C:\\Windows', 'TABULARR_DB_PATH' => '', 'B' => str_repeat('a', 32_735)],
            true,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** The buffer is in PHP's Windows code, so another platform passes any block through. */
    #[Test]
    public function itPassesAnyBlockThroughOnAPlatformOtherThanWindows(): void
    {
        $environment = ['BIG_VAR' => str_repeat('a', 100_000), 'PATH' => '/usr/bin'];

        $result = ProcessEnvironment::spawnableOn($environment, false);

        self::assertTrue($result->isSuccess());
        self::assertSame($environment, $result->getValue());
    }

    /**
     * The rule against a real `proc_open()`, for a large variable followed by another one.
     *
     * At the largest size the rule accepts, the child receives both. One byte more is
     * refused, and a raw spawn of that block starts a child without the later variable.
     */
    #[Test]
    #[RequiresOperatingSystemFamily('Windows')]
    public function itAcceptsExactlyTheBlocksAWindowsChildReceivesWhole(): void
    {
        $largest = (int) $this->runSpawnHelper('largest', 0, 'before-marker')['output'];

        self::assertSame("spawned|'reached'|" . $largest, $this->runSpawnHelper('guarded', $largest, 'before-marker')['output']);

        $refused = $this->runSpawnHelper('guarded', $largest + 1, 'before-marker')['output'];
        self::assertStringStartsWith('refused|', $refused);
        self::assertStringContainsString('SCRIPTS_PADDING with a ' . number_format($largest + 1) . '-byte value', $refused);

        self::assertSame('spawned|false|' . ($largest + 1), $this->runSpawnHelper('raw', $largest + 1, 'before-marker')['output']);
    }

    /**
     * The rule against a real `proc_open()`, for a large variable at the end of the block.
     *
     * At the largest size the rule accepts, the child spawns. One byte more is refused, and a
     * raw spawn of that block kills the process that calls `proc_open()`.
     */
    #[Test]
    #[RequiresOperatingSystemFamily('Windows')]
    public function itRefusesTheFirstBlockThatCrashesARealWindowsSpawn(): void
    {
        $largest = (int) $this->runSpawnHelper('largest', 0, 'last')['output'];

        self::assertSame("spawned|'reached'|" . $largest, $this->runSpawnHelper('guarded', $largest, 'last')['output']);
        self::assertStringStartsWith('refused|', $this->runSpawnHelper('guarded', $largest + 1, 'last')['output']);

        $raw = $this->runSpawnHelper('raw', $largest + 1, 'last');
        self::assertContains($raw['exit'], self::STACK_BUFFER_OVERRUN, 'A raw spawn of the refused block did not crash: ' . $raw['output']);
        self::assertSame('', $raw['output']);
    }

    #[Test]
    public function itReadsTheRealEnvironmentThroughTheSameRule(): void
    {
        $name = 'SCRIPTS_PROCESS_ENVIRONMENT_TEST';
        putenv($name . '=probe-value');
        try {
            self::assertSame('probe-value', ProcessEnvironment::get($name));
        } finally {
            putenv($name);
        }

        self::assertNull(ProcessEnvironment::get('SCRIPTS_NO_SUCH_VARIABLE_EXISTS_HERE'));
    }

    /**
     * The whole point of the class is that there is one place to fix. A raw
     * `getenv('PATH')` reintroduced anywhere in `src/` is invisible on the development host. The CLI
     * suite passes, an interactive browser check passes, and only a service install breaks
     *. So the guard has to be a grep rather than a behavior.
     *
     * Only names the OS chose are listed. The app's own variables (`TABULARR_DATA_DIR`,
     * `APP_LAUNCH_ID`, `MERCURE_*`) are spelled by this project's own installers, so they
     * have no casing to disagree about and are deliberately not covered.
     */
    #[Test]
    public function noOtherCodeReadsAnOsNamedVariableWithARawGetenv(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $owner = $projectRoot . '/src/Core/Process/ProcessEnvironment.php';
        $osNamed = ['PATH', 'PATHEXT', 'NUMBER_OF_PROCESSORS'];

        $offenders = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($projectRoot . '/src', RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || realpath($file->getPathname()) === realpath($owner)) {
                continue;
            }

            $source = self::codeWithoutComments((string) file_get_contents($file->getPathname()));
            foreach ($osNamed as $name) {
                foreach (["getenv('" . $name . "'", 'getenv("' . $name . '"'] as $call) {
                    if (str_contains($source, $call)) {
                        $offenders[] = substr($file->getPathname(), strlen($projectRoot) + 1) . ' → ' . $call . ')';
                    }
                }
            }
        }

        self::assertSame([], $offenders, implode("\n", array_merge(
            ['Read these through App\Core\Process\ProcessEnvironment::get() instead:'],
            $offenders,
        )));
    }

    /**
     * Runs a PHP child that spawns a grandchild with this environment plus `SCRIPTS_PADDING`.
     *
     * A crashing `proc_open()` ends the process that calls it, so the spawn happens in a
     * child and never in the test runner. `largest` prints the largest padding
     * {@see ProcessEnvironment::spawnable()} accepts, `guarded` spawns through
     * {@see ProcessEnvironment::forChild()}, and `raw` spawns with no check.
     *
     * @param 'largest'|'guarded'|'raw' $mode
     * @param 'before-marker'|'last' $placement Where the padding sits relative to `SCRIPTS_LAST_MARKER`.
     * @return array{exit: int, output: string}
     */
    private function runSpawnHelper(string $mode, int $size, string $placement): array
    {
        $script = $this->createTemporaryDirectory('spawn-environment') . '/spawn.php';
        file_put_contents($script, <<<'PHP'
            <?php
            [, $autoload, $mode, $size, $placement] = $argv;
            require $autoload;

            use App\Core\Process\ProcessEnvironment;

            $overrides = static fn(int $size): array => $placement === 'last'
                ? ['SCRIPTS_LAST_MARKER' => 'reached', 'SCRIPTS_PADDING' => str_repeat('a', $size)]
                : ['SCRIPTS_PADDING' => str_repeat('a', $size), 'SCRIPTS_LAST_MARKER' => 'reached'];

            if ($mode === 'largest') {
                [$low, $high] = [0, 70000];
                while ($high - $low > 1) {
                    $middle = intdiv($low + $high, 2);
                    $check = ProcessEnvironment::spawnable(ProcessEnvironment::shapeForChild(getenv(), $overrides($middle)));
                    if ($check->isSuccess()) {
                        $low = $middle;
                    } else {
                        $high = $middle;
                    }
                }
                echo $low;
                exit(0);
            }

            $environment = ProcessEnvironment::shapeForChild(getenv(), $overrides((int) $size));
            if ($mode === 'guarded') {
                $checked = ProcessEnvironment::forChild($overrides((int) $size));
                if ($checked->isFailure()) {
                    echo 'refused|', $checked->getMessage();
                    exit(0);
                }
                $environment = $checked->getValue();
            }

            $process = proc_open(
                [PHP_BINARY, '-r', 'echo var_export(getenv("SCRIPTS_LAST_MARKER"), true), "|", strlen((string) getenv("SCRIPTS_PADDING"));'],
                [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'w']],
                $pipes,
                null,
                $environment,
                ['bypass_shell' => true],
            );
            echo 'spawned|', stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);
            PHP);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script, dirname(__DIR__, 4) . '/vendor/autoload.php', $mode, (string) $size, $placement],
            [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame('', $errors, 'The spawn helper wrote to stderr.');

        return ['exit' => $exit, 'output' => $output];
    }

    /**
     * Code only. Comments stripped.
     *
     * Without this the gate fires on the sentence *explaining* the gate: the very files
     * that were fixed have to name `getenv('PATH')` to say what they no longer do, and a
     * rule that forbids describing itself is a rule people delete.
     */
    private static function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }
}
