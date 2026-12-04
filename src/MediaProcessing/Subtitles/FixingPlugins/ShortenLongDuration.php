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

class ShortenLongDuration implements PluginInterface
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

        if (!$this->config->SHORTEN_LONG_DURATION_ENABLED) {
            return;
        }
        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $line->setKey($key);

            $durationTooLong = false;
            $duration = "";

            if ($line->getDuration() > $this->config->MAX_DURATION && !$line->isLyric()) {
                $durationTooLong = true;
                $duration = $line->getDuration();
                $line->setEnd($line->getStart() + $this->config->MAX_DURATION);
            }
            if ($line->getDuration() > $this->config->MAX_DURATION_MUSIC && $line->isLyric()) {
                $duration = $line->getDuration();
                $durationTooLong = true;
                $line->setEnd($line->getStart() + $this->config->MAX_DURATION_MUSIC);
            }
            if ($durationTooLong) {
                $echo = $this->printer->warningHeader(
                    $line,
                    'red',
                    'black',
                    'Long duration',
                    false,
                    '',
                    '',
                    'Duration: ' . $duration . ' ms',
                );
                $echo .= $this->printer->formattedLine($line, $line, 'light gray');
                $this->printer->write($echo);
                $this->reports->addDurationTooLong("\n" . trim($echo) . "\n" . $this->printer->color("dark gray")
                    . basename($this->srtFile->realPath) . $this->printer->color() . "\n\n");
            }
        }

        $this->srtFile->setLines($lines);
    }
}
