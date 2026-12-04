<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/** A command that writes without end is ended, and what it wrote is never held whole. */
#[Group('slow')]
final class CommandRunnerOutputLimitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int LIMIT = 1048576;

    private CommandRunner $runner;

    protected function setUp(): void
    {
        $this->runner = new CommandRunner(
            new SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($this->createTemporaryDirectory('command-output-limit'), 'limit'),
            new NoCommandDeadline(),
        );
    }

    public function testACommandThatWritesWithoutEndIsEnded(): void
    {
        $started = hrtime(true);
        $result = $this->runner->runWithTimeout(self::php('while (true) { echo str_repeat("x", 65536); }'), 60, null, self::LIMIT);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('wrote more output than it may', $result->getMessage());
        self::assertTrue($this->runner->outputLimitReached());
        self::assertFalse($this->runner->timedOut());
        self::assertFalse($this->runner->programRan());
        self::assertLessThan(16384, strlen($this->runner->output()));
        self::assertLessThan(45.0, (hrtime(true) - $started) / 1e9);
    }

    public function testACommandThatWroteTooMuchAndExitedFails(): void
    {
        $result = $this->runner->runWithTimeout(self::php('echo str_repeat("x", 2097152);'), 60, null, self::LIMIT);

        self::assertTrue($result->isFailure());
        self::assertTrue($this->runner->outputLimitReached());
    }

    public function testACommandWithinItsLimitIsReadWhole(): void
    {
        $result = $this->runner->runWithTimeout(self::php('echo str_repeat("x", 1000000);'), 60, null, self::LIMIT);

        self::assertTrue($result->isSuccess());
        self::assertFalse($this->runner->outputLimitReached());
        self::assertSame(1000000, strlen($this->runner->stdout()));
    }

    public function testTheNextCommandStartsWithoutTheLimitReached(): void
    {
        $this->discard($this->runner->runWithTimeout(self::php('echo str_repeat("x", 2097152);'), 60, null, self::LIMIT));
        $this->discard($this->runner->runWithTimeout(self::php('echo "x";'), 60, null, self::LIMIT));

        self::assertFalse($this->runner->outputLimitReached());
    }

    public function testAFloodOfStderrKeepsItsEndAndEndsNothing(): void
    {
        $result = $this->runner->run(self::php('for ($i = 0; $i < 240; $i++) { fwrite(STDERR, str_repeat("w", 65536)); } fwrite(STDERR, "\nlast line\n"); echo "answer";'));

        self::assertTrue($result->isSuccess());
        self::assertSame('answer', $this->runner->stdout());
        self::assertStringEndsWith('last line', $this->runner->output());
        self::assertLessThanOrEqual(2 * SettingsRegistry::TOOL_STDERR_KEEP_BYTES + 65536, strlen($this->runner->output()));
    }

    public function testAWatchedCommandIsHandedEveryByteAndEndsWhereItLikes(): void
    {
        $seen = 0;
        $result = $this->runner->runWatched(
            self::php('for ($i = 0; $i < 640; $i++) { echo str_repeat("x", 65536); }'),
            60,
            static function (string $stdout) use (&$seen): void {
                $seen += strlen($stdout);
            },
            static fn(): bool => false,
        );

        self::assertTrue($result->isSuccess());
        self::assertSame(640 * 65536, $seen);
        self::assertLessThanOrEqual(2 * SettingsRegistry::TOOL_STDERR_KEEP_BYTES + 65536, strlen($this->runner->stdout()));
    }

    /** @param Result<null> $result */
    private function discard(Result $result): void
    {
        self::assertNotSame('', $result->getStatus()->name);
    }

    private static function php(string $code): CommandLine
    {
        return CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', $code);
    }
}
