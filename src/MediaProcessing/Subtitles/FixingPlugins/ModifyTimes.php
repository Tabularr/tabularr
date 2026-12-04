<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\PluginInterface;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;

class ModifyTimes implements PluginInterface
{
    private SrtFile $srtFile;
    private SubFixerStats $stats;

    /**
     * @param SubFixerOptions $config
     * @param ConsoleReportPrinter $printer
     * @param FixReportCollector $reports
     * @param SubFixerTextTools $utils
     * @param SrtLineFactory $srtLineFactory
     */
    public function __construct(
        private readonly SubFixerOptions      $config,
        private readonly ConsoleReportPrinter $printer,
        FixReportCollector   $reports,
        SubFixerTextTools    $utils,
        SrtLineFactory       $srtLineFactory,
    ) {}

    /**
     * @param SrtFile $srtFile
     * @param SubFixerStats $stats
     * @return void
     */
    #[\Override]
    public function newFileInit(SrtFile $srtFile, SubFixerStats $stats): void
    {
        $this->srtFile = $srtFile;
        $this->stats = $stats;

    }

    /**
     * @param array<string, mixed> $options
     * @return void
     */
    #[\Override]
    public function run(array $options = []): void
    {
        $lines = $this->srtFile->getLines();

        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $line->setKey($key);

            // The ideal duration has not been computed yet.
            if (!$line->getIdealDuration()) {
                $this->printer->write("\nError: the ideal duration is not computed for this line.");
                $this->printer->write("\n{$line->getText()}");
                exit;
            }

            // Leave lines that exceed the ideal duration alone.
            if ($line->getDuration() > $line->getIdealDuration()) {
                continue;
            }
            $this->stats->totalShort++;

            // lookahead
            for ($i = 1; $i <= $this->config->MAX_LINE_LOOKAHEAD; $i++) {

                // The last line takes the time modification as it stands.
                if (!isset($lines[$key + $i]) || $i >= $this->config->MAX_LINE_LOOKAHEAD) {
                    $min = $line->getIdealEnd() - 1;
                    $max = $line->getIdealEnd() + 1;
                    if (!$this->inRange($line->getEnd(), $min, $max, true)) {
                        $this->stats->totalModified++;
                    }
                    $line->setEnd($line->getIdealEnd());
                    break;
                }

                $nextLine = clone $lines[$key + $i];

                // Keep extending while the next line differs from the current one. The
                // search is for the same type, an8, to bump into.
                if ($line->isAn8() !== $nextLine->isAn8()) {
                    continue;
                }

                // Stop when the current line's end time is already close to the next start
                // time, which means there is no room.
                if ($nextLine->getStart() - $line->getEnd() <= $this->config->GAP_BETWEEN_LINES) {
                    break;
                }

                // Use the ideal time when there is room for it.
                if ($line->getIdealEnd() + $this->config->GAP_BETWEEN_LINES < $nextLine->getStart()) {
                    $min = $line->getIdealEnd() - 1;
                    $max = $line->getIdealEnd() + 1;
                    if (!$this->inRange($line->getEnd(), $min, $max, true)) {
                        $this->stats->totalModified++;
                    }
                    $line->setEnd($line->getIdealEnd());
                    break;
                }

                // Leave it alone when the edit would give a negative duration, which
                // happens on a mangled subtitle.
                if ($nextLine->getStart() - $line->getStart() - $this->config->GAP_BETWEEN_LINES < 0) {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'red',
                        'black',
                        'Negative duration',
                        true,
                    ));
                    break;
                }

                $min = $nextLine->getStart() - $this->config->GAP_BETWEEN_LINES - 1;
                $max = $nextLine->getStart() - $this->config->GAP_BETWEEN_LINES + 1;
                if (!$this->inRange($line->getEnd(), $min, $max, true)) {
                    $this->stats->totalModified++;
                }
                // Move the end time as close to the next start as it will go.
                $line->setEnd($nextLine->getStart() - $this->config->GAP_BETWEEN_LINES);
                $this->stats->totalMaxGapReached++;
                break;
            }
        }

        $this->srtFile->setLines($lines);
    }

    /**
     * Determines whether $number is between $min and $max.
     *
     * @param integer $number The number to test
     * @param integer $min The minimum value in the range
     * @param integer $max The maximum value in the range
     * @param boolean $inclusive Whether the range should be inclusive or not
     * @return boolean              Whether the number was in the range
     */
    private function inRange(int $number, int $min, int $max, bool $inclusive = false): bool
    {
        return $inclusive
            ? ($number >= $min && $number <= $max)
            : ($number > $min && $number < $max);
    }
}
