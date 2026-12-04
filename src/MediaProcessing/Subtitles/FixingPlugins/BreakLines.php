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

class BreakLines implements PluginInterface
{
    private SrtFile $srtFile;

    public function __construct(
        private readonly SubFixerOptions      $config,
        private readonly ConsoleReportPrinter $printer,
        FixReportCollector           $reports,
        private readonly SubFixerTextTools    $utils,
        SrtLineFactory               $srtLineFactory,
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
        $beforeSplit = $options['before_split'] ?? false;

        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $line->setKey($key);

            $newBreakCreated = false;
            $line->setShouldBreak(false);
            $line->setShouldForceBreak(false);
            $doMsg = '';
            $dontMsg = '';
            $errorMsg = '';
            $forcedMsg = '';

            // break if...
            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_BREAK) {
                $line->setShouldBreak(true);

                if (str_contains($line->getText(), "\n")) {
                    $line->setShouldBreak(false);
                }
            }


            // force break if...
            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_FORCE_BREAK) {
                $line->setShouldBreak(true);
                $line->setShouldForceBreak(true);
                $forcedMsg .= '  [+] Chars: ' . $line->getCharCount() . ' > ' . $this->config->TOO_MANY_CHARS_FORCE_BREAK;
                $doMsg .= '  [+] Chars: ' . $line->getCharCount() . ' > ' . $this->config->TOO_MANY_CHARS_FORCE_BREAK;
            }
            if ($line->getBreakRatio() < $this->config->MIN_RATIO_BREAK) {
                if (!$line->isDashDialog()) {
                    $line->setShouldBreak(true);
                } else {
                    $line->setShouldBreak(false);
                    $dontMsg .= '  [-] Dialog';
                }
                if ($line->getCharCount() > $this->config->MIN_RATIO_MIN_CHARS_FORCE_BREAK) {
                    $line->setShouldBreak(true);
                }
                if ($line->getBreakRatio() < $this->config->MIN_RATIO_FORCE_BREAK) {
                    $line->setShouldForceBreak(true);
                    $forcedMsg .= '  [+] Ratio: ' . $line->getBreakRatio() . ' < ' . $this->config->MIN_RATIO_FORCE_BREAK;
                }
                $doMsg .= '  [+] Ratio: ' . $line->getBreakRatio() . ' < ' . $this->config->MIN_RATIO_BREAK;
            }
            if ($line->isTopHeavy()) {
                $line->setShouldBreak(true);
                $line->setShouldForceBreak(true);
                $doMsg .= '  [+] Top Heavy';
                $forcedMsg .= '  [+] Top Heavy';
            }
            if ($line->getLongestBreak() > $this->config->TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK) {
                $line->setShouldBreak(true);
                $line->setShouldForceBreak(true);
                $doMsg .= '  [+] Break Chars: ' . $line->getLongestBreak() . ' > ' . $this->config->TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK;
                $forcedMsg .= '  [+] Break Chars: ' . $line->getLongestBreak() . ' > ' . $this->config->TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK;
            }
            if ($line->getBreaksCount() > 2) {
                $line->setShouldBreak(true);
                $line->setShouldForceBreak(true);
                $doMsg .= '  [+] Break Count: ' . $line->getBreaksCount();
                $forcedMsg .= '  [+] Break Count: ' . $line->getBreaksCount();
            }

            if ($line->shouldBreak() && preg_match('/(^[\[(=-].+[\])=-]$)/m', $line->getTextCleanStripTags())) {
                $line->setShouldBreak(false);
                $dontMsg .= '  [-] Special Break';
                if ($line->getLongestBreak() > $this->config->TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK) {
                    $line->setShouldBreak(true);
                }
            }

            // A dialogue the split left as one cue keeps one speaker per row.
            if ($line->shouldBreak() && !$beforeSplit && !$this->config->JOIN_DIALOGUE_ENABLED && $line->isSpeakerPerRow()) {
                $line->setShouldBreak(false);
                $dontMsg .= '  [-] Dialogue breaks';
            }

            // Authored lines stay as written while every one fits the wrap length.
            if ($line->shouldBreak() && $this->config->KEEP_LINE_BREAKS_ENABLED && $line->getBreaksCount() > 1
                && $line->getLongestBreak() <= $this->config->TOO_MANY_CHARS_BREAK) {
                $line->setShouldBreak(false);
                $dontMsg .= '  [-] Line breaks kept';
            }

            // absolute skips if...
            if (!$this->config->BREAK_LONG_LINES_ENABLED) {
                $line->setShouldBreak(false);
                $dontMsg .= '  [-] Break long lines disabled.';
            }
            if ($line->cannotBreak()) {
                $line->setShouldBreak(false);
                $doMsg = '';
                $dontMsg = '';
            }

            // No force break.
            if ($beforeSplit) {
                $line->setShouldForceBreak(false);
                if ($line->shouldBreak() && $line->isDashDialog()) {
                    $line->setShouldBreak(false);
                    $dontMsg = '  [-] Dash dialog. Will be split later.';
                }
            }

            // Echo the message.
            if ($doMsg || $dontMsg || $line->shouldBreak()) {
                if (!$line->shouldBreak()) {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'light cyan',
                        'black',
                        'Skipped line wraps',
                        false,
                        'light gray',
                        'black',
                        substr($doMsg, 2),
                    ));
                } else {
                    $this->printer->write($this->printer->warningHeader(
                        $line,
                        'light cyan',
                        'black',
                        'Line wrapping',
                        false,
                        'dark gray',
                        'black',
                        substr($doMsg, 2),
                    ));
                }
                $this->printer->write($this->printer->formattedLine($line, $line, 'dark gray'));
                if (!$line->shouldBreak()) {
                    $this->printer->write($this->printer->formattedNotice('', '', 'light gray', substr($dontMsg, 2)));
                }
            }

            if (!$line->shouldBreak()) {
                continue;
            }

            if ($line->isAn8()) {
                $halfWay = (int) (mb_strlen($line->getText()) / 2) + mb_strlen('{/an8}'); //account for '{/an8} <i>'
            } else {
                $halfWay = (int) ($line->getCharCount() / 2);
            }

            if ($line->shouldForceBreak()) {
                $vRegexArray = $this->utils->getSentenceSplittingRegex('forced_break');
            } else {
                $vRegexArray = $this->utils->getSentenceSplittingRegex('break');
            }

            $breaks = [];

            foreach ($vRegexArray as $type => $vRegex) {
                foreach ($vRegex as $Regex) {

                    // Move the halfway point when nothing else worked.
                    if (preg_match('/(\+|-)(\d+)/m', $Regex, $matches)) {
                        if (count($matches) > 1) {
                            list(, $operation, $number) = $matches;
                            $number = (int) $number;
                            if ($operation === '+') {
                                $halfWay += $number;
                            }
                            if ($operation === '-') {
                                $halfWay -= $number;
                            }
                            $Regex = ' ';
                        }
                    }

                    $breaks = preg_split('/.{0,' . $halfWay . '}' . $Regex . '\K/isum', $line->getText());
                    if ($breaks === false) {
                        continue;
                    }

                    $breaks = $this->utils->removeEmptyBreaks($breaks); // remove all empty breaks

                    // This can break into three parts or more. Build the breaks by
                    // looping through the matches and appending them.

                    if (count($breaks) <= 1) {
                        continue;
                    }

                    $str = $this->getBestBreak($line, array_values($breaks), $type, $errorMsg);

                    if ($str !== '') {
                        $line->setCannotBreak(false);
                        $line->setText($str);
                        $newBreakCreated = true;

                        $this->printer->write($this->printer->formattedLine($line, $line, 'light cyan'));

                        if ($line->isForcedBreak()) {
                            $this->printer->write($this->printer->formattedNotice('light red', 'Forced line wrap', 'dark gray', substr($forcedMsg, 2)));
                        }
                        break 2; //exit the regex loop
                    }
                }
            }

            if (!$newBreakCreated) {
                if (!$beforeSplit) {
                    $line->setCannotBreak(true);
                    $this->printer->write($this->printer->formattedNotice('light red', 'Line wrap failure', 'light gray', $errorMsg));
                } else {
                    $this->printer->write($this->printer->formattedNotice('', '', 'light gray', 'Warning: the line break is delayed until a later pass.'));
                }
            }
        }

        // do not forget this
        $this->srtFile->setLines($lines);
    }

    /**
     * @param SrtLine $line
     * @param list<string> $breaks
     * @param string $type
     * @param string $errorMsg
     * @return string
     */
    private function getBestBreak(SrtLine $line, array $breaks, string $type, string &$errorMsg): string
    {
        $result = '';

        foreach ($breaks as $key2 => $break) {
            $tryBreaks = $breaks;

            $str = '';
            $newTryBreaks = [];
            foreach ($tryBreaks as $key3 => $tryBreak) {
                if ($key2 === $key3) {
                    $newTryBreaks[] = trim(trim($str) . ' ' . $tryBreak);
                    $str = '';
                } else {
                    $str .= trim($tryBreak) . ' ';
                }
            }
            if ($str !== '') {
                $newTryBreaks[] = trim($str);
            }
            $tryBreaks = $newTryBreaks;

            // Take the longest.
            $longest = 0;
            foreach ($tryBreaks as $tryBreak) {
                $clean = trim($this->utils->cleanLine($tryBreak));
                if (mb_strlen($clean) > $longest) {
                    $longest = mb_strlen($clean);
                }
            }

            $str = '';
            if (count($tryBreaks) <= 1) {
                continue;
            }

            // is_top_heavy
            $ratio = number_format((float) (mb_strlen($tryBreaks[1]) / mb_strlen($tryBreaks[0])), 2, '.', '');
            if ($ratio < $this->config->MIN_RATIO_TOP_HEAVY && !$line->isDashDialog()) {
                $errorMsg = 'Top heavy. Ratio: ' . $ratio;
                continue;
            }

            foreach ($tryBreaks as $tryBreak) {
                $count = mb_strlen(trim($this->utils->cleanLine($tryBreak)));

                if ($type !== 'forced_break') {
                    if ($count < $this->config->MIN_CHAR_BREAK) {
                        $errorMsg = 'Break did not meet minimum character break: ' . $count . ' < ' . $this->config->MIN_CHAR_BREAK;
                        $str = '';
                        continue 2;
                    }
                    if ($count / $longest < $this->config->MIN_RATIO_BREAK) {
                        $errorMsg = 'Break did not meet minimum ratio break: ' . $count / $longest . ' < ' . $this->config->MIN_RATIO_BREAK;
                        $str = '';
                        continue 2;
                    }
                    if ($count > $this->config->TOO_MANY_CHARS_BREAK) {
                        $errorMsg = 'Break exceeds maximum ideal limit: ' . $count . ' > ' . $this->config->TOO_MANY_CHARS_BREAK;
                        $str = '';
                        continue 2;
                    }
                } else {
                    $line->setForcedBreak(true);
                }

                if ($line->getBreaksCount() > 1 && $count / $longest < $line->getBreakRatio()) {
                    $errorMsg = 'The original break ratio is better: ' . $count / $longest . ' < ' . $line->getBreakRatio();
                    $str = '';
                    continue 2;
                }
                $str .= trim(str_replace("\n", " ", $tryBreak)) . "\n";
            }
            // Leave the loop once a good result is found.
            $result = $str;
            break;
        }
        return trim($result);
    }


}
