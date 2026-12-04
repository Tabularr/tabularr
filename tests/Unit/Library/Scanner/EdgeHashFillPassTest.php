<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Library\Scanner\EdgeHashFill;
use App\Library\Scanner\EdgeHashFiller;
use App\Library\Scanner\EdgeHashFillPass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * One walk tries each empty edge hash once, and stops trying on a share whose failed reads have
 * held it for the silent-share budget.
 */
final class EdgeHashFillPassTest extends TestCase
{
    private SettableMonotonicClock $clock;

    /** @var list<string> */
    private array $read = [];

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    /**
     * A share that stopped answering is waited for within its budget and once more at the end,
     * not once per file.
     */
    public function testASilentShareIsGivenUpAndAnotherShareIsStillRead(): void
    {
        $pass = $this->pass(fn(string $path): array => str_starts_with($path, '//NAS/Dead/')
            ? [EdgeHashFill::Unreadable, 50.0]
            : [EdgeHashFill::Filled, 0.01]);

        for ($i = 1; $i <= 100; $i++) {
            self::assertSame(EdgeHashFill::Unreadable, $pass->fill($i, '//NAS/Dead/' . $i . '.mkv', 1, 1));
        }
        self::assertSame(EdgeHashFill::Filled, $pass->fill(200, '//NAS/Live/a.mkv', 1, 1));
        $logger = new SpyLogger();
        $pass->finish($logger);

        $waits = (int) ceil(SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS / 50.0);
        self::assertCount($waits + 1 + 1, $this->read);
        self::assertContains(
            'Left the empty edge hash of ' . (100 - $waits - 1) . ' unchanged files under //NAS/Dead for the next scan, because reads that failed there held this one too long.',
            $logger->messagesAt(LogLevel::Info),
        );
        self::assertSame([], [...$logger->messagesAt(LogLevel::Warning), ...$logger->messagesAt(LogLevel::Error)]);
    }

    /**
     * Files that always fail slowly, first and last in every walk, do not keep the others from
     * being filled, because the ones put off are tried in a random order.
     */
    public function testFilesThatAlwaysFailSlowlyDoNotKeepTheOthersEmpty(): void
    {
        $slow = (int) ceil(SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS / SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS) + 10;
        $left = array_map(static fn(int $i): string => '//nas/media/z' . $i . '.mkv', range(1, 20));
        $scans = 0;
        while ($left !== [] && $scans < 500) {
            $scans++;
            $this->read = [];
            $filled = [];
            $pass = $this->pass(function (string $path) use (&$filled): array {
                if (str_contains($path, 'slow')) {
                    return [EdgeHashFill::Unreadable, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS];
                }
                $filled[] = $path;

                return [EdgeHashFill::Filled, 0.01];
            });
            for ($i = 1; $i <= $slow; $i++) {
                $pass->fill($i, '//nas/media/slow' . $i . '.mkv', 1, 1);
            }
            foreach ($left as $path) {
                $pass->fill(1000, $path, 1, 1);
            }
            for ($i = 1; $i <= 10; $i++) {
                $pass->fill(2000 + $i, '//nas/media/z-slow' . $i . '.mkv', 1, 1);
            }
            $pass->finish(new SpyLogger());
            $left = array_values(array_diff($left, $filled));
        }

        self::assertSame([], $left);
    }

    /** A share whose file went with it fails the second stat, and the wait still counts. */
    public function testASlowReadThatEndsWithTheFileGoneCountsToo(): void
    {
        $pass = $this->pass(static fn(): array => [EdgeHashFill::Changed, SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS]);

        $pass->fill(1, '//nas/dead/1.mkv', 1, 1);
        $pass->fill(2, '//nas/dead/2.mkv', 1, 1);

        self::assertSame(['//nas/dead/1.mkv'], $this->read);
    }

    /** A file that fails at once, such as a Google Drive shortcut, holds nothing up and is tried each scan. */
    public function testFilesThatFailAtOnceAreAllTried(): void
    {
        $pass = $this->pass(static fn(): array => [EdgeHashFill::Unreadable, 0.01]);

        for ($i = 1; $i <= 50; $i++) {
            $pass->fill($i, 'G:/My Drive/' . $i . '.gsheet', 180, 1);
        }

        self::assertCount(50, $this->read);
        $logger = new SpyLogger();
        $pass->finish($logger);
        self::assertSame([], [...$logger->messagesAt(LogLevel::Info), ...$logger->messagesAt(LogLevel::Notice), ...$logger->messagesAt(LogLevel::Warning)]);
    }

    /** A slow read that succeeds says the share answers. */
    public function testSlowReadsThatSucceedHoldNothing(): void
    {
        $pass = $this->pass(static fn(): array => [EdgeHashFill::Filled, SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS]);

        $pass->fill(1, '//nas/slow/1.mkv', 1, 1);
        $pass->fill(2, '//nas/slow/2.mkv', 1, 1);

        self::assertCount(2, $this->read);
        $logger = new SpyLogger();
        $pass->finish($logger);
        self::assertSame(['Filled the empty edge hash of 2 unchanged files.'], $logger->messagesAt(LogLevel::Info));
    }

    /** A scan with no empty edge hash logs nothing. */
    public function testAPassThatFilledNothingIsSilent(): void
    {
        $logger = new SpyLogger();
        $this->pass(static fn(): array => [EdgeHashFill::Filled, 0.0])->finish($logger);

        self::assertSame([], $logger->messagesAt(LogLevel::Info));
    }

    /** @param \Closure(string): array{EdgeHashFill, float} $answer The outcome and how long it took. */
    private function pass(\Closure $answer): EdgeHashFillPass
    {
        $filler = self::createStub(EdgeHashFiller::class);
        $filler->method('fill')->willReturnCallback(function (int $id, string $path) use ($answer): EdgeHashFill {
            $this->read[] = $path;
            [$outcome, $seconds] = $answer($path);
            $this->clock->advance($seconds);

            return $outcome;
        });

        return new EdgeHashFillPass($filler, $this->clock);
    }
}
