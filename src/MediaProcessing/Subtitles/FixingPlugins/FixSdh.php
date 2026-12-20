<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use App\MediaProcessing\Subtitles\Fixing\PluginInterface;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;

class FixSdh implements PluginInterface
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
        private readonly SubFixerTextTools    $utils,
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

        // Each new line goes in as the list is built again, because an insert moves every line after it.
        $split = [];
        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $key += $offset;
            $split[] = $line;
            $line->setKey($key);

            if (!$this->config->SPLIT_SDH_LINES_ENABLED) {
                continue;
            }

            $origText = $line->getText();

            // Match the lines containing SDH.
            preg_match('/\A(.*?)(?:\{\\\\an.})?(<.+?>)*\s*(\[)\s*?(.+?)\s*(])\s*(<.+?>)*(.*?)\Z/isum', $line->getText(), $matches);

            if (empty($matches)) {
                continue;
            }

            $strBeforeSdh = trim($matches[1]);
            $htmlBeforeSdh = trim($matches[2]); // html will sometimes contain text before SDH
            $startSdh = $matches[3];
            $strBetweenSdh = trim($matches[4]);
            $closeSdh = $matches[5];
            $htmlAfterSdh = trim($matches[6]);
            $strAfterSdh = trim($matches[7]);

            $text = trim($htmlBeforeSdh . $startSdh . trim($strBetweenSdh) . $closeSdh . $htmlAfterSdh);
            if ($this->config->MOVE_SDH_UP_ENABLED) {
                $text = '{\an8}' . $text;
            }
            $wasAn8 = $line->isAn8();
            $line->setText($text);
            // The prefix above is the work of Move SDH to Top, so the cue names that option too.
            if (!$wasAn8 && $line->isAn8()) {
                $line->addFixReason(FixReason::SdhMovedUp, FixStep::POSITION);
            }

            // Output the SDH changes.
            $this->printer->printPregReplace($line, $origText, $line->getText(), basename(__FILE__) . ' (' . __LINE__ . ')', '', true);

            $text = trim($htmlBeforeSdh . $strBeforeSdh . ' ' . $strAfterSdh);
            $text = str_replace("\n", " ", $text);

            // Skip when there are no splits.
            if (!$htmlBeforeSdh && !$strBeforeSdh && !$strAfterSdh) {
                continue;
            }
            if ($this->utils->cleanLine($text) === '') {
                $this->stats->totalSplitRemoved++;
                $this->printer->write($this->printer->warningHeader($line, 'red', 'black', 'Removed mixed lines'));
                $this->printer->write($this->printer->formattedLine($line, $line, 'dark gray'));
                $this->printer->write($this->printer->formattedLine($line, $line, 'white', $text));
                continue;
            }

            // Start creating the split line.
            $newLine = clone $line;

            $split[] = $newLine;
            $offset++; // IMPORTANT

            $newLine->setKey($line->getKey() + 1);
            $newLine->setText($text);
            $newLine->setSdhSplit(true);
            $this->stats->totalSplitMixed++;

            $echo = $this->printer->warningHeader($line, 'red', 'black', 'Line splitting');
            $echo .= $this->printer->formattedLine($line, $line, 'dark gray', trim($newLine->getOrigText()));
            $echo .= $this->printer->formattedLine($line, $line, 'light red');
            $echo .= $this->printer->formattedLine($line, $newLine, 'light red');
            $this->printer->write($echo);
        }

        $this->srtFile->setLines($split);
    }
}
