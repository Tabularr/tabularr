<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;
use Tests\Support\Runtime\FakeCommandOutputReader;

/**
 * Verifies {@see ProcessUtils::isAliveByListing()}, the question `isAlive()` asks `tasklist` on
 * Windows and `ps` elsewhere when the probes that start no program cannot answer.
 *
 * Under `php -S` without FFI on a loaded Windows guest, a program such as PowerShell took up to
 * 16 seconds to start, so a page that waited on one could pass PHP's 30 seconds. The question
 * therefore has a time limit, and a question that gets no answer reads as a process that is
 * alive, because every caller that acts on a process being gone deletes or takes over something,
 * while alive only makes a caller wait.
 */
final class ProcessListingTest extends TestCase
{
    public function testWindowsAsksTasklistUnderATimeLimitAndReadsTheRow(): void
    {
        $reader = new FakeCommandOutputReader(['tasklist' => Result::successWithString("\"php.exe\",\"4242\",\"Console\",\"1\",\"21,532 K\"\r\n")]);

        self::assertTrue(ProcessUtils::isAliveByListing(4242, $reader, HostPlatform::Windows));
        self::assertSame([['tasklist', '/FI', 'PID eq 4242', '/FO', 'CSV', '/NH']], $reader->commands);
        self::assertSame([(float) SettingsRegistry::PROCESS_ALIVE_READ_LIMIT_SECONDS], $reader->limits);
    }

    public function testWindowsReadsNoRowOfThePidAsGone(): void
    {
        $none = new FakeCommandOutputReader(['tasklist' => Result::successWithString("INFO: No tasks are running which match the specified criteria.\r\n")]);
        self::assertFalse(ProcessUtils::isAliveByListing(4242, $none, HostPlatform::Windows));

        // A row whose pid only begins with the one asked for is another process.
        $other = new FakeCommandOutputReader(['tasklist' => Result::successWithString("\"php.exe\",\"42420\",\"Console\",\"1\",\"21,532 K\"\r\n")]);
        self::assertFalse(ProcessUtils::isAliveByListing(4242, $other, HostPlatform::Windows));
    }

    /**
     * tasklist says in a sentence that no process has the pid, so a listing that ended well and
     * printed nothing has said nothing about the process, which then reads as alive.
     */
    public function testATasklistThatPrintsNothingHasNotAnsweredAndReadsAsAlive(): void
    {
        foreach (['', "
", "  
"] as $nothing) {
            $reader = new FakeCommandOutputReader(['tasklist' => Result::successWithString($nothing)]);

            self::assertTrue(ProcessUtils::isAliveByListing(4242, $reader, HostPlatform::Windows), json_encode($nothing) ?: '');
        }
    }

    public function testATasklistThatDoesNotAnswerInTimeReadsAsAlive(): void
    {
        $reader = new FakeCommandOutputReader(['tasklist' => Result::commandFailure('"tasklist" did not finish within 5 seconds, so it was stopped.')]);

        self::assertTrue(ProcessUtils::isAliveByListing(4242, $reader, HostPlatform::Windows));
    }

    public function testPsIsAskedUnderATimeLimitAndItsEmptyExitIsAProcessThatIsGone(): void
    {
        $running = new FakeCommandOutputReader(['ps' => Result::successWithString("  4242\n")]);
        self::assertTrue(ProcessUtils::isAliveByListing(4242, $running, HostPlatform::Linux));
        self::assertSame([['ps', '-p', '4242', '-o', 'pid=']], $running->commands);
        self::assertSame([[1]], $running->emptyExitCodes);
        self::assertSame([(float) SettingsRegistry::PROCESS_ALIVE_READ_LIMIT_SECONDS], $running->limits);

        // `ps -p` exits 1 with no output for a pid no process has, which the reader gives as ''.
        $gone = new FakeCommandOutputReader(['ps' => Result::successWithString('')]);
        self::assertFalse(ProcessUtils::isAliveByListing(4242, $gone, HostPlatform::MacOs));
    }

    public function testAPsThatDoesNotAnswerInTimeReadsAsAlive(): void
    {
        $reader = new FakeCommandOutputReader(['ps' => Result::commandFailure('"ps" did not finish within 5 seconds, so it was stopped.')]);

        self::assertTrue(ProcessUtils::isAliveByListing(4242, $reader, HostPlatform::Linux));
    }

    public function testThePidFloorIsAnsweredWithoutAsking(): void
    {
        $reader = new FakeCommandOutputReader([]);

        self::assertFalse(ProcessUtils::isAliveByListing(0, $reader, HostPlatform::Windows));
        self::assertFalse(ProcessUtils::isAliveByListing(-3, $reader, HostPlatform::Linux));
        self::assertSame([], $reader->commands);
    }

    /**
     * On this machine the listing answers for real: this process is alive, and a pid far above
     * any Windows or Linux gives is gone.
     */
    public function testTheRealListingAnswersForThisProcessAndForAnUnusedPid(): void
    {
        self::assertTrue(ProcessUtils::isAliveByListing((int) getmypid()));
        self::assertFalse(ProcessUtils::isAliveByListing(0x7FFFFFF0));
    }
}
