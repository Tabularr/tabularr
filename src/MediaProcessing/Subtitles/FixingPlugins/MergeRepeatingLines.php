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

class MergeRepeatingLines implements PluginInterface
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

        $offset = 0;
        $prevAn8Line = null; // Type: ?SrtLine
        $prevDialogLine = null; // Type: ?SrtLine

        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $key += $offset;
            $line->setKey($key);

            $prevLine = $line->isAn8() ? $prevAn8Line : $prevDialogLine;

            if ($prevLine === null) {
                if ($line->isAn8()) {
                    $prevAn8Line = $line;
                } else {
                    $prevDialogLine = $line;
                }
                continue;
            }

            if (strtolower($prevLine->getText()) !== strtolower($line->getText())) {
                if ($line->isAn8()) {
                    $prevAn8Line = $line;
                } else {
                    $prevDialogLine = $line;
                }
                continue;
            }

            // Set the previous split line's end time.
            $gap = $line->getStart() - $prevLine->getEnd();
            if ($gap > $this->config->SPLIT_MERGE_MAX_GAP
                || (!$this->config->ONLY_MERGE_DUPLICATE
                    && $line->getCharPerSec() < $this->config->TARGET_CHAR_PER_SEC
                    && $prevLine->getCharPerSec() < $this->config->TARGET_CHAR_PER_SEC
                    && !$line->isSdh())) {

                if ($line->isAn8()) {
                    $prevAn8Line = $line;
                } else {
                    $prevDialogLine = $line;
                }
                continue;
            }

            $this->stats->totalMergedDuplicate++;
            $this->printer->write($this->printer->warningHeader($line, 'red', 'black', 'Repeated line merge'));
            $this->printer->write($this->printer->formattedLine($line, $line, 'dark gray'));

            $prevLine->absorb($line);
            array_splice($lines, $key, 1);
            $offset--; // IMPORTANT

            $prevLine->setEnd($line->getEnd());

            $this->printer->write($this->printer->formattedLine($line, $prevLine, 'light magenta'));
        }

        $this->srtFile->setLines($lines);
    }
}
