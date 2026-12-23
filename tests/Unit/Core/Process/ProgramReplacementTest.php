<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Process\ProgramReplacement;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Each way the wait for a package ends by itself, and the one state in which it stands. */
final class ProgramReplacementTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $sign;

    protected function setUp(): void
    {
        $this->sign = $this->createTemporaryDirectory('replacement') . '/tabularr-replacing';
    }

    protected function tearDown(): void
    {
        putenv(ProgramReplacement::SEEN_ENV);
    }

    public function testAFreshSignHoldsWhilePackageManagerRuns(): void
    {
        $this->write(time() . ' 0');
        self::assertTrue($this->replacement()->isUnderWay(), 'apt names no process');

        $this->write(time() . ' 4242');
        self::assertTrue($this->replacement(alive: true)->isUnderWay());
        self::assertTrue($this->replacement(alive: null)->isUnderWay(), 'a process nothing can tell about counts as running');
        self::assertTrue($this->replacement()->refusal()?->isFailure());
    }

    /** A package manager that was killed, or that failed, ends the wait at once where the sign names it. */
    public function testTheSignOfAPackageManagerThatEndedIsOver(): void
    {
        $this->write(time() . ' 4242');

        self::assertFalse($this->replacement(alive: false)->isUnderWay());
        self::assertNull($this->replacement(alive: false)->refusal());
    }

    /** A sign nobody took back ends after its time, and so does one the clock moved away from. */
    public function testASignIsOverAfterItsTime(): void
    {
        $this->write((time() - SettingsRegistry::PROGRAM_REPLACEMENT_LIMIT_SECONDS - 1) . ' 0');
        self::assertFalse($this->replacement()->isUnderWay());

        $this->write((time() + 3600) . ' 0');
        self::assertFalse($this->replacement()->isUnderWay());
    }

    /** A server that started under a sign, or beside one an earlier update left, never waits for it, and waits for the next one. */
    public function testAServerPassesTheSignItStartedUnder(): void
    {
        $written = time() - 5;
        $this->write($written . ' 0');
        putenv(ProgramReplacement::SEEN_ENV . '=' . $written . ' 0');
        self::assertFalse($this->replacement()->isUnderWay());

        $this->write(time() . ' 0');
        self::assertTrue($this->replacement()->isUnderWay());
    }

    public function testNoSignAnUnreadableOneAndAnotherSystemHoldNothing(): void
    {
        self::assertFalse($this->replacement()->isUnderWay());
        foreach (['', 'soon', time() . '', time() . ' -1', str_repeat('9', 40) . ' 0'] as $text) {
            $this->write($text);
            self::assertFalse($this->replacement()->isUnderWay(), $text);
        }
        $this->write(time() . ' 0');
        self::assertFalse((new ProgramReplacement($this->sign, onLinux: false))->isUnderWay());
    }

    private function write(string $text): void
    {
        self::assertNotFalse(file_put_contents($this->sign, $text . "\n"));
    }

    private function replacement(?bool $alive = true): ProgramReplacement
    {
        return new ProgramReplacement($this->sign, static fn(int $pid): ?bool => $alive, true);
    }
}
