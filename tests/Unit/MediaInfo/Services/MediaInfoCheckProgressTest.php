<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\MediaInfo\Services\MediaInfoCheckProgress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingWorkProgress;

/**
 * Pins the line a long media info run writes as it checks files: how often it is written,
 * what it says, and that the task reading it back gets the counts it names.
 */
final class MediaInfoCheckProgressTest extends TestCase
{
    /**
     * The first count starts the interval, so a run shorter than it writes nothing, and a
     * longer one writes a line once per interval however many counts arrive in between.
     */
    public function testALineIsWrittenOncePerIntervalFromTheFirstCount(): void
    {
        $logger = new SpyLogger();
        $clock = new SettableMonotonicClock();
        $forward = new RecordingWorkProgress();
        $progress = new MediaInfoCheckProgress($logger, $clock, $forward);
        $interval = SettingsRegistry::MEDIAINFO_PROGRESS_LOG_INTERVAL_SECONDS;

        $clock->advance(60.0);
        $progress->advance(5_000, 133_482);
        $clock->advance($interval - 0.5);
        $progress->advance(10_000, 133_482);
        $clock->advance(0.5);
        $progress->advance(15_000, 133_482);
        $clock->advance(1.0);
        $progress->advance(20_000, 133_482);
        $clock->advance($interval);
        $progress->advance(133_482, 133_482);

        self::assertSame(
            ['Checked 15,000 of 133,482 files.', 'Checked 133,482 of 133,482 files.'],
            $logger->messagesAt(LogLevel::Info),
        );
        self::assertSame(
            [[5_000, 133_482], [10_000, 133_482], [15_000, 133_482], [20_000, 133_482], [133_482, 133_482]],
            $forward->counts,
            'every count reaches the listener it forwards to',
        );
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function lines(): iterable
    {
        yield 'none' => [0, 0, 'Checked 0 of 0 files.'];
        yield 'one' => [1, 1, 'Checked 1 of 1 file.'];
        yield 'grouped' => [120_000, 1_234_567, 'Checked 120,000 of 1,234,567 files.'];
    }

    #[DataProvider('lines')]
    public function testTheLineNamesBothCountsAndReadsBack(int $done, int $total, string $line): void
    {
        self::assertSame(
            [$line, [$done, $total], [$done, $total]],
            [
                MediaInfoCheckProgress::line($done, $total),
                MediaInfoCheckProgress::counts($line),
                MediaInfoCheckProgress::counts("2026-11-12 10:00:00 [INFO] {$line}\r"),
            ],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function otherLines(): iterable
    {
        yield 'empty' => [''];
        yield 'the closing line' => ['MediaInfo sync complete: processed 10 files, refreshed 7, skipped 3 and failed 0.'];
        yield 'a word that ends in the verb' => ['Unchecked 5 of 10 files.'];
        yield 'text after the line' => ['Checked 5 of 10 files. Then more.'];
        yield 'no total' => ['Checked 5 files.'];
    }

    #[DataProvider('otherLines')]
    public function testAnyOtherLineHasNoCounts(string $line): void
    {
        self::assertNull(MediaInfoCheckProgress::counts($line));
    }
}
