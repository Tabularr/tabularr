<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * The one class in SubFixer allowed to write to the console.
 *
 * Everything else, the 16 plugins, SrtFile and SrtLine's collaborators, builds a string
 * and hands it here. `phpstan.neon` enforces that: the NoEchoForLoggingRule allowlist for
 * this namespace holds this class alone, so a stray `echo` anywhere else in
 * `App\MediaProcessing\Subtitles\Fixing` is a build error. What lives here is presentation
 * only. {@see SrtFinalizer} builds the SRT text and {@see FixReportCollector} accumulates
 * the report buffers.
 *
 * `warningHeader()`, `formattedLine()` and `formattedNotice()` build a string. `write()`,
 * `printPregReplace()`, and `printFileReport()` emit one.
 *
 * A silent printer builds and emits nothing. A preview asks for one, because nobody reads the
 * report of a preview, and the report of a long subtitle is twenty times the size of its text.
 */
class ConsoleReportPrinter
{
    public function __construct(
        private readonly SubFixerOptions   $config,
        private readonly SubFixerTextTools $utils,
        private readonly bool              $silent = false,
    ) {}

    /**
     * Emit a pre-built string. The sanctioned way for the rest of the namespace to
     * reach the console.
     */
    public function write(string $text): void
    {
        if (!$this->silent) {
            echo $text;
        }
    }

    /** The per-file report: this file's totals table. */
    public function printFileReport(SubFixerStats $fileStats): void
    {
        if ($this->silent) {
            return;
        }
        echo PHP_EOL;

        $this->printStatsTable($fileStats);
    }

    /**
     * One percentage cell of the totals table, guarded against the empty-file case.
     *
     * Every percentage row divides by `newTotalLines`. That is 0 whenever a file's cues are
     * all removed, which `remove_translator_notes` over a notes-only file reaches, and a
     * bare division there raises an uncaught DivisionByZeroError that kills the run
     * mid-report. 0/0 is undefined rather than zero, so it prints as a dash. "0.00%" would
     * be indistinguishable from a file that had none of these.
     *
     * The padding width matches the '%' rows, so the table's alignment is unchanged.
     */
    private function percentColumn(int $count, int $total): string
    {
        if ($total === 0) {
            return str_pad('-', 8);
        }

        return str_pad(number_format($count / $total * 100, 2) . '%', 8);
    }

    /** This file's totals table, and the notices that follow it. */
    private function printStatsTable(SubFixerStats $stats): void
    {
        echo str_pad('Total lines', 32)
            . str_pad((string) $stats->totalLines, 6) . PHP_EOL;
        echo '---------------------------------------------' . PHP_EOL;

        echo str_pad('Short lines', 32)
            . str_pad((string) $stats->totalShort, 6)
            . $this->percentColumn($stats->totalShort, $stats->newTotalLines) . PHP_EOL;

        echo str_pad('Modified lines', 32)
            . str_pad((string) $stats->totalModified, 6)
            . $this->percentColumn($stats->totalModified, $stats->newTotalLines) . PHP_EOL;

        echo str_pad('Lines at maximum gap', 32)
            . str_pad((string) $stats->totalMaxGapReached, 6)
            . $this->percentColumn($stats->totalMaxGapReached, $stats->newTotalLines) . PHP_EOL;

        echo str_pad('Dialogue lines', 32)
            . str_pad((string) $stats->totalDialogue, 6)
            . $this->percentColumn($stats->totalDialogue, $stats->newTotalLines) . PHP_EOL;

        echo $this->color('blue');

        echo str_pad('Lyrics lines', 32)
            . str_pad((string) $stats->totalLyrics, 6)
            . $this->percentColumn($stats->totalLyrics, $stats->newTotalLines) . $this->color() . PHP_EOL;

        echo str_pad('Unchanged short lines', 32)
            . str_pad((string) $stats->totalShort, 6)
            . $this->percentColumn($stats->totalShort - $stats->totalModified, $stats->newTotalLines) . PHP_EOL;

        echo '---------------------------------------------' . PHP_EOL;

        // number_format() returns a string and PHP compares it against 20 numerically. The
        // goldens exercise this branch, and dropping the formatting would shift the
        // rounding boundary: 20.001 rounds to "20.00" and does not warn.
        if ($stats->newTotalLines > 0
            && number_format($stats->newTotalFast / $stats->newTotalLines * 100, 2) > 20) {
            echo 'Warning: more than 20% of new lines exceed the fast reading rate.' . PHP_EOL;
        }

        echo str_pad('Old lines over ' . $this->config->FAST_CHAR_PER_SEC . ' char/sec', 32)
            . str_pad((string) $stats->totalFast, 6)
            . $this->percentColumn($stats->totalFast, $stats->newTotalLines) . PHP_EOL;

        echo str_pad('New lines over ' . $this->config->FAST_CHAR_PER_SEC . ' char/sec', 32)
            . str_pad((string) $stats->newTotalFast, 6)
            . $this->percentColumn($stats->newTotalFast, $stats->newTotalLines) . PHP_EOL;

        echo '---------------------------------------------' . PHP_EOL;

        echo str_pad('Old lines over ' . $this->config->TOO_FAST_CHAR_PER_SEC . ' char/sec', 32)
            . str_pad((string) $stats->totalTooFast, 6)
            . $this->percentColumn($stats->totalTooFast, $stats->newTotalLines) . PHP_EOL;

        echo str_pad('New lines over ' . $this->config->TOO_FAST_CHAR_PER_SEC . ' char/sec', 32)
            . str_pad((string) $stats->newTotalTooFast, 6)
            . $this->percentColumn($stats->newTotalTooFast, $stats->newTotalLines) . PHP_EOL;

        echo '---------------------------------------------' . PHP_EOL;

        echo str_pad('Old long lines ' . $this->config->TOO_MANY_CHARS_SPLIT . ' chars', 32)
            . str_pad((string) $stats->totalTooLong, 6)
            . $this->percentColumn($stats->totalTooLong, $stats->newTotalLines) . PHP_EOL;

        echo str_pad('New long lines ' . $this->config->TOO_MANY_CHARS_SPLIT . ' chars', 32)
            . str_pad((string) $stats->newTotalTooLong, 6)
            . $this->percentColumn($stats->newTotalTooLong, $stats->newTotalLines) . PHP_EOL;

        echo '---------------------------------------------' . PHP_EOL;

        echo str_pad('Old overlapping lines', 32)
            . str_pad((string) $stats->totalOverlapping, 6)
            . $this->percentColumn($stats->totalOverlapping, $stats->newTotalLines) . PHP_EOL;

        if ($stats->newTotalOverlapping) {
            echo $this->color('blue');
        }

        echo str_pad('New overlapping lines', 32)
            . str_pad((string) $stats->newTotalOverlapping, 6)
            . $this->percentColumn($stats->newTotalOverlapping, $stats->newTotalLines) . $this->color() . PHP_EOL;

        echo '---------------------------------------------' . PHP_EOL;

        if ($stats->totalSplitMixed) {
            echo PHP_EOL;
            echo $this->color('cyan') . 'Warning: mixed lines found.' . $this->color() . PHP_EOL;
            echo str_pad('Split mixed lines', 32) . str_pad((string) $stats->totalSplitMixed, 6) . PHP_EOL;
            echo str_pad('Removed split lines', 32) . str_pad((string) $stats->totalSplitRemoved, 6) . PHP_EOL;
            echo '---------------------------------------------' . PHP_EOL;
        }

        if ($stats->totalCrowdedSdh) {
            echo PHP_EOL;
            echo $this->color('cyan') . 'Warning: crowded SDH found.' . $this->color() . PHP_EOL;
            echo str_pad('Crowded SDH', 32) . str_pad((string) $stats->totalCrowdedSdh, 6) . PHP_EOL;
            echo '---------------------------------------------' . PHP_EOL;
        }

        if ($stats->totalDurationTooLong) {
            echo PHP_EOL;
            echo $this->color('cyan') . 'Warning: long durations found.' . $this->color() . PHP_EOL;
            echo str_pad('Long durations', 32) . str_pad((string) $stats->totalDurationTooLong, 6) . PHP_EOL;
            echo '---------------------------------------------' . PHP_EOL;
        }

        if ($stats->totalRepairedOverlapping) {
            echo PHP_EOL;
            echo $this->color('cyan') . 'Warning: overlaps repaired.' . $this->color() . PHP_EOL;
            echo str_pad('Repaired overlaps', 32) . str_pad((string) $stats->totalRepairedOverlapping, 6) . PHP_EOL;
            echo '---------------------------------------------' . PHP_EOL;
        }

        if ($stats->totalLines !== $stats->newTotalLines - $stats->totalEmptyRemoved) {
            echo PHP_EOL;
            echo $this->color('cyan') . 'Warning: the new line count differs.' . $this->color() . PHP_EOL;
            echo str_pad('Old lines', 32) . str_pad((string) $stats->totalLines, 6) . PHP_EOL;
            echo str_pad('New lines', 32) . str_pad((string) $stats->newTotalLines, 6) . PHP_EOL;
            echo '---------------------------------------------' . PHP_EOL;
            echo str_pad('Empty lines', 32) . str_pad('-' . $stats->totalEmptyRemoved, 6) . PHP_EOL;
            if ($stats->totalMergedTooFast) {
                echo $this->color('cyan');
            }
            echo str_pad('Fast line merges', 32) . str_pad('-' . $stats->totalMergedTooFast, 6) . PHP_EOL;
            echo $this->color();
            if ($stats->totalMergedDuplicate) {
                echo $this->color('cyan');
            }
            echo str_pad('Duplicate line merges', 32) . str_pad('-' . $stats->totalMergedDuplicate, 6) . PHP_EOL;
            echo $this->color();
            if ($stats->totalMergedOverlapping) {
                echo $this->color('cyan');
            }
            echo str_pad('Overlapping line merges', 32) . str_pad('-' . $stats->totalMergedOverlapping, 6) . PHP_EOL;
            echo $this->color();
            if ($stats->totalSplitMixed) {
                echo $this->color('cyan');
            }
            echo str_pad('Music line splits', 32) . str_pad('+' . $stats->totalSplitMixed, 6) . PHP_EOL;
            echo $this->color();
            if ($stats->totalSplitTooLong) {
                echo $this->color('cyan');
            }
            echo str_pad('Long line splits', 32) . str_pad('+' . $stats->totalSplitTooLong, 6) . PHP_EOL;
            echo $this->color();
            echo '---------------------------------------------' . PHP_EOL;
            $diff = $stats->newTotalLines - $stats->totalLines;
            $calc_diff = 0 - $stats->totalEmptyRemoved - $stats->totalMergedTooFast - $stats->totalMergedDuplicate
                - $stats->totalMergedOverlapping + $stats->totalSplitMixed + $stats->totalSplitTooLong;
            if ($diff === $calc_diff) {
                $status = 'OK';
            } else {
                $status = 'Error';
            }
            echo str_pad('Line count difference', 32) . str_pad((string) ($stats->newTotalLines - $stats->totalLines), 6) . $status . PHP_EOL;
        }

        echo PHP_EOL;

        echo PHP_EOL . 'Dry run: no files are written.' . PHP_EOL . PHP_EOL;
        if ($this->config->ONLY_MERGE_DUPLICATE) {
            echo PHP_EOL . 'Only duplicate lines merge.' . PHP_EOL . PHP_EOL;
        }
    }

    /**
     * @param string $txt_color
     * @param string $bg_color
     * @return string
     */
    public function color(string $txt_color = '', string $bg_color = ''): string
    {
        if (!$txt_color) {
            return "\e[0m";
        }
        $txt_color = match (strtolower($txt_color)) {
            "black" => "\e[0;30",
            "dark gray" => "\e[1;30",
            "red" => "\e[0;31",
            "light red" => "\e[1;31",
            "green" => "\e[0;32",
            "light green" => "\e[1;32",
            "brown" => "\e[0;33",
            "yellow" => "\e[1;33",
            "blue" => "\e[0;34",
            "light blue" => "\e[1;34",
            "magenta" => "\e[0;35",
            "light magenta" => "\e[1;35",
            "cyan" => "\e[0;36",
            "light cyan" => "\e[1;36",
            "light gray" => "\e[0;37",
            "white" => "\e[1;37",
            default => "\e[0m",
        };

        $bg_color = match (strtolower($bg_color)) {
            "black" => ";40m",
            "red" => ";41m",
            "green" => ";42m",
            "yellow" => ";43m",
            "blue" => ";44m",
            "magenta" => ";45m",
            "cyan" => ";46m",
            "light gray" => ";47m",
            default => "",
        };
        if (!$bg_color) {
            $bg_color = ";40m";
        }
        return $txt_color . $bg_color;
    }


    /**
     * @param SrtLine $line
     * @param string $oldString
     * @param string $newString
     * @param string $codeLine
     * @param string $label
     * @param bool $altColor
     * @return void
     */
    public function printPregReplace(
        SrtLine $line,
        string  $oldString,
        string  $newString,
        string  $codeLine,
        string  $label = '',
        bool    $altColor = false,
    ): void {
        $skip = ['standardize_line_breaks', 'remove_bold_and_underline_tags'];
        if ($this->silent || in_array($label, $skip, false)) {
            return;
        }
        if ($oldString !== $newString) {
            $oldRows = preg_split('/\n/m', $oldString);
            $newRows = preg_split('/\n/m', $newString);
            if (!is_array($oldRows) || !is_array($newRows)) {
                return;
            }
            echo $this->warningHeader(
                $line,
                '',
                '',
                'PREG_REPLACE',
                false,
                'dark gray',
                '',
                'In Code: (' . $codeLine . ')',
            );

            //echo PHP_EOL . str_repeat(" ", 32) . ;
            foreach ($oldRows as $key => $oldRow) {
                if (isset($newRows[$key]) && $oldRow !== $newRows[$key]) {
                    $rows = $this->decoratedDiff($oldRow, $newRows[$key], $altColor);
                    echo str_repeat(' ', $this->config->COLUMN_WIDTH) . $rows[0] . PHP_EOL;
                    echo str_repeat(' ', $this->config->COLUMN_WIDTH) . $rows[1] . PHP_EOL;
                } else {
                    echo str_repeat(' ', $this->config->COLUMN_WIDTH) . $this->color('dark gray') . $oldRow . $this->color() . PHP_EOL;
                    echo str_repeat(' ', $this->config->COLUMN_WIDTH) . $this->color('dark gray') . $oldRow . $this->color() . PHP_EOL;
                }
            }
            echo PHP_EOL;
        }
    }

    /**
     * @param string $old
     * @param string $new
     * @param bool $altColor
     * @return string[]
     */
    public function decoratedDiff(
        string $old,
        string $new,
        bool   $altColor = false,
    ): array {
        //return $new;
        $fromStart = strspn($old ^ $new, "\0");
        $fromEnd = strspn(strrev($old) ^ strrev($new), "\0");

        $oldEnd = strlen($old) - $fromEnd;
        $newEnd = strlen($new) - $fromEnd;

        $start = substr($new, 0, $fromStart);
        $end = substr($new, $newEnd);
        $newDiff = substr($new, $fromStart, $newEnd - $fromStart);
        $oldDiff = substr($old, $fromStart, $oldEnd - $fromStart);

        $bg_color = ($altColor === false ? 'yellow' : 'light gray');


        if ($oldDiff && strlen($oldDiff) <= 8 && strlen($old) === strlen($start . $oldDiff . $end)) {
            $oldResult = $this->color('white') . $start . $this->color('black', 'green') . $oldDiff . $this->color('white') . $end . $this->color();
        } elseif (strlen($end) <= 8 && strlen($old) === strlen($start . $end)) {
            $oldResult = $this->color('white') . $start . $this->color('black', 'green') . $end . $this->color();
        } else {
            $oldResult = $this->color('white') . $old . $this->color();
        }

        if (strlen($new) === strlen($newDiff)) {
            $newResult = $this->color('white') . $newDiff . $this->color();
        } elseif (strlen($new) === strlen($start)) {
            $newResult = $this->color('white') . $start . $this->color();
        } elseif (strlen($new) === strlen($end)) {
            $newResult = $this->color('white') . $end . $this->color();
        } elseif (trim($newDiff) === trim(substr($end, 0, -1))) {
            $newResult = $this->color('white') . $start . $this->color('black', $bg_color) . trim($end) . $this->color();
        } elseif (strlen($new) === strlen($start . $newDiff . $end)) {
            $newResult = $this->color('white') . $start . $this->color('black', $bg_color) . $newDiff . $this->color('white') . $end . $this->color();
        } else {
            $newResult = $this->color('white') . $new . $this->color();
        }

        return [$oldResult, $newResult];

    }

    /**
     * @param SrtLine $line
     * @param string $titleColor
     * @param string $titleBgColor
     * @param string $title
     * @param bool $outputLine
     * @param string $messageColor
     * @param string $messageBgColor
     * @param string $message
     * @return string
     */
    public function warningHeader(
        SrtLine $line,
        string  $titleColor,
        string  $titleBgColor,
        string  $title,
        bool    $outputLine = false,
        string  $messageColor = '',
        string  $messageBgColor = '',
        string  $message = '',
    ): string {
        if ($this->silent) {
            return '';
        }
        $echo = PHP_EOL . PHP_EOL . $this->color($titleColor, $titleBgColor) . str_pad(trim($title), $this->config->COLUMN_WIDTH - 15)
            . $this->color('dark gray') . $line->getTxtStart() . '   ' . $this->color($messageColor, $messageBgColor) . $message . $this->color() . PHP_EOL;

        $echo .= $this->color('light gray') . '-------------------------------------------------------------------------------------' . $this->color() . PHP_EOL;
        if ($outputLine) {
            $echo .= $line->getText() . PHP_EOL . PHP_EOL;
        }
        return $echo;
    }

    /**
     * @param SrtLine $refLine
     * @param SrtLine $line
     * @param string $txtColor
     * @param string|null $str
     * @return string
     */
    public function formattedLine(
        SrtLine $refLine,
        SrtLine $line,
        string  $txtColor = "",
        ?string $str = null,
    ): string {
        if ($this->silent) {
            return '';
        }
        $data = '(' . str_pad((string) $line->getIndex(), 3, '0', STR_PAD_LEFT) . ') ';
        $data .= '(' . substr($this->utils->convertToSeconds($line->getDuration()), 6) . ') ';
        $data .= '(' . str_pad(number_format($line->getCharPerSec(), 2, '.'), 5, '0', STR_PAD_LEFT) . ') ';
        $data .= '(' . str_pad((string) mb_strlen($line->getTextClean()), 3, '0', STR_PAD_LEFT) . ') ';
        $offset = $line->getStart() - $refLine->getStart();
        $data .= '(' . str_pad((string) $offset, 4, '0', STR_PAD_LEFT) . ')';


        $echo = $this->color('dark gray') . str_pad($data, $this->config->COLUMN_WIDTH);
        $echo .= $this->color($txtColor) . preg_replace('/\n/m', PHP_EOL . str_repeat(" ", $this->config->COLUMN_WIDTH), $str ?? $line->getText()) . $this->color() . PHP_EOL;
        $echo .= $this->color('dark gray') . '-------------------------------------------------------------------------------------' . $this->color() . PHP_EOL;
        return $echo;
    }

    /**
     * @param string $noticeColor
     * @param string $notice
     * @param string $txtColor
     * @param string $txt
     * @return string
     */
    public function formattedNotice(
        string $noticeColor = '',
        string $notice = '',
        string $txtColor = '',
        string $txt = '',
    ): string {
        if ($this->silent || (!$notice && !$txt)) {
            return '';
        }
        return $this->color($noticeColor) . str_pad($notice, $this->config->COLUMN_WIDTH) . $this->color($txtColor) . $txt . $this->color() . PHP_EOL;
    }


}
