<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One subtitle cue: its parsed data, its derived metrics, and the flags the plugin
 * pipeline negotiates over it.
 *
 * This is sanctioned mutable pipeline state, so do not make it readonly.
 * CODING_STANDARDS' row-model section mandates `final readonly` for database row models
 * and lists processing-pipeline state as a documented exception, and this is that
 * exception. The 16 plugins each mutate a shared cue in turn, splitting, merging, re-timing
 * and re-breaking, and each reads the flags the previous plugin left behind. Freezing this
 * class would break the pipeline.
 *
 * It is not `final` either, because three plugin tests mock it.
 *
 * The class is state plus trivial accessors. The computation lives in two collaborators:
 * {@see CueAnalyzer} derives the flags and metrics, and {@see CueTextTransformer} rewrites
 * the text. The private `update*()` methods here are one-line delegations that assign the
 * results. The derived properties stay private, so nothing outside a cue can write its own
 * idea of `charPerSec` or `isSdh` onto it.
 *
 * The setters trigger derivation. `setText()` recomputes the text formatting and every
 * derived field, and `setStart()`, `setEnd()` and `setDuration()` recompute the timing
 * ones. Callers rely on that, so a setter is not a plain assignment, and changing when they
 * fire changes the output. `isOverlapping()` is likewise not a plain read: it recomputes,
 * and it writes the overlap flags of the surrounding cues too.
 *
 * Duplicate a cue with `clone`, which copies every property.
 *
 * A cue also carries its provenance for the Fix preview: the indexes of the parsed source
 * cues it holds text from, and the reasons it changed. A clone keeps both, and
 * {@see absorb()} unites them when a merge folds one cue into another. Every setter that
 * changes a value records the step {@see SrtFile::currentFixReason()} names, so a plugin
 * records its reason without saying so, and running it again adds nothing new.
 */
class SrtLine
{
    private int $key;
    private int $index;
    private int $start;
    private int $end;

    private int $idealEnd = 0;
    private int $duration = 0;
    private int $idealDuration = 0;
    private int $charCount = 0;
    private float $charPerSec = 0.0;
    private int $breaksCount = 1;
    private int $longestBreak = 1;
    private int $shortestBreak = 1;
    private float $breakRatio = 1.0;
    private int $overlappingNext = 0;
    private int $overlappingPrev = 0;

    private readonly string $origText;
    private string $text;
    /** The text the catalog of {@see CueTextTransformer::transform()} left as it was, which needs no second pass when a step writes it again. */
    private ?string $settledText = null;
    private string $textClean = "";
    private string $textCleanKeepNotes = "";
    private string $textCleanKeepSymbols = "";
    private string $textCleanStripTags = "";

    private bool $isLyric = false;
    private bool $isAn8 = false;
    private bool $hasNote = false;
    private bool $isSdh = false;
    private bool $containsSdhOrParenthesis = false;
    private bool $isParenthesis = false;
    private bool $isOverlapping = false; // looks at before and after
    private bool $isCrowded = false; // looks at after
    private bool $isSentenceEnd = false;
    private bool $isDashDialog = false;
    private bool $isTopHeavy = false;
    private bool $quoteSpansCues = false;

    private bool $cannotSplit = false;
    private bool $cannotBreak = false;
    private bool $isLyricSplit = false;
    private bool $isSdhSplit = false;
    private bool $isMerged = false;
    private bool $isForcedSplit = false;
    private bool $isForcedBreak = false;

    private bool $doForceSplit = false;
    private bool $doForceBreak = false;
    private bool $doSplit = false;
    private bool $doBreak = false;
    private bool $doUnBreak = false;

    /** @var list<int> The 1-based indexes of the parsed source cues this cue holds text from. */
    private array $sourceIndexes;

    /** @var array<string, int> Each reason's value with the {@see FixStep} aspects it changed. */
    private array $fixAspects = [];

    /** @var array<string, true> The value of each {@see FixRule} that changed the text, in the order it first did. */
    private array $fixRules = [];

    /**
     * A line is born fully initialized: every declared property either has a default above
     * or is assigned here. Duplicate a line with `clone`, which copies every property, so a
     * newly added property cannot be forgotten.
     *
     * `$text` seeds both `origText`, the immutable text the line was born with, which has
     * no setter, and `text`, which the plugins mutate. `$index` is the source cue the line
     * is born from, because only the parser builds a line from scratch.
     *
     * @param SubFixerOptions $config
     * @param ConsoleReportPrinter $printer
     * @param SrtFile $srtFile
     * @param SubFixerTextTools $utils
     * @param CueAnalyzer $analyzer
     * @param CueTextTransformer $transformer
     * @param int $key
     * @param int $index
     * @param string $txtStart
     * @param string $txtEnd
     * @param int $start
     * @param int $end
     * @param string $text
     * @param FixRecordPool $records What every line of the run shares, from {@see SrtLineFactory}.
     */
    public function __construct(
        private readonly SubFixerOptions      $config,
        private readonly ConsoleReportPrinter $printer,
        private readonly SrtFile              $srtFile,
        private readonly SubFixerTextTools    $utils,
        private readonly CueAnalyzer          $analyzer,
        private readonly CueTextTransformer   $transformer,
        int                  $key,
        int                  $index,
        private readonly string               $txtStart,
        private readonly string               $txtEnd,
        int                  $start,
        int                  $end,
        string               $text,
        private readonly FixRecordPool        $records = new FixRecordPool(),
    ) {
        $this->key = $key;
        $this->index = $index;
        $this->start = $start;
        $this->end = $end;

        $this->origText = $text;
        $this->text = $text;
        $this->sourceIndexes = [$index];
    }

    /** @return list<int> */
    public function getSourceIndexes(): array
    {
        return $this->sourceIndexes;
    }

    /** @return list<FixStep> Each reason once, in the order it was first recorded. */
    public function getFixSteps(): array
    {
        return $this->records->steps($this->fixAspects);
    }

    /** @param int $aspects A mask of {@see FixStep} aspects the step changed. */
    public function addFixReason(FixReason $reason, int $aspects): void
    {
        $recorded = $this->fixAspects[$reason->value] ?? null;
        if ($recorded === null || ($recorded | $aspects) !== $recorded) {
            $this->fixAspects[$reason->value] = ($recorded ?? 0) | $aspects;
            $this->fixAspects = $this->records->aspects($this->fixAspects);
        }
    }

    /**
     * Records a text rule that changed the cue, with its reason.
     *
     * @param int $aspects A mask of {@see FixStep} aspects the rule changed.
     */
    public function addFixRule(FixRule $rule, int $aspects): void
    {
        $this->addFixReason($rule->reason(), $aspects);
        if (!isset($this->fixRules[$rule->value])) {
            $this->fixRules = $this->records->rules([...$this->fixRules, $rule->value => true]);
        }
    }

    /** @return list<FixRule> Each text rule that changed the cue once, in the order it first did. */
    public function getFixRules(): array
    {
        return $this->records->ruleList($this->fixRules);
    }

    /**
     * Take over the provenance of a cue a merge removes, and record the merge.
     *
     * The merging plugin calls this beside its `array_splice()`, because only it knows which
     * surviving cue the removed one went into.
     */
    public function absorb(SrtLine $merged): void
    {
        $sources = array_values(array_unique([...$this->sourceIndexes, ...$merged->sourceIndexes]));
        sort($sources);
        $this->sourceIndexes = $sources;
        foreach ($merged->fixAspects as $reason => $aspects) {
            $this->addFixReason(FixReason::from($reason), $aspects);
        }
        $this->fixRules = $this->records->rules($this->fixRules + $merged->fixRules);
        $this->recordChange(FixStep::STRUCTURE);
    }

    /** Record the running step as a reason, called by a setter that changed a value. */
    private function recordChange(int $aspects): void
    {
        $reason = $this->srtFile->currentFixReason();
        if ($reason !== null) {
            $this->addFixReason($reason, $aspects);
        }
    }

    /**
     * Records the rules a formatting pass applied, each with its reason and the aspects of the
     * cue it changed. The pass runs inside {@see setText()}, under whatever step called it, so
     * its rewrites carry the reasons of their own rules rather than the step's.
     *
     * @param array<string, true> $rules The values of the {@see FixRule} cases the pass applied.
     */
    private function recordRewrites(array $rules, string $before, string $after): void
    {
        if ($before === $after) {
            return;
        }
        foreach (array_keys($rules) as $rule) {
            $this->addFixRule(FixRule::from($rule), FixStep::aspectsOfText($before, $after));
        }
    }

    private function updateTextFormatting(): void
    {
        // Assigned raw rather than through setText(), which calls this method, so routing
        // the rewrite through it would recurse forever. Same below for the symbol pass. Each
        // rule of both passes runs under Repair Text Errors or Restyle Punctuation and Capitals.
        if (($this->config->NORMALIZE_TEXT_ENABLED || $this->config->RESTYLE_TEXT_ENABLED) && $this->text !== $this->settledText) {
            $rules = [];
            $before = $this->text;
            $this->text = $this->transformer->transform($this, $this->text, $this->config, $rules);
            $this->recordRewrites($rules, $before, $this->text);
            $this->settledText = $this->text === $before ? $before : null;
        }

        // generate clean text options that other Regex can use for evaluation
        $this->textClean = $this->utils->cleanLine($this->getText());
        $this->textCleanKeepNotes = self::sameOr($this->textClean, $this->utils->cleanLine($this->getText(), $this->config->STRIP_KEEP_NOTES));
        $this->textCleanStripTags = $this->utils->cleanLine($this->getText(), $this->config->STRIP_TAGS);
        $this->textCleanKeepSymbols = self::sameOr($this->textCleanStripTags, $this->utils->cleanLine($this->getText(), $this->config->STRIP_KEEP_SYMBOLS));

        $this->charCount = mb_strlen($this->getTextClean());
        $this->breaksCount = substr_count($this->getText(), "\n") + 1;
        $this->longestBreak = $this->utils->getLongestLineCharCount($this->getTextClean());
        $this->shortestBreak = $this->utils->getShortestLineCharCount($this->getTextClean());

        $this->updateBreakRatio();
        $this->updateIsSentenceEnd();
        $this->updateIsAn8();
        $this->updateIsDashDialog();
        $this->updateIsTopHeavy();
        $this->updateHasNote();
        $this->updateIsLyric();
        $this->updateIsSdh();
        $this->updateContainsSdhOrParenthesis();
        $this->updateIsParenthesis();

        $this->updateTimes();

        if (!$this->config->NORMALIZE_TEXT_ENABLED && !$this->config->RESTYLE_TEXT_ENABLED) {
            return;
        }
        $rules = [];
        $before = $this->text;
        $this->text = $this->transformer->fixOpenCloseSymbols(
            $this,
            $this->text,
            $this->textCleanKeepNotes,
            $this->srtFile->realPath,
            $this->config,
            $rules,
        );
        $this->recordRewrites($rules, $before, $this->text);
    }

    /** `$text`, as the copy `$held` when the two read the same, so a line holds a text once. */
    private static function sameOr(string $held, string $text): string
    {
        return $text === $held ? $held : $text;
    }

    private function updateTimes(): void
    {
        $this->updateDuration();
        $this->updateCharPerSec();
        $this->updateIsOverlapping();
        $this->updateIdealDuration();
        $this->updateIsCrowded();
    }

    private function updateDuration(): void
    {
        $this->duration = $this->end - $this->start;
    }

    private function updateCharPerSec(): void
    {
        if ($this->duration > 0) {
            $this->charPerSec = $this->analyzer->charPerSec($this->charCount, $this->duration);
        } else {
            $this->printer->write($this->printer->color('red') . PHP_EOL
                . 'Error: cannot determine duration: '
                . $this->printer->color() . $this->txtStart . ' (' . $this->start . ') to ' . $this->txtEnd . ' (' . $this->end . ')' . PHP_EOL);
            $this->printer->write('----------------------------------------' . PHP_EOL);
            $this->printer->write($this->text . PHP_EOL);

            if ($this->duration < 0) {
                //print_r($this);
            } else {
                $this->charPerSec = $this->config->TARGET_CHAR_PER_SEC;
            }
        }
    }

    private function updateIsOverlapping(): void
    {
        $lines = $this->srtFile->getLines();
        if (!$lines) {
            return;
        }
        // update surrounding lines
        for ($i = $this->getKey() - 1; $i <= ($this->getKey() + 2); $i++) {
            $prev_end = 0;
            $next_start = 0;
            if ($i < 0 || $i >= count($lines)) {
                continue;
            }

            /** @var SrtLine[] $lines */
            $line = $lines[$i];

            if (array_key_exists($i + 1, $lines)) {
                $next_start = $lines[$i + 1]->getStart();
            }

            if (array_key_exists($i - 1, $lines)) {
                $prev_end = $lines[$i - 1]->getEnd();
            }

            if (($prev_end && $prev_end > $line->getStart()) || ($next_start && $line->getEnd() > $next_start)) {
                $line->isOverlapping = true;
                if ($prev_end) {
                    $line->overlappingPrev = max($prev_end - $line->getStart(), 0);
                }
                if ($next_start) {
                    $line->overlappingNext = max($line->getEnd() - $next_start, 0);
                }
            } else {
                $line->isOverlapping = false;
                $line->overlappingPrev = 0;
                $line->overlappingNext = 0;
            }
        }
    }

    private function updateContainsSdhOrParenthesis(): void
    {
        $this->containsSdhOrParenthesis = $this->analyzer->containsSdhOrParenthesis($this->text);
    }

    private function updateIsSdh(): void
    {
        $this->isSdh = $this->analyzer->isSdh($this->textCleanKeepSymbols);
    }

    private function updateIsParenthesis(): void
    {
        $this->isParenthesis = $this->analyzer->isParenthesis($this->textCleanKeepSymbols);
    }

    private function updateBreakRatio(): void
    {
        // The diagnostic is for a line that has text yet yields no break. An empty line has
        // none, and cues do empty out before empty-removal drops them, such as a note-only
        // cue under --remove-translator-notes, so firing here would put red error text on a
        // correct path.
        if ($this->getLongestBreak() === 0 && trim($this->getText()) !== '') {
            $this->printer->write($this->printer->warningHeader($this, 'red', 'black', PHP_EOL . 'Error: cannot determine the break ratio: ', true));
        }

        $this->breakRatio = $this->analyzer->breakRatio($this->getShortestBreak(), $this->getLongestBreak());
    }


    private function updateIsSentenceEnd(): void
    {
        $this->isSentenceEnd = $this->analyzer->isSentenceEnd($this->getText());
    }

    private function updateIsAn8(): void
    {
        $this->isAn8 = $this->analyzer->isAn8($this->getText());
    }

    private function updateIsDashDialog(): void
    {
        $this->isDashDialog = $this->analyzer->isDashDialog($this->getText(), $this->config);
    }


    private function updateHasNote(): void
    {
        $this->hasNote = $this->analyzer->hasNote($this->getText());
    }

    private function updateIsLyric(): void
    {
        $this->isLyric = $this->analyzer->isLyric($this->getText());
    }

    private function updateIsTopHeavy(): void
    {
        $this->isTopHeavy = $this->analyzer->isTopHeavy($this->getBreaksCount(), $this->getTextClean(), $this->config);
    }


    private function updateIdealDuration(): void
    {
        // add padding so overlapping lines stay up longer
        $needsLyricPadding = $this->isLyric() || $this->isLyricSplit() || $this->isSdhSplit();
        $this->idealDuration = $this->analyzer->idealDuration($this->getCharCount(), $needsLyricPadding, $this->config);
        $this->idealEnd = $this->getStart() + $this->getIdealDuration();
    }

    private function updateIsCrowded(): void
    {
        $lines = $this->srtFile->getLines();
        $this->isCrowded = false;
        if ($this->getKey() < array_key_last($lines)) {
            /** @var SrtLine[] $lines */
            $nextLine = $lines[$this->getKey() + 1];
            if ($nextLine && $this->getIdealEnd() > $nextLine->getStart()) {
                $this->isCrowded = true;
            }
        }
    }



    public function getKey(): int
    {
        return $this->key;
    }

    public function setKey(int $key): void
    {
        $this->key = $key;
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function setIndex(int $index): void
    {
        $this->index = $index;
    }

    public function containsSdhOrParenthesis(): bool
    {
        return $this->containsSdhOrParenthesis;
    }

    public function getTxtStart(): string
    {
        return $this->txtStart;
    }

    public function getTxtEnd(): string
    {
        return $this->txtEnd;
    }

    public function getStart(): int
    {
        return $this->start;
    }

    public function setStart(int $start): void
    {
        $previous = $this->start;
        $this->start = $start;
        $this->updateTimes();
        $this->updateIdealDuration();
        if ($start !== $previous) {
            $this->recordChange(FixStep::TIMING);
        }
    }

    public function getEnd(): int
    {
        return $this->end;
    }

    public function setEnd(int $end): void
    {
        $previous = $this->end;
        $this->end = $end;
        $this->updateTimes();
        if ($end !== $previous) {
            $this->recordChange(FixStep::TIMING);
        }
    }

    public function getOrigText(): string
    {
        return $this->origText;
    }

    public function getText(): string
    {
        return $this->text;
    }

    /**
     * Set the text and run the formatting pass over it.
     *
     * The running step records the change its caller made, and the formatting pass records its
     * own rules' reasons, so a rewrite the pass makes inside a step is not put down to the step.
     */
    public function setText(string $text): void
    {
        $previous = $this->text;
        $this->text = $text;
        $this->updateTextFormatting();
        if ($text !== $previous) {
            $this->recordChange(FixStep::aspectsOfText($previous, $text));
        }
    }

    /** Whether the cue's quotation mark pairs with one in another cue, as a quotation over several cues does. */
    public function quoteSpansCues(): bool
    {
        return $this->quoteSpansCues;
    }

    public function setQuoteSpansCues(bool $spans): void
    {
        $this->quoteSpansCues = $spans;
    }

    public function getTextClean(): string
    {
        return $this->textClean;
    }

    public function getTextCleanKeepNotes(): string
    {
        return $this->textCleanKeepNotes;
    }

    public function getTextCleanKeepSymbols(): string
    {
        return $this->textCleanKeepSymbols;
    }

    public function getTextCleanStripTags(): string
    {
        return $this->textCleanStripTags;
    }

    public function cannotSplit(): bool
    {
        return $this->cannotSplit;
    }

    public function setCannotSplit(bool $cannotSplit): void
    {
        $this->cannotSplit = $cannotSplit;
    }

    public function cannotBreak(): bool
    {
        return $this->cannotBreak;
    }

    public function setCannotBreak(bool $cannotBreak): void
    {
        $this->cannotBreak = $cannotBreak;
    }

    public function isLyric(): bool
    {
        return $this->isLyric;
    }

    public function isAn8(): bool
    {
        return $this->isAn8;
    }

    public function hasNote(): bool
    {
        return $this->hasNote;
    }

    public function isLyricSplit(): bool
    {
        return $this->isLyricSplit;
    }

    public function setLyricSplit(bool $isLyricSplit): void
    {
        $this->isLyricSplit = $isLyricSplit;
    }

    public function isSdhSplit(): bool
    {
        return $this->isSdhSplit;
    }

    public function setSdhSplit(bool $isSdhSplit): void
    {
        $this->isSdhSplit = $isSdhSplit;
    }

    public function isOverlapping(): bool
    {
        $this->updateIsOverlapping();
        return $this->isOverlapping;
    }

    public function isCrowded(): bool
    {
        return $this->isCrowded;
    }

    public function isSdh(): bool
    {
        return $this->isSdh;
    }

    public function isParenthesis(): bool
    {
        return $this->isParenthesis;
    }

    public function isSentenceEnd(): bool
    {
        return $this->isSentenceEnd;
    }

    public function isDashDialog(): bool
    {
        return $this->isDashDialog;
    }

    /**
     * True when a dash dialogue holds one speaker per row, which the wrapping steps keep
     * unless Join Dialogue Rows is on.
     */
    public function isSpeakerPerRow(): bool
    {
        return $this->isDashDialog && preg_match('/\n\s*(?:\{[^}]*\}|<[^>]+>)*-/u', $this->getText()) === 1;
    }

    public function isTopHeavy(): bool
    {
        return $this->isTopHeavy;
    }

    /**
     * Whether the fix removes this cue as empty. A cue with no words, such as a lone note
     * sign, is removed only while Merge and Split Cues is on, which keeps every cue otherwise.
     * A cue with no text at all is always removed, because it would be written as an SRT
     * block with no text, which players read as broken.
     */
    public static function isRemovedAsEmpty(self $line, bool $modifyLines): bool
    {
        return $modifyLines ? $line->getTextClean() === '' : trim($line->getText()) === '';
    }

    public function getBreaksCount(): int
    {
        return $this->breaksCount;
    }

    public function isMerged(): bool
    {
        return $this->isMerged;
    }

    public function setMerged(bool $isMerged): void
    {
        $this->isMerged = $isMerged;
    }

    public function getLongestBreak(): int
    {
        return $this->longestBreak;
    }

    public function getShortestBreak(): int
    {
        return $this->shortestBreak;
    }

    public function getBreakRatio(): float
    {
        return $this->breakRatio;
    }

    public function getIdealEnd(): int
    {
        return $this->idealEnd;
    }

    public function getIdealDuration(): int
    {
        return $this->idealDuration;
    }

    public function getCharPerSec(): float
    {
        return $this->charPerSec;
    }

    public function getDuration(): int
    {
        return $this->duration;
    }

    public function setDuration(int $duration): void
    {
        $previous = $this->end;
        $this->end = $this->getStart() + $duration;
        $this->updateTimes();
        if ($this->end !== $previous) {
            $this->recordChange(FixStep::TIMING);
        }
    }

    public function getCharCount(): int
    {
        return $this->charCount;
    }

    public function isForcedSplit(): bool
    {
        return $this->isForcedSplit;
    }

    public function setForcedSplit(bool $isForcedSplit): void
    {
        $this->isForcedSplit = $isForcedSplit;
    }

    public function isForcedBreak(): bool
    {
        return $this->isForcedBreak;
    }

    public function setForcedBreak(bool $isForcedBreak): void
    {
        $this->isForcedBreak = $isForcedBreak;
    }

    public function shouldForceSplit(): bool
    {
        return $this->doForceSplit;
    }

    public function setShouldForceSplit(bool $doForceSplit): void
    {
        $this->doForceSplit = $doForceSplit;
    }

    public function shouldForceBreak(): bool
    {
        return $this->doForceBreak;
    }

    public function setShouldForceBreak(bool $doForceBreak): void
    {
        $this->doForceBreak = $doForceBreak;
    }

    public function shouldSplit(): bool
    {
        return $this->doSplit;
    }

    public function setShouldSplit(bool $doSplit): void
    {
        $this->doSplit = $doSplit;
    }

    public function shouldBreak(): bool
    {
        return $this->doBreak;
    }

    public function setShouldBreak(bool $doBreak): void
    {
        $this->doBreak = $doBreak;
    }

    public function shouldUnBreak(): bool
    {
        return $this->doUnBreak;
    }

    public function setShouldUnBreak(bool $doUnBreak): void
    {
        $this->doUnBreak = $doUnBreak;
    }

    public function getOverlappingNext(): int
    {
        return $this->overlappingNext;
    }

    public function getOverlappingPrev(): int
    {
        return $this->overlappingPrev;
    }


}
