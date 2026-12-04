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

class RepairOverlappingLyrics implements PluginInterface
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

            if ($key === array_key_last($lines)) {
                continue;
            }
            if (!$line->isLyric()) {
                continue;
            }

            $nextLyricKey = 0;
            $iMax = count($lines);
            if ($iMax - $key > 10) {
                $iMax = $key + 10;
            }
            for ($i = $key + 1; $i < $iMax; $i++) {
                $tmpLine = $lines[$i];
                if (!$tmpLine->isLyric()) {
                    continue;
                }
                if ($line->isAn8() === $tmpLine->isAn8()
                    || !$line->isAn8() === !$tmpLine->isAn8()) {
                    $nextLyricKey = $tmpLine->getKey();
                    break;
                }
            }

            if (!$nextLyricKey) {
                continue;
            }

            $nextLine = $lines[$nextLyricKey];

            if (!$nextLine->isLyric()) {
                continue;
            }

            if ($line->getEnd() <= $nextLine->getStart()) {
                continue;
            }

            $overlap = $line->getEnd() - $nextLine->getStart();
            $line->setEnd($nextLine->getStart() - $this->config->GAP_BETWEEN_LINES);
            $this->stats->totalRepairedOverlapping++;

            $this->printer->write($this->printer->warningHeader(
                $line,
                'brown',
                'black',
                'Overlap repair',
                false,
                '',
                '',
                'Overlap: ' . $overlap,
            ));
            $this->printer->write($this->printer->formattedLine($line, $line, 'brown'));
            $this->printer->write($this->printer->formattedLine($line, $nextLine, 'brown'));
        }

        $this->srtFile->setLines($lines);
    }
}
