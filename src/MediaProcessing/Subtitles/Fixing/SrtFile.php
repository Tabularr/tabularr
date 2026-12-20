<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Cleaning\StrayCueNumbers;
use App\MediaProcessing\Subtitles\CueTime;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

class SrtFile
{
    /**
     * One cue: the start time in group 1, the end time in group 2 and the text in group 3.
     *
     * The rest of the timing line, such as coordinates, is skipped, so the text starts on
     * the next line. It ends at whitespace before the next timing line, with or without its
     * cue number, or at the end of the file, where the whitespace is optional. A blank line
     * after the timing line is therefore a cue with no text.
     */
    /** How far from a cue's index a number below its text may be and still be the cue's own. */
    private const int STRAY_NUMBER_VARIANCE = 5;

    public const string CUE_PATTERN = '/' . CueTime::TIMES . CueTime::REST_OF_LINE
        . '(?:\r\n?|\n)(' . CueTime::TEXT . '/su';

    public string $realPath = '';
    /** @var SrtLine[] $lines */
    public array $lines = [];

    /**
     * The finished SRT text for this file, which the caller installs.
     *
     * One per file, not one per run.
     */
    public string $srtText = '';

    public readonly SubFixerStats $fileStats;

    /** Why the file was not read, or null when it was. */
    private ?string $readRefusal = null;

    /** The step whose changes the cues record, or null outside any step. */
    private ?FixReason $fixStage = null;

    /** @var list<TracedCue> The cues as parsed, before any change. */
    private array $sourceCues = [];

    /** @var list<SrtLine> The cues the finalizer removed as empty. */
    private array $droppedLines = [];

    /** The ISO 639-2 code of the language whose repairs this run makes, which {@see RepairLanguageRule} decides once the cues are read, or null for none. */
    private ?string $repairLanguage = null;

    /** Whether this run gets the repairs of English alone, such as a possessive split from its name. */
    private bool $englishRepairs = false;

    /** Whether this run writes question marks back as the music notes they were, which {@see LostMusicNotes} decides once the cues are read. */
    private bool $lostMusicNotes = false;

    /**
     * @param string $realPath
     * @param SubFixerOptions $config
     * @param PluginRegistry $pluginManager
     * @param ConsoleReportPrinter $printer
     * @param SrtFinalizer $finalizer
     * @param SubFixerTextTools $utils
     * @param SrtLineFactory $srtLineFactory
     * @param string|null $sourceText The text to fix in place of the file's, for a preview.
     */
    public function __construct(
        string               $realPath,
        private readonly SubFixerOptions      $config,
        private readonly PluginRegistry        $pluginManager,
        private readonly ConsoleReportPrinter $printer,
        private readonly SrtFinalizer         $finalizer,
        private readonly SubFixerTextTools    $utils,
        private readonly SrtLineFactory       $srtLineFactory,
        /** Which language's repairs of what OCR misreads the subtitle gets, which its text or its name decides once the cues are read. */
        private readonly RepairLanguageRule   $repairLanguageRule,
        /** The subtitle's text when a caller supplies it, so the file at `$realPath` is never read. */
        private readonly ?string              $sourceText = null,
        /**
         * The text of the cues before the clean that ran first, one cue after another, or null when
         * no clean ran. {@see LostMusicNotes} reads it, because the clean turns a lyric written
         * between `#` signs into one between notes, which would hide the notes the subtitle lost.
         */
        private readonly ?string              $textBeforeClean = null,
    ) {
        $this->realPath = $realPath;
        $this->fileStats = new SubFixerStats();

    }

    /**
     * @throws \Exception
     */
    public function process(): void
    {
        $this->printer->write("---------------------------------------------------" . PHP_EOL);
        $this->printer->write("-                                                 -" . PHP_EOL);
        $this->printer->write("-                   SRT retiming                  -" . PHP_EOL);
        $this->printer->write("-                                                 -" . PHP_EOL);
        $this->printer->write("---------------------------------------------------" . PHP_EOL);
        $this->printer->write(PHP_EOL . "Processing file" . PHP_EOL);
        $this->printer->write($this->realPath . PHP_EOL);

        $this->pluginManager->initPlugins($this, $this->fileStats);

        $this->sourceCues = [];
        $this->droppedLines = [];
        $this->readRefusal = null;
        $this->parseLines();
        $cueText = implode("\n", array_map(static fn(TracedCue $cue): string => $cue->text, $this->sourceCues));
        $this->repairLanguage = $this->repairLanguageRule->languageOf($cueText);
        $this->englishRepairs = $this->repairLanguage === 'eng';
        $this->lostMusicNotes = $this->englishRepairs && LostMusicNotes::foundIn($this->textBeforeClean ?? $cueText);
        unset($cueText);
        // No step runs while the text rules do, because each rule records its own reason.
        $this->initLines();
        $this->initStats();
        $this->dropEmptyLines();
        // First, so every later step reads the cues in order and with a start before each end.
        if ($this->config->REPAIR_TIMING_ENABLED) {
            $this->runPlugin('RepairTiming');
        }

        if ($this->config->ONLY_MERGE_DUPLICATE) {
            if ($this->config->MERGE_REPEATING_LINES_ENABLED) {
                $this->runPlugin('MergeRepeatingLines');
                $this->runPlugin('MergeRepeatingLines');
                $this->runPlugin('MergeRepeatingLines');
                $this->runPlugin('MergeRepeatingLines');
                $this->runPlugin('MergeRepeatingLines');
            }
        } else {
            $this->runPlugin('FixMusic');
            $this->runPlugin('FixSdh');
            if ($this->config->MERGE_REPEATING_LINES_ENABLED) {
                $this->runPlugin('MergeRepeatingLines');
            }
            if ($this->config->MERGE_OVERLAPPING_ENABLED) {
                $this->runPlugin('MergeOverlapping');
            }
            $this->runPlugin('MoveMusicUp');
            $this->runPlugin('MoveSdhUp');

            $this->runPlugin('ShortenLongDuration');
            if ($this->config->EXTEND_SHORT_LINES_ENABLED) {
                $this->runPlugin('ModifyTimes');
            }
            if ($this->config->JOIN_SHORT_LINES_ENABLED) {
                $this->runPlugin('UnBreakLines');
            }
            if ($this->config->MERGE_TOO_FAST_ENABLED) {
                $this->runPlugin('MergeTooFast');
            }
            $this->runPlugin('BreakLines', ['before_split' => true]);
            for ($i = 1; $i <= 5; $i++) {
                $this->runPlugin('SplitLines');
            }
            $this->runPlugin('BreakLines');
            if ($this->config->JOIN_SHORT_LINES_ENABLED) {
                $this->runPlugin('UnBreakLines');
            }
            // Again, because a split leaves cues the first extension never saw. Without it a
            // second fix of a fixed subtitle still extends them.
            if ($this->config->EXTEND_SHORT_LINES_ENABLED) {
                $this->runPlugin('ModifyTimes');
            }
            // The lyrics repair first, because a cue it moves out of an overlap is uncrowded,
            // and a second fix would lower it.
            if ($this->config->REPAIR_TIMING_ENABLED) {
                $this->runPlugin('RepairOverlappingLyrics');
            }
            $this->runPlugin('MoveUncrowdedDown');
        }
        // Last of the changing steps, so it also removes the overlaps the steps above made.
        if ($this->config->NO_OVERLAPS_ENABLED) {
            $this->runPlugin('RemoveOverlaps');
        }
        $this->runPlugin('DetectUndesired');

        $this->capitalizeAfterRestructuring();
        $this->srtText = $this->finalizer->finalize($this, $this->fileStats);
        $this->printer->printFileReport($this->fileStats);
        $this->printer->write(PHP_EOL . "done" . PHP_EOL . PHP_EOL);
    }


    /**
     * Run one plugin with its reason as the running step.
     *
     * @param array<string, mixed> $options
     */
    private function runPlugin(string $plugin, array $options = []): void
    {
        $this->fixStage = FixReason::forPlugin($plugin);
        try {
            $this->pluginManager->runPlugin($plugin, $options);
        } finally {
            $this->fixStage = null;
        }
    }

    /** The reason a cue records for a change made now, or null outside any step. */
    public function currentFixReason(): ?FixReason
    {
        return $this->fixStage;
    }

    /** Why the last {@see process()} read no cues from the file, or null when it read them. */
    public function readRefusal(): ?string
    {
        return $this->readRefusal;
    }

    /** Keep a cue the finalizer removes, so its sources stay accounted for. */
    public function recordDroppedLine(SrtLine $line, FixReason $reason): void
    {
        $line->addFixReason($reason, FixStep::STRUCTURE);
        $this->droppedLines[] = $line;
    }

    /**
     * Where each cue of the last {@see process()} came from, which ends the run: each line goes as
     * its cue is traced, because the lines of a long subtitle take more memory than all the rest, and
     * they and this file name each other, so nothing else lets go of them at once.
     */
    public function takeProvenance(): FixProvenance
    {
        $provenance = new FixProvenance($this->sourceCues, self::tracedFrom($this->lines), self::tracedFrom($this->droppedLines));
        $this->sourceCues = [];
        // PHP keeps the memory of the lines for more lines until it is told that none come.
        gc_mem_caches();

        return $provenance;
    }

    /**
     * The cues of the lines, which are taken out of the list one by one.
     *
     * @param array<int|string, SrtLine> $lines
     * @param-out list<SrtLine> $lines
     * @return list<TracedCue>
     */
    private static function tracedFrom(array &$lines): array
    {
        $lines = array_reverse(array_values($lines));
        $cues = [];
        while (($line = array_pop($lines)) !== null) {
            $cues[] = self::traced(count($cues) + 1, $line);
        }

        return $cues;
    }

    private static function traced(int $index, SrtLine $line): TracedCue
    {
        return new TracedCue(
            $index,
            $line->getStart(),
            $line->getEnd(),
            $line->getText(),
            $line->getSourceIndexes(),
            $line->getFixSteps(),
            $line->getFixRules(),
        );
    }

    /** @return array<int|string, SrtLine> */
    public function getLines(): array
    {
        return $this->lines;
    }

    /** @param array<int|string, SrtLine> $lines */
    public function setLines(array $lines): void
    {
        $this->lines = $lines;
    }


    private function initStats(): void
    {
        // Total overlapping cues, for the stats.
        foreach ($this->lines as $key => $line) {
            $line->setKey($key);
            if ($line->isOverlapping()) {
                $this->fileStats->totalOverlapping++;
            }
            if ($line->getCharPerSec() >= $this->config->FAST_CHAR_PER_SEC) {
                $this->fileStats->totalFast++;
            }
            if ($line->getCharPerSec() >= $this->config->TOO_FAST_CHAR_PER_SEC) {
                $this->fileStats->totalTooFast++;
            }
            if ($line->getCharCount() > $this->config->TOO_MANY_CHARS_SPLIT) {
                $this->fileStats->totalTooLong++;
            }
        }
    }

    /**
     * The subtitle text as UTF-8, with each conversion announced on the console.
     *
     * The cue pattern carries /u, and PCRE refuses a /u pattern on a subject that is not
     * valid UTF-8, so an unconverted CP1252 or UTF-16 subtitle reads as zero cues. The rules
     * are {@see SubtitleTextNormalizer}'s, reached statically because this object is built
     * by a factory that wires no logger.
     */
    public static function toUtf8(string $contents, ConsoleReportPrinter $printer, string $fileName = ''): ?string
    {
        $encoding = SubtitleTextNormalizer::byteOrderMarkEncoding($contents);
        if ($encoding !== null) {
            $contents = SubtitleTextNormalizer::byteOrderMarkToUtf8($contents);
        }
        if ($encoding !== null && $encoding !== 'UTF-8') {
            $printer->write(PHP_EOL . 'Converted a ' . $encoding . ' subtitle to UTF-8.' . PHP_EOL);
        }
        $unmarked = SubtitleTextNormalizer::unmarkedUtf16Encoding($contents);
        if ($unmarked !== null) {
            $contents = mb_convert_encoding($contents, 'UTF-8', $unmarked) ?: $contents;
            $printer->write(PHP_EOL . 'Converted a ' . $unmarked . ' subtitle with no byte order mark to UTF-8.' . PHP_EOL);
        }

        if (!mb_check_encoding($contents, 'UTF-8')) {
            $legacy = SubtitleTextNormalizer::legacyToUtf8($contents, $fileName);
            if (!$legacy->isSure) {
                $printer->write(PHP_EOL . 'Error: ' . LegacyEncoding::UNSURE . PHP_EOL);

                return null;
            }
            $printer->write(PHP_EOL . 'Converted a subtitle that was not valid UTF-8, read as ' . $legacy->encoding . '.' . PHP_EOL);
            $contents = $legacy->text;
        }

        return $contents;
    }

    // Add basic info.
    private function parseLines(): void
    {
        $contents = $this->sourceText ?? SubtitleBytes::read($this->realPath);
        if (!is_string($contents)) {
            return;
        }

        $contents = self::toUtf8($contents, $this->printer, basename($this->realPath));
        if ($contents === null) {
            $this->readRefusal = LegacyEncoding::UNSURE;

            return;
        }
        $lines = [];
        $read = 0;
        // One cue at a time, because every match of a long subtitle together takes as much memory
        // as its lines do.
        while (($matched = preg_match(self::CUE_PATTERN, $contents, $found, PREG_OFFSET_CAPTURE, $read)) === 1) {
            $read = $found[0][1] + strlen($found[0][0]);
            $key = count($lines);
            $start = $this->utils->convertToMs($found[1][0]);
            $end = $this->utils->convertToMs($found[2][0]);
            $text = trim($found[3][0]);
            $line = $this->srtLineFactory->createFromCue(
                srtFile: $this,
                key: $key,
                index: $key + 1,
                txtStart: $found[1][0],
                txtEnd: $found[2][0],
                start: $start,
                end: $end,
                text: $text,
            );
            $lines[] = $line;
            $this->sourceCues[] = new TracedCue($key + 1, $start, $end, $text, $line->getSourceIndexes(), []);
        }
        if ($matched === false) {
            // Backtrack limit, most likely: a multi-megabyte cue with no terminator. Zero
            // cues is the same shape as an empty file, and the caller's CueLossGuard check
            // keeps it from being written back. The run still has to report it.
            $this->printer->write(
                PHP_EOL . 'Error: could not scan ' . basename($this->realPath)
                . ' for cues: ' . preg_last_error_msg() . '.' . PHP_EOL,
            );
            $lines = $this->sourceCues = [];
        }

        $this->fileStats->totalLines = count($lines);
        $this->lines = $lines;
    }

    /**
     * The text rules every parsed cue passes through once, in order, each under the option
     * that owns it.
     *
     * A rule under {@see FixReason::TextNormalized}, Repair Text Errors, repairs text that no
     * correct subtitle holds, such as a broken character or an escape code, so a subtitle from
     * a disc or a streaming service passes through it unchanged. A rule under
     * {@see FixReason::TextRestyled}, Restyle Punctuation and Capitals, rewrites text into one
     * style, which suits OCR and fan subtitles and also changes correct text. The other reasons
     * are options of their own. `FixRuleTierTest` holds a correct cue of each kind unchanged by
     * the repairs.
     */
    private function initLines(): void
    {
        $lines = $this->lines;
        $this->markQuotesAcrossCues($lines);
        $numbersAreStray = StrayCueNumbers::inMostCues(
            array_map(static fn(SrtLine $line): array => [$line->getIndex(), $line->getText()], array_values($lines)),
            self::STRAY_NUMBER_VARIANCE,
        );

        /** @var SrtLine[] $lines */
        foreach ($lines as $key => $line) {
            $line->setKey($key);
            $text = $line->getText();

            // Font tags carry the color some broadcasters give each speaker. A tag ends at its own
            // `>`, so a bare `<font>` or a `<font` that no `>` of its own closes never takes the
            // words up to a later tag's `>` with it, which HalfWrittenTags reads the same way.
            $this->applyInitReplacements($line, $text, [
                '/(<font(?:\s[^<>]*)?>|<\/font\s*>)+/iu' => ''], FixRule::FontTags);

            // A music note that a wrong encoding broke, or that a converter wrote as a tag.
            $this->applyInitReplacements($line, $text, [
                '/(�™\?|â™\?|â™ª|в™Є|â™|<s m\/>)/miu' => '♪'], FixRule::BrokenNote);

            // A music note that a code page without one turned into a question mark, in a
            // subtitle whose cues show the signs, before a rule below reads the question mark.
            if ($this->lostMusicNotes) {
                $this->applyInitReplacements($line, $text, LostMusicNotes::replacements(), FixRule::LostNote);
            }

            $this->applyInitReplacements($line, $text, [
                '/[♫♪♬]«/u' => '♪'], FixRule::NoteBeforeGuillemet);

            if ($this->config->OTHER_LYRIC_MARKERS_ENABLED) {
                $this->applyInitReplacements($line, $text, [
                    '/¶/u' => '♪'], FixRule::PilcrowNote);
            }

            // remove chinese characters
            if ($this->config->REMOVE_CHINESE_CHARACTERS_ENABLED) {
                $this->applyInitReplacements($line, $text, [
                    '/\p{Han}/um' => ''], FixRule::ChineseCharacters);
            }

            // Greek text that a wrong character set broke turns back into the Greek it was, and
            // only a run that cannot turn back is removed, as MisreadGreek says.
            $this->applyInitReplacements($line, $text, [
                MisreadGreek::RUN => MisreadGreek::repairRun(...)], FixRule::BrokenGreek);
            $this->applyInitReplacements($line, $text, [
                MisreadGreek::RUN => MisreadGreek::removeLostRun(...)], FixRule::UnrepairableGreek);

            // A space of another kind, such as the no-break space French writes before a
            // question mark, becomes a plain space.
            $this->applyInitReplacements($line, $text, [
                '/[^\H ]|&nbsp;/um' => ' '], FixRule::OtherSpaces);

            // Full-width brackets become ASCII ones, except in Chinese, Japanese, or Korean
            // text, which writes them.
            if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $text) !== 1) {
                $this->applyInitReplacements($line, $text, [
                    '/（/um' => '(',
                    '/）/um' => ')',
                    '/［/um' => '[',
                    '/］/um' => ']'], FixRule::FullWidthBrackets);
            }

            // HTML escape codes, which a player shows as written.
            $this->applyInitReplacements($line, $text, [
                '/&amp;/m'  => '&',
                '/&quot;/m' => "\"",
                '/&lt;/m'   => '<',
                '/&gt;/m'   => '>'], FixRule::HtmlEscapeCodes);

            // An apostrophe that a wrong encoding broke, or written as an escape code.
            $this->applyInitReplacements($line, $text, [
                '/â€™|&#39;/u' => "'"], FixRule::BrokenApostrophe);

            // An ellipsis that a wrong encoding broke, which may also have lost the character
            // between its first and last, as in â¦that's.
            $this->applyInitReplacements($line, $text, [
                '/â(?:€|\x{80})?¦/u' => '…'], FixRule::BrokenEllipsis);

            $this->applyInitReplacements($line, $text, [
                '/`|’/u' => "'"], FixRule::CurlyApostrophe);

            // A quotation mark written as an escape code.
            $this->applyInitReplacements($line, $text, [
                '/\\\\"/u' => "\""], FixRule::EscapedQuotationMark);

            $this->applyInitReplacements($line, $text, [
                '/”|“/u' => "\""], FixRule::CurlyQuotationMarks);

            // Line breaks: a carriage return, and the \N and <br> escape codes of other formats.
            // The spaces beside an escape code go with it, because a row that starts or ends with
            // a space shows nothing more, and a row that starts with one is no row Wrap Long Lines
            // can part.
            $this->applyInitReplacements($line, $text, [
                '/\r\n|\r|\h*(?:\\\\N|(&lt;|&gt;|<)br ?\/?(&lt;|&gt;|>))\h*/im' => "\n"], FixRule::LineBreakCodes);

            // replace weird musical notes
            if (!preg_match('/episode|\bep\./im', $text)) {
                $markers = $this->config->OTHER_LYRIC_MARKERS_ENABLED ? '#*¶~' : '';
                if ($this->config->EQUALS_TO_NOTES_ENABLED) {
                    $markers .= '=';
                }
                if ($markers !== '') {
                    // One pattern serves both options, so the marker that opens the line
                    // names the option that rewrote it.
                    $markerRule = preg_match('/\A\h*(?:\{.+?\})?\h*(<.+?>)?\h*=/u', $text) === 1
                        ? FixRule::EqualsLyricMarkers
                        : FixRule::SymbolLyricMarkers;
                    $this->applyInitReplacements($line, $text, [
                        '/\A\h*(?:\{.+?\})?\h*(<.+?>)?\h*(?:[' . $markers . '])\h*(.+?)\h*(?:[' . $markers . '])\h*(<.+?>)?\h*\Z/sum' => '♪ $1$2$3 ♪'], $markerRule);
                }
            }


            // Perform important character changes before this line.

            // This has to come before any line modification or compression.
            // The header of a WebVTT file, left in a cue by a converter.
            $this->applyInitReplacements($line, $text, [
                '/^WEBVTT$/m' => ''], FixRule::WebVttHeader);

            // replace italics to SDH
            // A lyric's italics are music, which Fix Music writes itself, and not a sound.
            if ($this->config->ITALICS_TO_SDH_ENABLED && preg_match('/[♪♫♬]/u', $text) !== 1) {
                $this->applyInitReplacements($line, $text, [
                    '/<i>/im'   => '[',
                    '/<\/i>/im' => ']'], FixRule::ItalicsToBrackets);
            }

            // The cue's own number, left on a row of its own below its text by a writer that does so
            // in most cues of the subtitle. A number below one cue's text is one a player shows.
            if ($numbersAreStray) {
                $range = $this->generateRegexNumberRange($line->getIndex(), self::STRAY_NUMBER_VARIANCE);
                $this->applyInitReplacements($line, $text, [
                    '/\\n' . $range . '\Z/m' => ''], FixRule::StrayCueNumber);
            }

            // remove line breaks if there are 3 lines
            if (substr_count($text, "\n") >= 2) {
                $this->applyInitReplacements($line, $text, [
                    '/\\n/m' => ' '], FixRule::ThreeRows);
            }

            // remove smileys
            $this->applyInitReplacements($line, $text, [
                '/:\)/m' => ''], FixRule::Smiley);

            // remove bold and underline tags
            $this->applyInitReplacements($line, $text, [
                '/<([bu])>|<\/([bu])>/im' => ''], FixRule::BoldAndUnderline);

            // replace long spaces
            $this->applyInitReplacements($line, $text, [
                '/\h{4,}/um' => ' -- '], FixRule::LongSpace);

            // The repairs of what OCR misreads in the subtitle's language, which the OCR task makes
            // from the same list. A misreading in one language is a word in another, as French
            // writes l' and Italian a lone i, so a subtitle gets only its own language's list.
            foreach (OcrMisreadings::of($this->repairLanguage ?? '') as [$rule, $patterns]) {
                $this->applyInitReplacements($line, $text, $patterns, $rule);
            }

            // fix I"m duck"s can"t I��m I''m
            $this->applyInitReplacements($line, $text, [
                '/(?<=\bi)("|��|\'\')(?=(ll|m|d|ve)\b)/imu'    => '\'',
                '/(?<=\S)("|��|\'\')(?=(d|s|t|re|ve|ll)\b)/mu' => '\''], FixRule::BrokenContraction);

            // standardize tags to lower: <i><b>
            $this->applyInitReplacements($line, $text, [
                '/<(\/?(?:[IB]))>/m' => function (array $matches) {
                    /** @var string[] $matches */
                    return strtolower($matches[0]);
                }], FixRule::TagCase);

            // fix musical lines with symbol wrapping
            $this->applyInitReplacements($line, $text, [
                '/^-+\h*([♫♪♬])/um' => "$1",
                '/([♫♪♬])\h*-+$/um' => "$1"], FixRule::DashBesideNote);

            // Two rows of one lyric, each between notes, become one lyric between two notes.
            // The rows must be apart, by a line break or a tag, so the words of a short lyric
            // such as ♪ La ♪, and a cue of notes alone, stay.
            $this->applyInitReplacements($line, $text, [
                '/\h*([♫♪♬])\h*(?:<\/i>\s*<i>|<br ?\/?>|\R)\h*([♫♪♬])\h*/u' => "\n"], FixRule::LyricRows);

            // A space after the -- of an interruption that runs into the next word, as in
            // gonna--I'm. A -- before punctuation or a quotation mark stays as it is.
            $this->applyInitReplacements($line, $text, [
                '/(?<=[\p{L}\p{N}])--(?=\p{L})/u' => '-- '], FixRule::InterruptionSpace);

            // fix punctuations outside quote
            //            $this->applyInitReplacements($line, $text, [
            //                '/(?<=\S)"([,.])(?=\s|$)/mu' =>  '$1"'], __LINE__);

            // A space after punctuation, and none inside an override code, where a space would
            // change the code, as in {\t(0,500, \frz360)}.
            $regexNotAfter = '$|["\s\].)<!?\'*♫♪♬]';
            $regexNotBeforePeriod = '(?<!\b\w|\W\.|\bno|\d|\bco|\bph)';
            $regexNotAfterPeriod = '(?!(com?|net|org|u(s|k)|gov|edu|me)\b|\d)';
            $this->applyInitReplacements($line, $text, [
                OverrideCodes::skipping('/(' . $regexNotBeforePeriod . '\.' . $regexNotAfterPeriod . '|\!|\?|;)(?!' . $regexNotAfter . ')/ium') => '$1 ',
                // account for time and thousands separator
                OverrideCodes::skipping('/(:|,)(?!' . $regexNotAfter . '|\d)/um')                                                               => '$1 ',
                OverrideCodes::skipping('/(?<=[a-zA-Z])([:,])(?=\d)/m')                                                                         => '$1 ',
                OverrideCodes::skipping('/(?<=\d)([:,])(?=[a-zA-Z])/m')                                                                         => '$1 '], FixRule::SpaceAfterPunctuation);

            // A possessive that OCR split from its name, as in sarah 's fate. Dutch writes 's
            // apart from the word before it, as in dan 's avonds, so this runs only for English.
            if ($this->englishRepairs) {
                $this->applyInitReplacements($line, $text, [
                    '/ \'s /m' => '\'s '], FixRule::SplitPossessive);
            }

            // fix equals to dash with no matching pair
            $this->applyInitReplacements($line, $text, [
                '/^(?:<.+?>|\{.+?\})*=(?!.+=(?:<.+?>|\{.+?\})*($|\Z))/m' => "-"], FixRule::EqualsToDash);

            // fix equals border with no space. =TITLE= -> = TITLE =
            $this->applyInitReplacements($line, $text, [
                '/^=(.+)=$/m' => function (array $matches) {
                    /** @var string[] $matches */
                    return '= ' . trim($matches[1]) . ' =';
                }], FixRule::EqualsBorderSpace);

            // Remove translator notes enclosed in parentheses.
            // This runs before the parenthesis to SDH rewrite below. A translator note is
            // not a sound effect, so it has to be filtered out before parentheticals get
            // classified as SDH, or the rewrite turns "(T/N: …)" into "[T/N: …]" and this
            // paren-only pattern can no longer match it.
            // The (?&bal) recursion keeps the match paren-balanced so it ends at the note's
            // own closing paren. A plain greedy `.+` runs to the last ")" in the cue and
            // takes any following parenthetical, real dialogue included, with it.
            if ($this->config->REMOVE_TRANSLATOR_NOTES_ENABLED) {
                $this->applyInitReplacements($line, $text, [
                    '/(?(DEFINE)(?<bal>\((?:[^()]++|(?&bal))*+\)))'
                    . '\(\s*(?:T\/N|Translation taken from|excerpt from)(?:[^()]++|(?&bal))*+\)/ims' => ''], FixRule::TranslatorNote);
            }

            // convert parenthesis to SDH. (CRYING) -> [CRYING]
            if ($this->config->PARENTHESIS_TO_SDH_ENABLED) {
                $this->applyInitReplacements($line, $text, [
                    '/^\((.+)\)$/m' => function (array $matches) {
                        /** @var string[] $matches */
                        return '[' . trim($matches[1]) . ']';
                    }], FixRule::ParenthesesToBrackets);
            }


            // Save variables that are needed for later changes.
            $line->setText($text);
            // requires Remove spaces before punctuations - retrieve current $text
            $text = $line->getText();


            $previous = $lines[$key - 1] ?? null;
            $this->capitalizeSentenceStarts($line, $text, $previous);

            // standardize tags to lower: <i><b>
            $this->applyInitReplacements($line, $text, [
                '/<(\/?(?:I|B))>/m' => function (array $matches) {
                    /** @var string[] $matches */
                    return strtolower($matches[0]);
                }], FixRule::TagCase);

            $line->setText($text);
        }

        $this->lines = $lines;
    }



    /**
     * Drops the cues with no text before any step reads them, as the finalizer drops the rest.
     *
     * An empty cue still bounds the times of its neighbors, so a cue extended up to one the
     * finalizer then removed would be extended further by a second fix.
     */
    private function dropEmptyLines(): void
    {
        $kept = [];
        foreach ($this->lines as $line) {
            if (!SrtLine::isRemovedAsEmpty($line, $this->config->MODIFY_LINES_ENABLED)) {
                $kept[] = $line;
                continue;
            }
            $this->printer->write($this->printer->warningHeader($line, 'red', 'black', 'Removed Empty Line:'));
            $this->recordDroppedLine($line, FixReason::EmptyRemoved);
            $this->fileStats->totalEmptyRemoved++;
        }
        foreach ($kept as $key => $line) {
            $line->setKey($key);
        }
        $this->lines = $kept;
    }

    /**
     * Capitalizes again over the cues as the steps left them.
     *
     * A split, a merge, or a move gives a cue a new cue before it, and the text normalization
     * capitalized against the old one. Without this pass a second Fix capitalizes what the
     * first one moved.
     */
    private function capitalizeAfterRestructuring(): void
    {
        $previous = null;
        foreach ($this->lines as $line) {
            // The finalizer drops an empty cue, so the cue after it follows the one before.
            if ($this->config->MODIFY_LINES_ENABLED && $line->getTextClean() === '') {
                continue;
            }
            $text = $line->getText();
            $this->capitalizeSentenceStarts($line, $text, $previous);
            if ($text !== $line->getText()) {
                $line->setText($text);
            }
            $previous = $line;
        }
    }

    /**
     * Capitalizes the first word of each sentence in the cue, and its first word after a cue
     * that ends one. Both rewrite correct text, such as the small letter a subtitle writes to
     * continue a sentence from the cue before, so both restyle.
     *
     * A dash that opens the cue is left to the second rule, because its row continues the
     * cue before unless that cue ended a sentence. The second rule capitalizes only a word that
     * tags, a dash, a quotation mark, or a note precede, so a sound description such as
     * [laughs], a word that continues after an ellipsis, and a word that opens with an
     * apostrophe, such as 'ere, keep their small letter.
     */
    private function capitalizeSentenceStarts(SrtLine $line, string &$text, ?SrtLine $previous): void
    {
        // capitalize first letter after punctuations
        if (!preg_match('/Mr\. and Mrs/im', $text)) {
            $regexNotBeforePeriod = '(?<!\b\w|\.|\bdpt|\bdept|\binc|\bcorp|\bjr|\bft|\bin|\betc|\bi\.\e|\be\.g|\ba\.m|\bp\.m)';
            // A dash that opens a row after the first, or that follows text on its row in a cue
            // of dialogue. Elsewhere a dash between words, as in the rest of it - the Psalm, is
            // punctuation inside one sentence.
            $dialogue = preg_match('/\A(?:\{[^}]*\}|<[^>]+>)*-/u', $text) === 1;
            $regexDash = '(?:(?<=\n)|(?<=\n<i>)' . ($dialogue ? '|(?<=\S\h)' : '') . ')(?<!\w-)-';
            $this->applyInitReplacements($line, $text, [
                '/(' . $regexNotBeforePeriod . '\.|\!|\?|' . $regexDash . ')\s+\K\w/ium' => function (array $matches) {
                    /** @var string[] $matches */
                    return strtoupper($matches[0]);
                }], FixRule::SentenceCapital);
        }

        // Capitalize next line if previous line is end of sentence
        if ($previous !== null && $previous->isSentenceEnd()) {
            $this->applyInitReplacements($line, $text, [
                '/\A((?:\{[^}]*\}|<[^>]+>|\s|-|"|¿|¡|[♫♪♬])*)(\p{Ll})/u' => function (array $matches) {
                    /** @var string[] $matches */
                    return $matches[1] . mb_strtoupper($matches[2]);
                }], FixRule::CueStartCapital);
        }
    }

    /**
     * Marks the cues whose quotation marks pair with those of a later cue, so the symbol pass
     * leaves them open as they are.
     *
     * A quotation that runs over several cues, such as a letter read aloud, opens in one cue
     * and closes in a later one, which each of the two shows with one quotation mark. Only a
     * quotation mark that pairs with none stays a mistake the pass repairs.
     *
     * @param array<int|string, SrtLine> $lines
     */
    private function markQuotesAcrossCues(array $lines): void
    {
        $opened = null;
        foreach ($lines as $line) {
            $line->setQuoteSpansCues(false);
            if (preg_match_all('/["“”]/u', $line->getText()) % 2 === 0) {
                continue;
            }
            if ($opened === null) {
                $opened = $line;
                continue;
            }
            $opened->setQuoteSpansCues(true);
            $line->setQuoteSpansCues(true);
            $opened = null;
        }
    }

    /**
     * @param int $number
     * @param int $variance
     * @return string
     */
    private function generateRegexNumberRange(int $number, int $variance): string
    {
        $lower = max(0, $number - $variance); // Prevent negative numbers
        $upper = $number + $variance;
        $numbers = range($lower, $upper);
        return '\b(' . implode('|', $numbers) . ')\b';
    }

    /**
     * Applies one rule's patterns to a cue's text, and keeps the change only when it passes
     * {@see BracketBalance}, so no rule leaves a bracket or a parenthesis open that the source
     * closed.
     *
     * @param SrtLine $line
     * @param string $text
     * @param array<string, mixed> $patterns
     * @param FixRule $rule The rule, whose option it runs under, which the cue records when the patterns change its text.
     * @param string $log
     * @return void
     */
    private function applyInitReplacements(
        SrtLine $line,
        string &$text,
        array $patterns,
        FixRule $rule,
        string $log = '',
    ): void {
        // A repair runs under Repair Text Errors and a restyle under Restyle Punctuation and
        // Capitals. Every other reason is an option whose caller checks it.
        $reason = $rule->reason();
        if ($reason === FixReason::TextNormalized && !$this->config->NORMALIZE_TEXT_ENABLED) {
            return;
        }
        if ($reason === FixReason::TextRestyled && !$this->config->RESTYLE_TEXT_ENABLED) {
            return;
        }
        $origText = $text;
        foreach ($patterns as $pattern => $replacement) {
            if (is_callable($replacement)) {
                /** @var callable $replacement */
                $text = preg_replace_callback($pattern, $replacement, $text) ?? $text;
            } else {
                /** @var string $replacement */
                $text = preg_replace($pattern, $replacement, $text) ?? $text;
            }
        }
        // No rule leaves a bracket or a parenthesis open that the source closed, as removing the
        // smiley of (laughs :) would, and none joins a half-written tag into one that hides letters,
        // as removing the underline tag of </i <u>> Hello would, and none joins two words that only
        // markup and a space stood between, as removing the space of Hello{\an8} [laughs] would. The
        // rule is judged whole, because Italics to SDH writes the opening bracket with one pattern
        // and the closing bracket with the next. The repair of a closing bracket that OCR read as a
        // letter is the one rule that closes a bracket the source left open, because it writes the
        // bracket only where the picture showed one, right before the colon of a label.
        $balanced = $rule === FixRule::BracketReadAsLetter ? $text : BracketBalance::keep($origText, $text);
        $text = WordsBesideMarkup::keep($origText, HalfWrittenTags::keep($origText, $balanced));
        if ($text !== $origText) {
            $line->addFixRule($rule, FixStep::aspectsOfText($origText, $text));
        }
        $this->printer->printPregReplace(
            $line,
            $origText,
            $text,
            basename(__FILE__) . ' (' . $rule->value . ')',
            $log,
        );
    }
}
