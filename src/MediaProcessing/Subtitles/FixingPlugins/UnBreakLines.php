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

class UnBreakLines implements PluginInterface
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
        // SubFixerStats and Utils are part of the plugin interface contract.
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

            if ($line->getBreaksCount() <= 1) {
                continue;
            }
            $doMsg = "";
            $dontMsg = "";

            $line->setShouldUnBreak(false);

            // unbreak if...
            if ($line->getCharCount() < $this->config->MAX_CHAR_UNBREAK) {
                $line->setShouldUnBreak(true);
                //$doMsg = "  [+] Under Char Limit";

                // absolute skips if...
                //                if ($new_line->is_SDH || $new_line->contains_SDH_or_parenthesis) {
                //                    $new_line->do_un_break = false;
                //                    $msg = " - SDH";
                //                }

                // Catch the rest.
                if (preg_match('/(^([=-]).+\1$)/m', $line->getTextCleanStripTags())
                    || preg_match('/(^\[.+]$)/m', $line->getTextCleanStripTags())
                    || preg_match('/(^\(.+\)$)/m', $line->getTextCleanStripTags())) {
                    $line->setShouldUnBreak(false);
                    $dontMsg .= '  [-] Special breaks';
                }
                if (!$this->config->JOIN_DIALOGUE_ENABLED && $line->isSpeakerPerRow()) {
                    $line->setShouldUnBreak(false);
                    $dontMsg .= '  [-] Dialogue breaks';
                }
                if (preg_match('/(^episode)/im', $line->getTextClean())) {
                    $line->setShouldUnBreak(false);
                    $dontMsg .= '  [-] Episode breaks';
                }
            }


            // Echo the message.
            if ($dontMsg || $line->shouldUnBreak()) {
                if (!$line->shouldUnBreak()) {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'cyan',
                        'black',
                        'Skipped line joins',
                        false,
                        'light gray',
                        'black',
                        substr($doMsg, 2),
                    ));
                } else {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'cyan',
                        'black',
                        'Line joining',
                        false,
                        'light gray',
                        'black',
                        substr($doMsg, 2),
                    ));
                }
                $this->printer->write($this->printer->formattedLine($line, $line, 'dark gray'));
                if (!$line->shouldUnBreak()) {
                    $this->printer->write($this->printer->formattedNotice('', '', 'light gray', substr($dontMsg, 2)));
                }
            }

            if ($line->shouldUnBreak()) {
                $text = str_replace("\n", " ", $line->getText());
                $line->setText($text);
                $this->printer->write($this->printer->formattedLine($line, $line, 'cyan'));
            }
        }

        $this->srtFile->setLines($lines);
    }
}
