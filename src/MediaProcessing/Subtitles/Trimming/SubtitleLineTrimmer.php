<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;

/**
 * Trimming a subtitle file to a video's duration: drop the cues that start after the end,
 * clamp the one that spans it, keep the rest.
 *
 * Trimming does not depend on the format. It moves numbers on parsed `SubtitleLine`s, and
 * serialization is the formatter's job. The two concrete policies below this class,
 * {@see SrtTrimmingPolicy} and {@see AssTrimmingPolicy}, remain distinct types only because
 * the factory and the container name them one per format. Everything they do lives here,
 * once, and each subclass says nothing but which format it is trimming.
 */
abstract class SubtitleLineTrimmer implements SubtitleTrimmingPolicy
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /** The format's name, for the log lines. */
    abstract protected function formatName(): string;

    /**
     * Trims subtitle lines to fit within the given duration. Logs each removed or modified
     * line with its timing and a preview of the text.
     *
     * @param SubtitleFile $subtitleFile
     * @param float $trimSeconds Video duration in seconds
     * @return Result<null>
     */
    #[\Override]
    public function trimToDuration(SubtitleFile $subtitleFile, float $trimSeconds): Result
    {
        if (empty($subtitleFile->getLines())) {
            return Result::parsingFailure("No lines found to trim.");
        }

        $originalCount = count($subtitleFile->getLines());
        $trimmedLines = [];
        $removedCount = 0;
        $alteredCount = 0;

        $this->logger->verbose(
            "Starting " . LogText::name($this->formatName()) . " trimming | duration limit: "
            . number_format($trimSeconds, 3) . " s | "
            . $originalCount . " lines to process",
        );

        foreach ($subtitleFile->getLines() as $index => $line) {
            $start = (float) $line->getStartTime(); // float seconds
            $end = (float) $line->getEndTime();

            $textPreview = $this->getTextPreview($line->getText());

            if ($start >= $trimSeconds) {
                // A line wholly after the video's end is dropped. `continue`, never
                // `break`: the lines arrive in whatever order the parser produced, and
                // stopping here would discard every line after the first late one.
                $removedCount++;
                $this->logger->info(sprintf(
                    "[DROPPED] #%d | %s → %s | %s",
                    $index + 1,
                    $this->formatTime($start),
                    $this->formatTime($end),
                    $textPreview,
                ));
                $subtitleFile->markModified(SubtitleChangeReason::TrimmedToVideoDuration);
                continue;
            }

            $wasAltered = false;
            $newEnd = $end;

            if ($end > $trimSeconds) {
                $newEnd = $trimSeconds;
                $line->setEndTime($newEnd);
                $wasAltered = true;
                $alteredCount++;
                $subtitleFile->markModified(SubtitleChangeReason::TrimmedToVideoDuration);
            }

            if ($wasAltered) {
                $this->logger->info(sprintf(
                    "[ALTERED] #%d | %s → %s (was %s) | %s",
                    $index + 1,
                    $this->formatTime($start),
                    $this->formatTime($newEnd),
                    $this->formatTime($end),
                    $textPreview,
                ));
            }

            $trimmedLines[] = $line;
        }

        $subtitleFile->setLines($trimmedLines);

        $changeSummary = sprintf(
            "Trimming complete | kept: %s | removed: %s | altered: %s | modified: %s",
            CountFormatter::format(count($trimmedLines)),
            CountFormatter::format($removedCount),
            CountFormatter::format($alteredCount),
            in_array(SubtitleChangeReason::TrimmedToVideoDuration, $subtitleFile->getChangeReasons(), true)
                ? 'YES'
                : 'no',
        );

        if ($removedCount > 0 || $alteredCount > 0) {
            $this->logger->info($changeSummary);
            $subtitleFile->markModified(SubtitleChangeReason::TrimmedToVideoDuration);
        }
        return Result::success();
    }

    /**
     * Short preview of subtitle text, with a length limit and the tags optionally stripped.
     */
    private function getTextPreview(string $text, int $maxLength = 60): string
    {
        // Removing the ASS tags makes for a cleaner log.
        $clean = preg_replace('/\{[^}]*\}/', '', $text) ?? $text;
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        if (mb_strlen($clean) > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength - 3) . '...';
        }

        return $clean ?: '(empty)';
    }

    /**
     * Format seconds as [hh:]mm:ss.mmm
     */
    private function formatTime(float $seconds): string
    {
        $hours = floor($seconds / 3600);
        $mins = floor(($seconds - $hours * 3600) / 60);
        $secs = $seconds - $hours * 3600 - $mins * 60;

        if ($hours > 0) {
            return sprintf("%02d:%02d:%06.3f", $hours, $mins, $secs);
        }

        return sprintf("%02d:%06.3f", $mins, $secs);
    }
}
