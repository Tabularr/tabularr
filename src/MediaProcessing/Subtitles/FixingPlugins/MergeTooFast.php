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

class MergeTooFast implements PluginInterface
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
        $skipNext = false;

        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $key += $offset;
            $line->setKey($key);

            if ($skipNext) {
                $skipNext = false;
                continue;
            }

            if (!isset($lines[$key + 1])) {
                continue;
            }

            $nextLine = $lines[$key + 1];

            $errorMsg = "";
            $text = $line->getText();
            $oldCharPerSec = $line->getCharPerSec();
            $nextOldCharPerSec = $nextLine->getCharPerSec();

            if ($line->getCharPerSec() < $this->config->MERGE_OVER_CHAR_PER_SEC
                && $nextLine->getCharPerSec() < $this->config->MERGE_OVER_CHAR_PER_SEC) {
                continue;
            }

            if (!$this->config->MODIFY_LINES_ENABLED
                || $line->isLyric()
                || $line->isParenthesis()
                || $line->hasNote()
                || $nextLine->isLyric()
                || $nextLine->isParenthesis()
                || $nextLine->hasNote()) {
                continue;
            }

            if (($line->containsSdhOrParenthesis() && !$line->isSdh())
                || ($nextLine->containsSdhOrParenthesis() && !$nextLine->isSdh())) {
                $errorMsg = 'Contains SDH or parentheses.';
            }

            if ($line->isSdh() !== $nextLine->isSdh()) {
                $errorMsg = 'Next line is/not SDH.';
            }
            //        if ($line->get_is_lyric() !== $nextLine->get_is_lyric()) {
            //            $errorMsg = "Next line is/not lyric.";
            //        }
            //        if ($line->get_is_an8() !== $nextLine->get_is_an8()) {
            //            $errorMsg = "Next line is/not AN8.";
            //        }

            $gap = $nextLine->getStart() - $line->getEnd();
            if ($gap > $this->config->MERGE_MAX_GAP) {
                $errorMsg = 'Next line is too far. Gap: ' . $gap . ' ms';
            }

            $preDash = '';
            $postDash = '';
            $dot = '';
            $currentIsDash = $line->isDashDialog();
            $nextIsDash = $nextLine->isDashDialog();
            $questionableMerge = false;

            $combine = false;
            $textIsRepeating = (str_contains($line->getTextClean(), $nextLine->getTextClean())
                || str_contains($nextLine->getTextClean(), $line->getTextClean()));

            // Append when the text differs.
            if ($line->getText() !== $nextLine->getText()) {
                $combine = true;
            }
            if ($textIsRepeating && $line->isSdh()) {
                // Special rule for repeating mangled SDH.
                if ($line->getCharCount() > $nextLine->getCharCount()) {
                    $text = $nextLine->getText();
                }
                $combine = false;
            }

            if ($combine) {
                // Add a period when the next line starts with a capital, which catches a
                // change of speaker that is not terminated with . ! or ?
                if (preg_match('/[a-zA-Z0-9]\Z/m', $line->getTextCleanKeepSymbols())
                    && preg_match('/\A[A-Z]/m', $nextLine->getTextCleanKeepSymbols())) {
                    $dot = ".";
                    if (preg_match('/\A[A-Z]/m', $line->getTextCleanKeepSymbols())) {
                        $preDash = $this->config->DASH_DIALOG_STYLE;
                        $currentIsDash = true;
                    }
                }

                // A trailing period means the next line takes a dash.
                if ($dot
                    || $line->isSentenceEnd()
                    || preg_match('/\.{3}\Z/m', $line->getTextClean())) {

                    $postDash = $this->config->DASH_DIALOG_STYLE;
                    $nextIsDash = true;
                    $questionableMerge = true;
                }

                // Add the dashes.
                if ($currentIsDash || $nextIsDash) {
                    $preDash = $this->config->DASH_DIALOG_STYLE;
                    $postDash = $this->config->DASH_DIALOG_STYLE;
                }

                // Skip the dash when the line already carries one.
                if ($line->isDashDialog()) {
                    $preDash = '';
                }
                if ($nextLine->isDashDialog()) {
                    $postDash = '';
                }

                $separator = "\n";
                if (mb_strlen($nextLine->getTextClean()) < $this->config->MERGE_MIN_CHAR_REMOVE_BREAK
                    || mb_strlen($nextLine->getTextClean()) > $this->config->MERGE_MAX_CHAR_REMOVE_BREAK
                    || mb_strlen($line->getTextClean()) < $this->config->MERGE_MIN_CHAR_REMOVE_BREAK
                    || mb_strlen($line->getTextClean()) > $this->config->MERGE_MAX_CHAR_REMOVE_BREAK) {

                    $separator = " ";
                }
                if ($line->isSdh()) {
                    $text = str_replace("\n", " ", $line->getText()) . "\n";
                    $text .= str_replace("{\an8}", "", str_replace("\n", " ", $nextLine->getText()));
                } else {
                    $text = $preDash . str_replace("\n", " ", $line->getText());
                    $text .= $dot . $separator . $postDash . str_replace("\n", " ", $nextLine->getText());
                }
            }

            if ($questionableMerge && $line->getCharPerSec() < $this->config->MERGE_OVER_CHAR_PER_SEC_FORCE) {
                continue;
                //$errorMsg = "Questionable Merge";
            }

            // Find the farthest time to extend to.
            $ideal_end = $line->getStart() + $line->getIdealDuration() + $nextLine->getIdealDuration();
            if ($key + 2 < count($lines)) {
                $next_next_line = $lines[$key + 2];

                if ($ideal_end < $next_next_line->getStart() - $this->config->GAP_BETWEEN_LINES) {
                    $new_end = $ideal_end;
                } else {
                    $new_end = $next_next_line->getStart() - $this->config->GAP_BETWEEN_LINES;
                }
            } else {
                $new_end = $ideal_end; // if end of subtitles anyway, just extend to ideal time
            }
            if ($new_end < $nextLine->getEnd()) {
                $new_end = $nextLine->getEnd();
            }

            $total_new_chars = $line->getCharCount() + $nextLine->getCharCount();
            $total_new_duration = $new_end - $line->getStart();
            if ($total_new_duration === 0) {
                $total_new_duration = 1;
            }
            $charPerSec = $total_new_chars / $total_new_duration * 1000;
            $new_char_per_sec = number_format($charPerSec, 2, '.', '');

            // Weigh a questionable merge.
            if ($questionableMerge
                && abs($new_char_per_sec - $line->getCharPerSec()) < $this->config->MERGE_FORCE_CHAR_PER_SEC_DIFF) {
                $errorMsg = 'Questionable merge: ' . abs($new_char_per_sec - $line->getCharPerSec()) . ' < '
                    . $this->config->MERGE_FORCE_CHAR_PER_SEC_DIFF;
            }

            if ($total_new_chars > $this->config->TOO_MANY_CHARS_SPLIT && $nextLine->getBreaksCount() !== 1) {
                $errorMsg = 'Next line has more than 1 break.';
            }

            if ($errorMsg) {
                $this->printer->write($this->printer->warningHeader($line, 'light red', 'black', 'Skipped line merges'));
                $this->printer->write($this->printer->formattedLine($line, $line, 'dark gray'));
                $this->printer->write($this->printer->formattedLine($line, $nextLine, 'dark gray'));
                $this->printer->write($this->printer->formattedNotice('', '', 'yellow', $errorMsg));
                continue;
            }

            $echo = $this->printer->formattedLine($line, $line, 'dark gray');
            $echo .= $this->printer->formattedLine($line, $nextLine, 'dark gray');

            // Remove the next line from the array.
            $line->absorb($nextLine);
            array_splice($lines, $key + 1, 1);
            $offset--; // IMPORTANT

            $line->setText($text);

            $line->setEnd($new_end);
            $line->setMerged(true);
            $line->setCannotBreak(false);
            $line->setCannotSplit(false); // making sure this merge is splittable in the future
            $this->stats->totalMergedTooFast++;
            $skipNext = true;

            $message = '  [+] Char/sec: ' . $oldCharPerSec . '|' . $nextOldCharPerSec . ' - New char/sec: '
                . $this->printer->color('light green') . $line->getCharPerSec() . $this->printer->color();

            $this->printer->write($this->printer->warningHeader(
                $line,
                'light magenta',
                'black',
                'Fast line merge',
                false,
                'light gray',
                'black',
                substr($message, 2),
            ));

            $this->printer->write($echo);
            $this->printer->write($this->printer->formattedLine($line, $line, 'light magenta'));
        }

        $this->srtFile->setLines($lines);
    }
}
