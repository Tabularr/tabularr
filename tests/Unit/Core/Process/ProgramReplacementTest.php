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
        putenv(ProgramReplacement::LINK_ENV);
        putenv(ProgramReplacement::FOLDER_ENV);
    }

    /**
     * `brew upgrade` points the link at the new version's folder and then deletes the old one. A
     * folder stands for the link here, because making a link takes a right that Windows gives few
     * accounts, and the check asks only which folder the path leads to.
     */
    public function testAServerWhoseLinkNamesAnotherFolderStartsNoRun(): void
    {
        $cellar = dirname($this->sign);
        foreach (['0.2.0', '0.3.0'] as $version) {
            mkdir($cellar . '/' . $version . '/deploy', recursive: true);
        }
        putenv(ProgramReplacement::FOLDER_ENV . '=' . $cellar . '/0.2.0');
        self::assertFalse($this->replacement()->isUnderWay(), 'a server started from its own folder has no link');

        putenv(ProgramReplacement::LINK_ENV . '=' . $cellar . '/0.2.0/../0.2.0');
        self::assertFalse($this->replacement()->isUnderWay());
        self::assertFalse((new ProgramReplacement($this->sign, onLinux: false))->isUnderWay());

        putenv(ProgramReplacement::LINK_ENV . '=' . $cellar . '/0.3.0');
        self::assertTrue((new ProgramReplacement($this->sign, onLinux: false))->isUnderWay(), 'Homebrew runs on a Mac');

        putenv(ProgramReplacement::LINK_ENV . '=' . $cellar . '/opt');
        self::assertTrue($this->replacement()->isUnderWay(), 'Homebrew takes the link away for a moment while it makes it again');

        putenv(ProgramReplacement::LINK_ENV . '=' . $cellar . '/0.2.0');
        rmdir($cellar . '/0.2.0/deploy');
        self::assertTrue($this->replacement()->isUnderWay(), 'the old folder is gone');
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

    /**
     * pacman removes the old files before it writes the new ones, so one that was killed in between leaves a server
     * that can run nothing, and a webhook it took would be lost. The wait lasts until the files are back.
     */
    public function testAServerWhoseProgramIsGoneWaitsUntilItIsBack(): void
    {
        $program = dirname($this->sign) . '/program';
        mkdir($program . '/web', recursive: true);
        $this->write((time() - SettingsRegistry::PROGRAM_REPLACEMENT_LIMIT_SECONDS - 60) . ' 4242');
        $replacement = new ProgramReplacement($this->sign, static fn(int $pid): bool => false, true, $program);
        self::assertTrue($replacement->isUnderWay());

        file_put_contents($program . '/web/index.php', '<?php');
        self::assertFalse($replacement->isUnderWay());

        unlink($program . '/web/index.php');
        unlink($this->sign);
        self::assertFalse($replacement->isUnderWay(), 'no package replaces the program');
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
