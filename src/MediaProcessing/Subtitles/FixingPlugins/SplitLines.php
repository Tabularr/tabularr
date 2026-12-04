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

class SplitLines implements PluginInterface
{
    private SrtFile $srtFile;
    private SubFixerStats $stats;

    private bool $origIsAn8;
    private int $origCharCount;
    private int $origDuration;
    private int $offset;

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

        $this->offset = 0;

        foreach ($lines as $key => $line) {
            $key = (int) $key + $this->offset;
            $line->setKey($key);

            $this->origDuration = $line->getDuration();
            $this->origCharCount = $line->getCharCount();
            $this->origIsAn8 = $line->isAn8();

            $newSplitCreated = false;
            $line->setShouldSplit(false);
            $line->setShouldForceSplit(false);
            $doMsg = "";
            $dontMsg = "";
            $errorMsg = "";
            $forcedMsg = "";

            // split if...
            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_SPLIT) {
                $line->setShouldSplit(true);
                $doMsg .= '  [+] Chars: ' . $line->getCharCount() . ' > ' . $this->config->TOO_MANY_CHARS_SPLIT;
                if ($line->getCharPerSec() > $this->config->DO_NOT_SPLIT_PAST_CHAR_PER_SEC) {
                    $line->setShouldSplit(false);
                    $dontMsg .= '  [-] Char/sec: ' . $line->getCharPerSec() . ' > ' . $this->config->DO_NOT_SPLIT_PAST_CHAR_PER_SEC;
                }
            }

            if ($line->getCharPerSec() < $this->config->SPLIT_UNDER_CHAR_PER_SEC
                && $line->getCharCount() > $this->config->SPLIT_UNDER_CHAR_PER_SEC_OVER_CHARS) {
                $line->setShouldSplit(true);
                $doMsg .= '  [+] Too slow & too many chars';
            }

            // force split if...
            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_FORCE_SPLIT) {
                $line->setShouldSplit(true);
                $line->setShouldForceSplit(true);
                $doMsg .= '  [+] Chars: ' . $line->getCharCount() . ' > ' . $this->config->TOO_MANY_CHARS_FORCE_SPLIT;
                $forcedMsg .= '  [+] Chars: ' . $line->getCharCount() . ' > ' . $this->config->TOO_MANY_CHARS_FORCE_SPLIT;
            }
            if ($line->getBreaksCount() > 1) {
                if ($line->getLongestBreak() > $this->config->TOO_MANY_CHARS_IN_BREAK_SPLIT) {
                    $line->setShouldSplit(true);
                    $doMsg .= '  [+] Break Chars: ' . $line->getLongestBreak() . ' > ' . $this->config->TOO_MANY_CHARS_IN_BREAK_FORCE_SPLIT;
                }
                if ($line->getBreakRatio() < $this->config->MIN_RATIO_FORCE_SPLIT
                    && $line->getCharCount() > $this->config->MIN_RATIO_MIN_CHARS_FORCE_SPLIT) {
                    $line->setShouldSplit(true);
                    $doMsg .= '  [+] Ratio: ' . $line->getBreakRatio() . ' < ' . $this->config->MIN_RATIO_FORCE_SPLIT;
                }
            }

            // do something about dialogs merged awkwardly
            if (str_contains($line->getTextClean(), " - ")) {
                if ($line->getLongestBreak() > $this->config->TOO_MANY_CHARS_IN_BREAK_FORCE_SPLIT) {
                    $line->setShouldSplit(true);
                    $line->setShouldForceSplit(true);
                    $doMsg .= '  [+] Dialog found in the middle';
                    $forcedMsg .= '  [+] Dialog found in the middle';
                }
            }

            if ($line->shouldSplit()
                && $line->getCharCount() < $this->config->TOO_MANY_CHARS_FORCE_SPLIT
                && preg_match('/(^[\[(=-].+[\])=-]$)/m', $line->getText())) {
                $line->setShouldSplit(false);
                $dontMsg .= '  [-] Special Breaks';
            }

            // absolute skips if...
            if ($line->hasNote()) {
                $line->setShouldSplit(false);
                $dontMsg .= '  [-] Has SDH.';
            }
            if (!$this->config->SPLIT_LONG_LINES_ENABLED) {
                $line->setShouldSplit(false);
                $dontMsg .= '  [-] Split long lines disabled.';
            }
            if (!$this->config->MODIFY_LINES_ENABLED) {
                $line->setShouldSplit(false);
                $dontMsg .= '  [-] Modify lines disabled.';
            }
            if ($line->cannotSplit()) {
                $line->setShouldSplit(false);
                $dontMsg = '';
                $doMsg = '';
            }

            // echo msg
            if ($doMsg || $dontMsg || $line->shouldSplit()) {
                //echo "-------------------------------------------------------------------------------------\n";
                if (!$line->shouldSplit()) {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'light green',
                        'black',
                        'Skipped line splits',
                        false,
                        'light gray',
                        'black',
                        substr($doMsg, 2),
                    ));
                } else {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'light green',
                        'black',
                        'Line splitting',
                        false,
                        'dark gray',
                        'black',
                        substr($doMsg, 2),
                    ));
                }
                $this->printer->write($this->printer->formattedLine($line, $line, 'dark gray'));
                if (!$line->shouldSplit()) {
                    $this->printer->write($this->printer->formattedNotice('', '', 'light gray', substr($dontMsg, 2)));
                }
            }

            if (!$line->shouldSplit()) {
                $line->setCannotSplit(true);
                continue;
            }

            $halfWay = (int) ($line->getCharCount() / 2);

            if ($line->shouldForceSplit()) {
                $vRegexArray = $this->utils->getSentenceSplittingRegex('forced_split');
            } else {
                $vRegexArray = $this->utils->getSentenceSplittingRegex('split');
            }

            foreach ($vRegexArray as $type => $vRegex) {
                foreach ($vRegex as $Regex) {
                    $splits = preg_split('/.{0,' . $halfWay . '}' . $Regex . '\K/isum', $line->getText());
                    if ($splits === false) {
                        continue;
                    }

                    // remove all empty splits
                    $splits = $this->utils->removeEmptyBreaks($splits);

                    // sometimes this will split into 3+ parts
                    // for really long lines the next Split_Lines() will split them further

                    // get the splits
                    $splits = $this->getBestSplit($line, $splits, $type, $errorMsg);
                    if (!$splits) {
                        continue;
                    }

                    // start creating lines
                    $newSplitCreated = $this->createSplit($lines, $line, $splits, $forcedMsg);
                    //exit regex loop
                    if ($newSplitCreated) {
                        $this->stats->totalSplitTooLong++;
                        break 2;
                    }
                }
            }

            if (!$newSplitCreated) {
                $line->setCannotSplit(true);
                $this->printer->write($this->printer->formattedNotice(
                    'light red',
                    'Line split failure',
                    'light gray',
                    $errorMsg ?: 'No punctuation found to split.',
                ));
            }
        }

        /** @var array<int|string, SrtLine> $lines */
        $this->srtFile->setLines($lines);
    }

    /**
     * @param array<int|string, mixed> $lines
     * @param SrtLine $line
     * @param string[] $splits
     * @param string $forcedMsg
     * @return bool
     */
    private function createSplit(array &$lines, SrtLine $line, array $splits, $forcedMsg): bool
    {
        $newSplitCreated = false;
        $echo = "";
        $origStart = $line->getStart();
        $origEnd = $line->getEnd();

        $newLine = clone $line;

        foreach ($splits as $splitKey => $split) {

            $text = trim($split);

            // remove line breaks
            // Keep the line breaks when the new line starts with a dash.
            $text = preg_replace('/\n(?!\s{0,32}+[-[({])/um', " ", $text) ?? '';
            $text = trim($text);
            $clean = $this->utils->cleanLine($text);

            // remove dash if merged
            if ($line->isMerged() && str_starts_with($clean, "-")) {
                $text = preg_replace('/\A' . $this->config->DASH_DIALOG_STYLE . '/m', "", $text);
            }

            // add dash if original line is dash dialog
            if ($line->isDashDialog() && !str_starts_with($clean, "-")) {
                $text = $this->config->DASH_DIALOG_STYLE . $text;
            }

            // make sure to add {\an8} for lyrics
            // add this after new_line_formatting to repair musical notes and italic tags first
            if ($this->config->MOVE_LYRICS_UP_ENABLED && $this->origIsAn8 && !str_starts_with((string) $text, '{\an8}')) {
                $text = '{\an8}' . $text;
            }


            // start new line
            if ($splitKey === array_key_first($splits)) {

                array_splice($lines, $line->getKey() + 1, 0, [$newLine]);
                $this->offset++; // IMPORTANT

                $newLine->setKey($line->getKey() + 1);
                $percentage = mb_strlen($this->utils->cleanLine((string) $text)) / $this->origCharCount;
                $newLine->setStart((int) ($origStart + ($this->origDuration * $percentage) + $this->config->GAP_BETWEEN_LINES));
                $newLine->setEnd($origEnd);

                $line->setEnd($newLine->getStart() - $this->config->GAP_BETWEEN_LINES);

                $newSplitCreated = true;

            } else {
                $line = $newLine;
            }

            $line->setText((string) $text);
            $line->setCannotBreak(false); // allow to be broken
            $line->setCannotSplit(false); // allow to be split

            $echo .= $this->printer->formattedLine($line, $line, 'light green');

            if ($splitKey === array_key_last($splits)) {
                $this->printer->write($echo);
                // This appends to $echo after it has been written, and $echo is not
                // written again, so the "Forced line split" notice does not reach the console.
                // Printing it would be a behavior change.
                if ($line->isForcedSplit()) {
                    $echo .= $this->printer->formattedNotice(
                        'white',
                        'Forced line split',
                        'dark gray',
                        substr($forcedMsg, 2),
                    );
                    $echo .= "\n";
                }
            }
        }
        return $newSplitCreated;
    }

    /**
     * @param SrtLine $line
     * @param string[] $splits
     * @param string $type
     * @param string $errorMsg
     * @return string[]
     */
    private function getBestSplit(SrtLine $line, array $splits, string $type, string &$errorMsg): array
    {
        $newTrySplits = [];
        $errorMsg = '';

        if (count($splits) <= 1) {
            return [];
        }

        foreach ($splits as $key => $split) {
            $trySplits = $splits;

            $str = '';
            $newTrySplits = [];

            foreach ($trySplits as $key2 => $trySplit) {
                $trySplit = str_replace("\n", " ", $trySplit);
                if ($key === $key2) {
                    $newTrySplits[] = trim(trim($str) . ' ' . $trySplit);

                    // reset
                    $str = '';
                } else {
                    $str .= trim($trySplit) . ' ';
                }
            }
            if ($str !== '') {
                $newTrySplits[] = trim($str);
            }
            $trySplits = $newTrySplits;

            if (count($trySplits) <= 1) {
                return [];
            }

            // check if splits have sufficient length
            $newTrySplits = [];
            foreach ($trySplits as $tryKey => $trySplit) {
                $clean = trim($this->utils->cleanLine($trySplit));
                if (mb_strlen($clean) < $this->config->ABSOLUTE_MIN_CHAR_SPLIT) {
                    $errorMsg = 'Below the absolute character limit: ' . $this->config->ABSOLUTE_MIN_CHAR_SPLIT;
                    $newTrySplits = [];
                    continue 2;
                }
                $do = false;

                if (mb_strlen($clean) > $this->config->MIN_CHAR_SPLIT) {
                    $do = true;
                } elseif ($line->getLongestBreak() > $this->config->TOO_MANY_CHARS_IN_BREAK_SPLIT && $line->isMerged()) {
                    $do = true;
                }

                if ($type === 'forced_split' && $line->shouldForceSplit()) {
                    $do = true;
                    if (mb_strlen($clean) < $this->config->MIN_CHAR_SPLIT && $line->getCharCount() < $this->config->TOO_MANY_CHARS_FORCE_SPLIT) {
                        $do = false;
                    }
                }
                if ($line->isDashDialog()) {
                    $do = true;
                }

                if ($do) {
                    $newTrySplits[] = $trySplit;
                    if ($type === 'forced_split' && $line->shouldForceSplit()) {
                        $line->setForcedSplit(true);
                    }
                } else {
                    $errorMsg = 'Lower than ideal char limit: ' . $this->config->MIN_CHAR_SPLIT;
                    $newTrySplits = [];
                    continue 2;
                }

                if (count($newTrySplits) > 1 && $tryKey === array_key_last($trySplits)) {
                    break 2; // exit loop if a good result is found
                }
            }
        }
        return $newTrySplits;
    }
}
