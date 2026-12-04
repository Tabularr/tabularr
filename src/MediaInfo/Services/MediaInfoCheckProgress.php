<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use Override;

/**
 * Writes how many files a library-wide media info run has checked to its log, at most once
 * per {@see SettingsRegistry::MEDIAINFO_PROGRESS_LOG_INTERVAL_SECONDS}, and passes every
 * count on to `$forward`.
 *
 * Read Missing MediaInfo over a library whose every file is current checks each one and writes
 * nothing, which takes minutes on a large library. This line is what shows it moving, in the
 * log and, through the sync's output, in its task. A run shorter than the interval writes no
 * line. The line is {@see line()}, which {@see counts()} reads back.
 */
final class MediaInfoCheckProgress implements WorkProgressListener
{
    private const string LINE_PATTERN = '/\bChecked ([\d,]+) of ([\d,]+) files?\.$/';

    /** When the last line was written, or the first count arrived, or null before either. */
    private ?float $lastLineAt = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $monotonicClock,
        private readonly WorkProgressListener $forward = new NullWorkProgress(),
    ) {}

    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        $this->forward->advance($done, $total, $detail);

        $now = $this->monotonicClock->now();
        $this->lastLineAt ??= $now;
        if ($now - $this->lastLineAt < SettingsRegistry::MEDIAINFO_PROGRESS_LOG_INTERVAL_SECONDS) {
            return;
        }
        $this->lastLineAt = $now;
        $this->logger->info(self::line($done, $total), LogCategory::forClass(MediaInfoService::class));
    }

    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        $this->forward->note($detail, $unitFraction, $count);
    }

    /** The progress line for `$done` files checked of `$total`. */
    public static function line(int $done, int $total): string
    {
        return 'Checked ' . self::checkedOf($done, $total) . '.';
    }

    /** How many files of how many, as the line names them: "1,000 of 10,000 files". */
    public static function checkedOf(int $done, int $total): string
    {
        return CountFormatter::format($done) . ' of ' . CountFormatter::withNoun($total, 'file', 'files');
    }

    /**
     * The checked and total counts a {@see line()} names, or null for any other text.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function counts(string $line): ?array
    {
        if (preg_match(self::LINE_PATTERN, trim($line), $matches) !== 1) {
            return null;
        }

        return [(int) str_replace(',', '', $matches[1]), (int) str_replace(',', '', $matches[2])];
    }
}
