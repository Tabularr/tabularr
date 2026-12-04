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

class DetectUndesired implements PluginInterface
{
    private SrtFile $srtFile;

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
        private readonly FixReportCollector   $reports,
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
            $prevLine = null; // Type: ?SrtLine
            $nextLine = null; // Type: ?SrtLine

            if ($key > array_key_first($lines)) {
                $prevLine = $lines[$key - 1];
            }
            if ($key < array_key_last($lines)) {
                $nextLine = $lines[$key + 1];
            }

            if ($line->getBreaksCount() > 2) {
                $echo = $this->printer->warningHeader($line, 'red', 'black', 'Warning: excess line breaks');
                $echo .= $this->printer->formattedLine($line, $line, 'green');

                $this->printer->write($echo);
            }

            if ($line->getLongestBreak() > $this->config->TOO_MANY_CHARS_BREAK) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Warning: wide lines',
                    false,
                    '',
                    '',
                    'Longest: ' . $line->getLongestBreak(),
                );

                $echo .= $this->printer->formattedLine($line, $line, 'green');

                $this->printer->write($echo);
                $this->reports->addTooManyCharsBreak($this->reportEntry($echo));
            }

            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_FORCE_SPLIT) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Warning: long lines',
                    false,
                    '',
                    '',
                    'Chars: ' . $line->getCharCount(),
                );

                $echo .= $this->printer->formattedLine($line, $line, 'green');

                $this->printer->write($echo);
                $this->reports->addTooManyCharsForceSplit($this->reportEntry($echo));
            }

            if ($line->getCharPerSec() > $this->config->TOO_FAST_CHAR_PER_SEC) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Warning: fast lines',
                    false,
                    '',
                    '',
                    'Char/sec: ' . $line->getCharPerSec(),
                );

                if ($prevLine !== null) {
                    $echo .= $this->printer->formattedLine($line, $prevLine, 'dark gray');
                }
                $echo .= $this->printer->formattedLine($line, $line, 'green');
                if ($nextLine !== null) {
                    $echo .= $this->printer->formattedLine($line, $nextLine, 'dark gray');
                }

                $this->printer->write($echo);
                $this->reports->addTooFastCharPerSec($this->reportEntry($echo));
            }

            if ($line->getBreakRatio() < $this->config->MIN_RATIO_BREAK) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Warning: line imbalance',
                    false,
                    '',
                    '',
                    'Ratio: ' . $line->getBreakRatio(),
                );

                $echo .= $this->printer->formattedLine($line, $line, 'green');

                $this->printer->write($echo);
                $this->reports->addMinRatioBreak($this->reportEntry($echo));
            }

            if (($line->getDuration() > $this->config->MAX_DURATION && !$line->isLyric())
                || ($line->getDuration() > $this->config->MAX_DURATION_MUSIC && $line->isLyric())) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Warning: long duration',
                    false,
                    '',
                    '',
                    'Duration: ' . $line->getDuration(),
                );

                $echo .= $this->printer->formattedLine($line, $line, 'green');

                $this->printer->write($echo);
                $this->reports->addDurationTooLong($this->reportEntry($echo));
            }

            if ($nextLine && $nextLine->getStart() < $line->getEnd()) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Warning: overlaps',
                    false,
                    '',
                    '',
                    'Time: ' . ($nextLine->getStart() - $line->getEnd()),
                );

                if ($prevLine !== null) {
                    $echo .= $this->printer->formattedLine($line, $prevLine, 'dark gray');
                }
                $echo .= $this->printer->formattedLine($line, $line, 'green');
                $echo .= $this->printer->formattedLine($line, $nextLine, 'green');

                $this->printer->write($echo);
                $this->reports->addOverlapping($this->reportEntry($echo));
            }
        }

        $this->srtFile->setLines($lines);
    }

    /**
     * Wrap a warning for the end-of-run report: the warning itself, then the file it came
     * from in dark gray.
     *
     * All six report sites in this class build this string the same way, so it lives in one
     * place. The `"\n"` literals are deliberate: other report writers spell the same thing
     * with PHP_EOL, which differs on Windows. See FixReportCollector.
     */
    private function reportEntry(string $echo): string
    {
        return "\n" . trim($echo) . "\n" . $this->printer->color("dark gray")
            . basename($this->srtFile->realPath) . $this->printer->color() . "\n\n";
    }
}
