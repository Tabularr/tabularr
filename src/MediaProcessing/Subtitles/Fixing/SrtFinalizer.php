<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * The last pass over a file's cues: re-format, drop the empties, count the new statistics,
 * and build the SRT text that gets written to disk.
 *
 * It is not a pure serializer, because the single loop here does four interleaved jobs. It
 * re-runs `setText($line->getText())` on every cue, which re-triggers the whole formatting
 * pass. It deletes cues whose cleaned text came out empty, splicing them out of the array
 * mid-iteration and compensating with `$offset`. It counts the post-fix statistics such as
 * `newTotalFast` and `newTotalOverlapping`, several of which read the neighboring cues and
 * so depend on the splices having happened. And it concatenates the SRT text.
 *
 * Separating the concatenation from the other three means two passes over a list that the
 * deletion mutates as it goes, so the four stay together. The golden tests cover the pass
 * for whoever splits it.
 *
 * Per-run, like the rest of the graph: it writes to the `SubFixerStats` it is handed and
 * prints through the injected printer.
 */
final class SrtFinalizer
{
    public function __construct(
        private readonly SubFixerOptions      $config,
        private readonly SubFixerTextTools    $utils,
        private readonly ConsoleReportPrinter $printer,
    ) {}

    /**
     * Finalize `$srtFile`'s cues and return the SRT text SubFixer would write.
     *
     * Mutates both arguments: cues are re-keyed, re-formatted and possibly removed,
     * `$srtFile`'s line list is replaced with the survivors, and `$stats` gains this
     * file's post-fix counters.
     */
    public function finalize(SrtFile $srtFile, SubFixerStats $stats): string
    {
        $lines = $srtFile->lines;

        $output = '';
        $index = 0;
        $offset = 0;

        $this->printer->write(PHP_EOL . PHP_EOL . $this->printer->color('blue')
            . '------------------------------ Output generation ------------------------------------'
            . $this->printer->color() . PHP_EOL . PHP_EOL);

        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $key += $offset;
            $line->setKey($key);

            // Re-run the line formatting.
            $origText = $line->getText();
            $line->setText($line->getText());
            $this->printer->printPregReplace($line, $origText, $line->getText(), basename(__FILE__) . ' (' . __LINE__ . ')');

            if (SrtLine::isRemovedAsEmpty($line, $this->config->MODIFY_LINES_ENABLED)) {
                $this->printer->write($this->printer->warningHeader($line, 'red', 'black', 'Removed Empty Line:'));
                // Remove the line from the array.
                $srtFile->recordDroppedLine($line, FixReason::EmptyRemoved);
                array_splice($lines, $key, 1);
                $offset--; // IMPORTANT
                $stats->totalEmptyRemoved++;
                continue;
            }
            $index++;
            $output .= $index . "\n";
            $output .= $this->utils->convertToSeconds($line->getStart()) . " --> " . $this->utils->convertToSeconds($line->getEnd()) . "\n";
            $output .= $line->getText() . "\n\n";

            // Recalculate.
            $newDuration = $line->getEnd() - $line->getStart();

            if ($newDuration > 0) {
                $newCharPerSec = $line->getCharCount() / $newDuration * 1000;
            } else {
                $newCharPerSec = $this->config->TARGET_CHAR_PER_SEC;
            }

            if ($newCharPerSec >= $this->config->FAST_CHAR_PER_SEC) {
                $stats->newTotalFast++;
            }
            if ($newCharPerSec >= $this->config->TOO_FAST_CHAR_PER_SEC) {
                $stats->newTotalTooFast++;
            }

            if (($key < array_key_last($lines) && $lines[$key + 1]->getStart() < $line->getEnd()) || ($key > array_key_first($lines) && $lines[$key - 1]->getEnd() > $line->getStart())) {
                $stats->newTotalOverlapping++;
            }
            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_SPLIT) {
                $stats->newTotalTooLong++;
            }
            if (($line->getDuration() > $this->config->MAX_DURATION && !$line->isLyric()) || ($line->getDuration() > $this->config->MAX_DURATION_MUSIC && $line->isLyric())) {
                $stats->totalDurationTooLong++;
            }
        }
        $stats->newTotalLines = count($lines);

        $srtFile->setLines($lines);

        return $output;
    }
}
