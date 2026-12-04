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

class MergeOverlapping implements PluginInterface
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
        /** @var list<SrtLine> $lines */
        $lines = array_values($this->srtFile->getLines());

        // A merged cue is checked again against the cue that now follows it, because it can
        // end inside that one too. A second fix would merge them otherwise.
        $key = -1;
        $recheck = false;
        while ($recheck || ++$key < count($lines)) {
            $recheck = false;
            $line = $lines[$key];
            $line->setKey($key);

            if (!isset($lines[$key + 1])) {
                continue;
            }

            $nextLine = $lines[$key + 1];

            $errorMsg = "";
            $text = $line->getText();
            $oldCharPerSec = $line->getCharPerSec();
            $nextOldCharPerSec = $nextLine->getCharPerSec();


            if ($line->getEnd() <= $nextLine->getStart()) {
                continue;
            }
            $overlap = $nextLine->getStart() - $line->getEnd();


            // A top line, such as a sign, shares the screen with the dialogue below it.
            if (!$this->config->MODIFY_LINES_ENABLED
                || $line->isLyric() || $line->isSdh() || $line->isParenthesis() || $line->hasNote() || $line->isAn8()
                || $nextLine->isLyric() || $nextLine->isSdh() || $nextLine->isParenthesis() || $nextLine->hasNote() || $nextLine->isAn8()) {
                continue;
            }
            if ($line->containsSdhOrParenthesis() || $nextLine->containsSdhOrParenthesis()) {
                $errorMsg = 'Contains SDH or parentheses.';
            }

            $preDash = '';
            $postDash = '';
            $dot = '';
            $currentIsDash = $line->isDashDialog();
            $nextIsDash = $nextLine->isDashDialog();
            $questionableMerge = false;

            // Append when the text differs.
            if ($line->getText() !== $nextLine->getText()) {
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
                if ($dot || $line->isSentenceEnd() || preg_match('/\.{3}\Z/m', $line->getTextClean())) {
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
                    $preDash = "";
                }
                if ($nextLine->isDashDialog()) {
                    $postDash = "";
                }

                $separator = "\n";
                if (mb_strlen($nextLine->getTextClean()) < $this->config->MERGE_MIN_CHAR_REMOVE_BREAK
                    || mb_strlen($nextLine->getTextClean()) > $this->config->MERGE_MAX_CHAR_REMOVE_BREAK
                    || mb_strlen($line->getTextClean()) < $this->config->MERGE_MIN_CHAR_REMOVE_BREAK
                    || mb_strlen($line->getTextClean()) > $this->config->MERGE_MAX_CHAR_REMOVE_BREAK) {
                    $separator = " ";
                }
                $text = $preDash . str_replace("\n", " ", $line->getText()) . $dot . $separator . $postDash . str_replace("\n", " ", $nextLine->getText());
            }

            //        if ($questionableMerge && $line->get_char_per_sec() < MERGE_OVER_CHAR_PER_SEC_FORCE) {
            //            continueBatch;
            //            //$errorMsg = "Questionable Merge";
            //        }

            // Find the farthest time to extend to.
            $idealEnd = $line->getStart() + $line->getIdealDuration() + $nextLine->getIdealDuration();
            if ($key + 2 < count($lines)) {
                $nextNextLine = $lines[$key + 2];

                if ($idealEnd < $nextNextLine->getStart() - $this->config->GAP_BETWEEN_LINES) {
                    $newEnd = $idealEnd;
                } else {
                    $newEnd = $nextNextLine->getStart() - $this->config->GAP_BETWEEN_LINES;
                }
            } else {
                $newEnd = $idealEnd; // if end of subtitles anyway, just extend to ideal time
            }
            if ($newEnd < $nextLine->getEnd()) {
                $newEnd = $nextLine->getEnd();
            }

            $totalNewChars = $line->getCharCount() + $nextLine->getCharCount();
            $totalNewDuration = $newEnd - $line->getStart();
            $new_char_per_sec = number_format($totalNewChars / $totalNewDuration * 1000, 2, '.', '');

            // Weigh a questionable merge.
            //        if ($questionableMerge
            //            && abs($new_char_per_sec - $line->get_char_per_sec()) < MERGE_FORCE_CHAR_PER_SEC_DIFF) {
            //            $errorMsg = "Questionable merge: " . abs($new_char_per_sec - $line->get_char_per_sec()) . " < " . MERGE_FORCE_CHAR_PER_SEC_DIFF;
            //        }

            //        if ($totalNewChars > TOO_MANY_CHARS_SPLIT && $nextLine->get_breaks_count() !== 1) {
            //            $errorMsg = "Next line has more than 1 break.";
            //        }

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

            $line->setText($text);

            $line->setEnd($newEnd);
            $line->setMerged(true);
            $line->setCannotBreak(false);
            $line->setCannotSplit(false); // making sure this merge is splittable in the future
            $this->stats->totalMergedOverlapping++;
            $recheck = true;

            $message = '  Overlap: ' . $overlap;

            $this->printer->write($this->printer->warningHeader($line, 'light magenta', 'black', 'Overlapping line merge', false, 'light gray', 'black', substr($message, 2)));
            $this->printer->write($echo);
            $this->printer->write($this->printer->formattedLine($line, $line, 'light magenta'));
        }

        $this->srtFile->setLines($lines);
    }
}
