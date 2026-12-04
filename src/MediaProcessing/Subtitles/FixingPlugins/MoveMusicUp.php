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

class MoveMusicUp implements PluginInterface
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

            if (!$this->config->MOVE_LYRICS_UP_ENABLED || !$line->isLyric()) {
                continue;
            }

            $previousIsCrowded = (isset($lines[$key - 1]) && ($lines[$key - 1]->isCrowded()));
            $previousIsLyric = (isset($lines[$key - 1]) && ($lines[$key - 1]->isLyric()));
            $currentIsCrowded = $line->isCrowded();
            $currentIsTooFast = ($line->getCharPerSec() > $this->config->TARGET_CHAR_PER_SEC);
            $currentIsAlreadyOverlapping = ($line->getEnd() > $line->getStart());
            $nextIsLyric = (isset($lines[$key + 1]) && ($lines[$key + 1]->isLyric()));
            $do = false;

            if ((!$previousIsLyric && $previousIsCrowded)
                || (!$nextIsLyric && $currentIsCrowded && $currentIsTooFast)
                || $currentIsAlreadyOverlapping) {
                $do = true;
            }

            if (!$do) {
                continue;
            }

            $echo = $this->printer->warningHeader($line, 'yellow', 'black', 'Raised music lines');
            $line->setText('{\an8}' . $line->getText());

            if (isset($lines[$key - 1])) {
                $echo .= $this->printer->formattedLine($line, $lines[$key - 1], 'dark gray');
            }
            $echo .= $this->printer->formattedLine($line, $line, 'white');
            if (isset($lines[$key + 1])) {
                $echo .= $this->printer->formattedLine($line, $lines[$key + 1], 'dark gray');
            }
            $this->printer->write($echo);
        }

        $this->srtFile->setLines($lines);
    }
}
