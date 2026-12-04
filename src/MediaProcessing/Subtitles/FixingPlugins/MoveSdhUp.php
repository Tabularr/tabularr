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

class MoveSdhUp implements PluginInterface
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

            if ($line->isAn8()) {
                continue;
            }
            if (!$line->isSdh()) {
                continue;
            }

            // Check whether a top (an8) or SDH line follows or precedes it, and whether either
            // neighbor comes too fast.
            $beforeIsAn8 = false;
            $beforeIsSdh = false;
            $beforeIsTooFast = false;
            $afterIsAn8 = false;
            $afterIsSdh = false;
            $currentIsTooFast = false;

            $lineBefore = "";
            $lineAfter = "";
            if ($key > array_key_first($lines)) {
                $lineBefore .= $this->printer->formattedLine($line, $lines[$key - 1], 'dark gray');
                if ($lines[$key - 1]->isAn8()) {
                    $beforeIsAn8 = true;
                }
                if ($lines[$key - 1]->isSdh()) {
                    $beforeIsSdh = true;
                }
                $allowance = $lines[$key - 1]->getIdealDuration() - (int) ($lines[$key - 1]->getCharCount()
                        / ($this->config->AN8_CHAR_PER_SEC_ALLOWANCE + $this->config->TARGET_CHAR_PER_SEC) * 1000);
                if ($line->getStart() < $lines[$key - 1]->getIdealEnd() + $this->config->GAP_BETWEEN_LINES - $allowance) {
                    $beforeIsTooFast = true;
                }
            }
            if ($key < array_key_last($lines)) {
                $lineAfter .= $this->printer->formattedLine($line, $lines[$key + 1], 'dark gray');
                if ($lines[$key + 1]->isAn8()) {
                    $afterIsAn8 = true;
                }
                if ($lines[$key + 1]->isSdh()) {
                    $afterIsSdh = true;
                }
                $allowance = $line->getIdealDuration() - (int) ($line->getCharCount()
                        / ($this->config->AN8_CHAR_PER_SEC_ALLOWANCE + $this->config->TARGET_CHAR_PER_SEC) * 1000);
                if ($line->getIdealEnd() + $this->config->GAP_BETWEEN_LINES - $allowance > $lines[$key + 1]->getStart()) {
                    $currentIsTooFast = true;
                }
            }

            if (!$beforeIsTooFast && !$currentIsTooFast) {
                continue;
            }
            if ($beforeIsAn8 && !$beforeIsSdh && $beforeIsTooFast) {
                continue;
            }
            if ($afterIsAn8 && !$afterIsSdh && !$currentIsTooFast) {
                continue;
            }

            // Apply an8.
            $title = 'Crowded SDH';

            if ($this->config->MOVE_SDH_UP_ENABLED) {
                $line->setText("{\an8}" . $line->getText());
                $title = "Raised SDH lines";
            }

            $echo = $this->printer->warningHeader($line, 'light blue', 'black', $title);
            $echo .= $lineBefore;
            $echo .= $this->printer->formattedLine($line, $line, 'white');
            $echo .= $lineAfter;
            $this->printer->write($echo);
            $this->reports->addMovedLinesUp("\n" . trim($echo) . "\n" . $this->printer->color("dark gray")
                . basename($this->srtFile->realPath) . $this->printer->color() . "\n\n");
            $this->stats->totalCrowdedSdh++;
        }

        $this->srtFile->setLines($lines);
    }
}
