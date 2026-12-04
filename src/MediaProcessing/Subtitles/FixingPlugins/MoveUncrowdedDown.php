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

class MoveUncrowdedDown implements PluginInterface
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
            if (!$this->config->BRING_UNCROWDED_DOWN_ENABLED) {
                continue;
            }
            if (!$line->isAn8()) {
                continue;
            }
            if ($line->isOverlapping()) {

                if ($line->getOverlappingPrev() > $this->config->MIN_OVERLAPPING_MOVE_UP || $line->getOverlappingNext() > $this->config->MIN_OVERLAPPING_MOVE_UP) {
                    continue;
                }

                if ($line->getOverlappingPrev() > 0) {
                    $prevLine = $lines[$key - 1];
                    if ($prevLine->getDuration() < $this->config->MINIMUM_DURATION) {
                        continue;
                    }
                    $prevLine->setEnd($line->getStart() - $this->config->GAP_BETWEEN_LINES);
                }

                if ($line->getOverlappingNext() > 0) {
                    $nextLine = $lines[$key + 1];
                    if ($line->getDuration() < $this->config->MINIMUM_DURATION) {
                        continue;
                    }
                    $line->setEnd($nextLine->getStart() - $this->config->GAP_BETWEEN_LINES);
                }
            }

            $text = trim(str_replace('{\an8}', '', $line->getText()));
            $line->setText($text);
            $this->printer->write($this->printer->warningHeader($line, 'brown', 'black', 'Lowered AN8 lines'));
            if ($key > array_key_first($lines)) {
                $this->printer->write($this->printer->formattedLine($line, $lines[$key - 1], 'dark gray'));
            }
            $this->printer->write($this->printer->formattedLine($line, $line, 'brown'));
            if ($key < array_key_last($lines)) {
                $this->printer->write($this->printer->formattedLine($line, $lines[$key + 1], 'dark gray'));
            }
        }

        $this->srtFile->setLines($lines);
    }
}
