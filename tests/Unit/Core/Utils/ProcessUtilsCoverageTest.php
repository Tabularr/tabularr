<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProcessProbeBoundary;
use Tests\Support\Runtime\FakeCommandOutputReader;

/** Pins liveness refusals and subprocess fallbacks through isolated process boundaries. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProcessUtilsCoverageTest extends TestCase
{
    #[DataProvider('posixAnswers')]
    public function testPosixLivenessDistinguishesZombiesPermissionRefusalsAndMissingProcesses(
        string|false $stat,
        bool $signal,
        int $error,
        bool $expected,
    ): void {
        ProcessProbeBoundary::$stat = $stat;
        ProcessProbeBoundary::$signalSucceeds = $signal;
        ProcessProbeBoundary::$error = $error;
        $this->loadBoundary();

        self::assertSame($expected, ProcessUtils::isAliveWithoutSpawning(12345));
    }

    /** @return iterable<string, array{string|false, bool, int, bool}> */
    public static function posixAnswers(): iterable
    {
        yield 'zombie with parentheses in its command' => ['12345 (a (b) c) Z 1 0', true, 0, false];
        yield 'running process' => ['12345 (worker) S 1 0', true, 0, true];
        yield 'permission denied' => [false, false, 1, true];
        yield 'no such process' => [false, false, 3, false];
        yield 'malformed status falls back to signal' => ['malformed', true, 0, true];
    }

    #[DataProvider('fallbackAnswers')]
    public function testSubprocessFallbackRequiresAnAnswerForTheRequestedProcess(
        string $platform,
        ?string $output,
        bool $expected,
    ): void {
        ProcessProbeBoundary::$platform = $platform;
        ProcessProbeBoundary::$posixAvailable = false;
        ProcessProbeBoundary::$ffiAvailable = false;
        $this->loadBoundary();
        $program = $platform === 'Windows' ? 'tasklist' : 'ps';
        // A listing that gets no answer, such as one stopped at its time limit, reads as alive.
        $reader = new FakeCommandOutputReader([
            $program => $output === null ? Result::commandFailure('The listing did not answer.') : Result::successWithString($output),
        ]);

        self::assertNull(ProcessUtils::isAliveWithoutSpawning(12345));
        self::assertSame($expected, ProcessUtils::isAliveByListing(12345, $reader, HostPlatform::current()));
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function fallbackAnswers(): iterable
    {
        yield 'Windows matching PID' => ['Windows', '"php.exe","12345","Console","1","4 K"', true];
        yield 'Windows different PID' => ['Windows', '"php.exe","123456","Console","1","4 K"', false];
        // tasklist names a pid no process has in a sentence, so a listing that printed nothing has not answered.
        yield 'Windows empty output' => ['Windows', '  ', true];
        yield 'Windows no process with the PID' => ['Windows', 'INFO: No tasks are running which match the specified criteria.', false];
        yield 'Windows unanswered listing' => ['Windows', null, true];
        yield 'POSIX PID' => ['Linux', " 12345\n", true];
        yield 'POSIX empty output' => ['Linux', " \n", false];
        yield 'POSIX unanswered listing' => ['Linux', null, true];
    }

    public function testAnUnusableWindowsBindingDefersToTheSubprocess(): void
    {
        ProcessProbeBoundary::$platform = 'Windows';
        ProcessProbeBoundary::$posixAvailable = false;
        $this->loadBoundary();
        $binding = new \ReflectionProperty(ProcessUtils::class, 'kernel32');
        $previous = $binding->getValue();
        try {
            $binding->setValue(null, \FFI::cdef('typedef int unused;'));
            self::assertNull(ProcessUtils::isAliveWithoutSpawning(12345));
        } finally {
            $binding->setValue(null, $previous);
        }
    }

    public function testTheDefaultSpawnComposesUnderTheProbedShell(): void
    {
        self::assertSame(
            ProcessUtils::detachedShellCommandUnder('php worker.php', '/tmp/my log', ProcessUtils::bashPath()),
            ProcessUtils::detachedShellCommand('php worker.php', '/tmp/my log'),
        );
    }

    /** Selects the platform `HostPlatform` reads before the subject first asks it. */
    private function loadBoundary(): void
    {
        define('App\\Core\\Platform\\PHP_OS_FAMILY', ProcessProbeBoundary::$platform);
    }
}
