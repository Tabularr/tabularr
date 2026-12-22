<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\SubtitleLayout;

/**
 * Previews what Fix Subtitle Files writes for one subtitle, with the reason for every change.
 *
 * It takes the task's steps in the task's order: the clean the task runs first, through the
 * Clean preview, then SubFixer on the cleaned text with the task's options. It never reads
 * or writes a file. `FixPreviewTest` holds the After text equal to the bytes the task writes.
 *
 * A WebVTT file is read as the task reads it: the clean and the fixer read an SRT copy of its cues,
 * which {@see WebVttWriteBack} makes, Before and After are the cues of that copy, and the After text
 * is the fixed cues written back as WebVTT with the header, the notes, and the cue settings the task
 * keeps, so the preview and the task write the same bytes.
 *
 * Before is the source as the cue table reads it. Each cue SubFixer parsed is matched to a
 * Before cue by its times and visible text, or by time overlap when the two parsers read its
 * text differently. A Before cue the clean kept with new text, as a text correction leaves
 * it, is matched by that text, and its group names the clean. A Before cue no parsed cue
 * matches was removed by the clean or could not be read by SubFixer.
 *
 * A cue a person edited, or a source cue of a change a person left out, is held: the clean and the
 * fixer read the other cues alone, and {@see HeldCueSplice} puts the held cue back in the output at
 * its own time, so a run with other options never changes it.
 *
 * The result names each change as a group of Before and After offsets with its reasons. It
 * also holds `refused`, empty unless the task would refuse to write, when After equals
 * Before and nothing changes, and `cleanSkipped`, the language gate's message when the clean
 * was skipped and the fix still ran. `timeAligned` counts the cues matched by overlap.
 * `thresholdRemovals` holds each cue the clean removed with a score of exactly the Removal Score
 * Threshold, which Wait When Unsure holds a fix for, as it holds a clean, and `purgeThreshold` is
 * that threshold. `srtText` is the fixed cues as SRT, which for a WebVTT file are the cues alone,
 * before they are written back.
 *
 * @phpstan-type FixPreviewData array{before: CueList, after: CueList, afterText: string, srtText: string, wouldWrite: bool, refused: string, cleanSkipped: string, groups: list<FixPreviewGroup>, kindCounts: array<string, int>, timeAligned: int, thresholdRemovals: list<array{at: float, text: string, track: string}>, purgeThreshold: int}
 */
final readonly class FixPreview
{
    /** The refusal of a subtitle in a format the task does not fix. */
    public const string NOT_SRT_OR_WEBVTT = 'The subtitle must be an SRT or WebVTT file.';

    /** The task's refusal to write an empty subtitle, as the preview states it. */
    public const string REFUSED_EMPTY = 'The fix would leave an empty subtitle.';

    public function __construct(
        private SubFixerRunner $runner,
        private SubFixerTaskOptionsMapper $mapper,
        private CleanPreview $cleanPreview,
        private CueListLoader $cueLoader,
        private CueFactory $cueFactory,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<string, mixed> $taskOptions Fix Subtitle Files options, as a preset or the panel
     *                                          holds them. A missing key takes its default.
     * @param bool $noOverlaps True for a track in a container that shows one cue at a time,
     *                         such as an MP4, which Fix Embedded Subtitles fixes with no overlaps.
     * @param CueHolds|null $holds The cues a person edited, and the changes a person left out,
     *                             which the clean and the fixer never change.
     * @return Result<FixPreviewData>
     */
    public function fromText(string $text, string $name, array $taskOptions = [], bool $noOverlaps = false, ?CueHolds $holds = null): Result
    {
        $extension = strtolower(FileExtension::of($name));
        if ($extension !== 'srt' && $extension !== 'vtt') {
            return Result::invalidFileExtensionFailure(self::NOT_SRT_OR_WEBVTT)->withCategory(LogCategory::forClass(self::class));
        }
        // The clean and the fixer read SRT, so a WebVTT file is read as an SRT copy of its cues, under
        // its own name with the extension of the copy, which keeps the language the name claims. A file
        // that waits or a trash copy is named without the ending its name adds after the extension.
        $webVtt = $extension === 'vtt' ? WebVttWriteBack::of(SubtitleLayout::asUtf8($text), true) : null;
        $source = $webVtt?->cuesAsSrt() ?? $text;
        $runName = $webVtt === null ? $name : substr(FileExtension::realName($name), 0, -strlen($extension)) . 'srt';

        $read = $this->cueLoader->fromText($source, 'srt', $runName);
        if ($read->isFailure()) {
            return $read;
        }
        $before = $read->getValue();

        // A held cue is left out of the run and put back in its output, so the run reads the
        // other cues alone, and each offset of what it reads names its Before cue.
        $held = HeldCueSplice::held($before, $holds ?? new CueHolds());
        $runText = $source;
        $runBefore = $before;
        $offsets = array_keys($before->cues);
        if ($held !== []) {
            $runText = HeldCueSplice::restText($before, $held);
            $offsets = array_values(array_diff(array_keys($before->cues), array_keys($held)));
            $runBefore = new CueList(array_map(static fn(int $offset): Cue => $before->cues[$offset], $offsets));
        }

        $fixInput = $runText;
        $cleaned = [];
        $corrected = [];
        $cleanSkipped = '';
        $thresholdRemovals = [];
        if ($this->mapper->cleansFirst($taskOptions)) {
            $clean = $this->cleanPreview->fromText($runText, $runName, $this->mapper->cleaningOptions($taskOptions));
            if ($clean->isFailure()) {
                return Result::commandFailure('Subtitle cleaning failed: ' . $clean->getMessage())
                    ->withCategory(LogCategory::forClass(self::class))->withCause($clean)->log($this->resultHandler, __METHOD__);
            }
            $cleaning = $clean->getValue();
            $cleanSkipped = $cleaning['skipped'];
            if ($cleaning['wouldWrite']) {
                $fixInput = $cleaning['afterText'];
                $thresholdRemovals = $cleaning['thresholdRemovals'];
                [$runCleaned, $runCorrected] = self::cleanedFrom($runBefore, $cleaning['after']);
                foreach ($runCleaned as $offset => $true) {
                    $cleaned[$offsets[$offset]] = $true;
                }
                foreach ($runCorrected as $offset => $correction) {
                    $corrected[$offsets[$offset]] = $correction;
                }
            }
        }

        $flags = $this->mapper->map($taskOptions);
        $flags->NO_OVERLAPS_ENABLED = $noOverlaps;
        $textBeforeClean = $fixInput === $runText ? null : implode("\n", array_map(static fn(Cue $cue): string => $cue->text, $runBefore->cues));
        $fixed = $this->runner->fixText($fixInput, $runName, $flags, $textBeforeClean);
        if ($fixed->isFailure()) {
            return $fixed;
        }
        $outcome = $fixed->getValue();
        $provenance = $outcome->provenance;
        $srtText = $outcome->srtText;
        $outputCount = $outcome->newTotalLines;
        if ($held !== []) {
            $provenance = HeldCueSplice::combine($provenance, $before, $held, $holds ?? new CueHolds());
            $srtText = HeldCueSplice::srtText($provenance);
            $outputCount = count($provenance->outputCues);
        }
        $refusal = CueLossGuard::refusal($before->count(), $outputCount);
        if ($refusal !== null) {
            return Result::successWithArray(self::data($before, $before, $text, $source, false, $refusal, $cleanSkipped, [], 0));
        }

        $after = new CueList(array_map(
            fn(TracedCue $cue): Cue => $this->cueFactory->create($cue->index, $cue->startMs, $cue->endMs, $cue->text),
            $provenance->outputCues,
        ));
        [$sourceToBefore, $timeAligned] = $this->align($provenance->sourceCues, $before, $cleaned, $corrected);
        $groups = self::groups($before, $provenance, $sourceToBefore, $cleaned, $corrected);

        // The task leaves a subtitle whose every cue stays as it was, as it does here.
        $cleanedNothing = $cleaned === [] && $corrected === [] && $fixInput === $runText;
        // The task writes the fixed text, a WebVTT file's as WebVTT again, with the original's
        // encoding, byte order mark, and line endings. The preview shows that text in UTF-8, and it
        // decides whether the task writes by comparing the bytes the task writes with the original's.
        $written = $webVtt?->withCues($srtText) ?? $srtText;
        $layout = SubtitleLayout::of($text);
        $afterText = $layout->applyTo($written);

        return Result::successWithArray(self::data(
            $before,
            $after,
            $afterText,
            $srtText,
            $layout->bytesFor($written) !== $text && !($cleanedNothing && $provenance->changesNoCue($text)),
            '',
            $cleanSkipped,
            $groups,
            $timeAligned,
            $thresholdRemovals,
            $this->mapper->cleaningOptions($taskOptions)->purgeThreshold,
        ));
    }

    /**
     * @param list<FixPreviewGroup> $groups
     * @param list<array{at: float, text: string, track: string}> $thresholdRemovals
     * @return FixPreviewData
     */
    private static function data(
        CueList $before,
        CueList $after,
        string $afterText,
        string $srtText,
        bool $wouldWrite,
        string $refused,
        string $cleanSkipped,
        array $groups,
        int $timeAligned,
        array $thresholdRemovals = [],
        int $purgeThreshold = 0,
    ): array {
        return [
            'before' => $before,
            'after' => $after,
            'afterText' => $afterText,
            'srtText' => $srtText,
            'wouldWrite' => $wouldWrite,
            'refused' => $refused,
            'cleanSkipped' => $cleanSkipped,
            'groups' => $groups,
            'kindCounts' => self::countKinds($groups),
            'timeAligned' => $timeAligned,
            'thresholdRemovals' => $thresholdRemovals,
            'purgeThreshold' => $purgeThreshold,
        ];
    }

    /**
     * The offsets of Before cues the cleaned text no longer holds, and the text of each Before
     * cue it holds with other text.
     *
     * The clean never retimes a cue, so a cleaned cue with a Before cue's times and other text
     * is that cue as a text correction left it.
     *
     * @return array{0: array<int, true>, 1: array<int, string>}
     */
    private static function cleanedFrom(CueList $before, CueList $cleaned): array
    {
        $byKey = [];
        foreach ($cleaned->cues as $offset => $cue) {
            $byKey[self::key($cue->startMs, $cue->endMs, $cue->text)][] = $offset;
        }

        $kept = [];
        $unmatched = [];
        foreach ($before->cues as $offset => $cue) {
            $key = self::key($cue->startMs, $cue->endMs, $cue->text);
            if (($byKey[$key] ?? []) !== []) {
                $kept[array_shift($byKey[$key])] = true;
                continue;
            }
            $unmatched[] = $offset;
        }

        $byTimes = [];
        foreach ($cleaned->cues as $offset => $cue) {
            if (!isset($kept[$offset])) {
                $byTimes[$cue->startMs . '|' . $cue->endMs][] = $cue->text;
            }
        }

        $missing = [];
        $corrected = [];
        foreach ($unmatched as $offset) {
            $cue = $before->cues[$offset];
            $times = $cue->startMs . '|' . $cue->endMs;
            if (($byTimes[$times] ?? []) !== []) {
                $corrected[$offset] = (string) array_shift($byTimes[$times]);
                continue;
            }
            $missing[$offset] = true;
        }

        return [$missing, $corrected];
    }

    /**
     * Match each cue SubFixer parsed to a Before offset.
     *
     * @param list<TracedCue> $sources
     * @param array<int, true> $cleaned
     * @param array<int, string> $corrected
     * @return array{0: array<int, int>, 1: int} Source index to Before offset, and how many
     *                                           were matched by time overlap.
     */
    private function align(array $sources, CueList $before, array $cleaned, array $corrected): array
    {
        $byKey = [];
        foreach ($before->cues as $offset => $cue) {
            if (!isset($cleaned[$offset])) {
                $byKey[self::key($cue->startMs, $cue->endMs, $corrected[$offset] ?? $cue->text)][] = $offset;
            }
        }

        $map = [];
        $used = [];
        $unmatched = [];
        foreach ($sources as $source) {
            $visible = $this->cueFactory->create($source->index, $source->startMs, $source->endMs, $source->text)->text;
            $key = self::key($source->startMs, $source->endMs, $visible);
            if (($byKey[$key] ?? []) !== []) {
                $offset = array_shift($byKey[$key]);
                $map[$source->index] = $offset;
                $used[$offset] = true;
                continue;
            }
            $unmatched[] = $source;
        }

        $timeAligned = 0;
        foreach ($unmatched as $source) {
            $best = null;
            $bestOverlap = 0;
            foreach ($before->cues as $offset => $cue) {
                if (isset($used[$offset]) || isset($cleaned[$offset])) {
                    continue;
                }
                $overlap = min($cue->endMs, $source->endMs) - max($cue->startMs, $source->startMs);
                if ($overlap > $bestOverlap) {
                    $best = $offset;
                    $bestOverlap = $overlap;
                }
            }
            if ($best !== null) {
                $map[$source->index] = $best;
                $used[$best] = true;
                $timeAligned++;
            }
        }

        return [$map, $timeAligned];
    }

    /**
     * Join Before and After cues that share a source into groups, in time order.
     *
     * A node is a cue by its number: the Before cues come first, then the output cues, then the
     * dropped ones. Every list here is of numbers, and groups that changed alike share their reasons,
     * because the groups of a long subtitle are built while the run's cues are still in memory.
     *
     * @param array<int, int> $sourceToBefore
     * @param array<int, true> $cleaned
     * @param array<int, string> $corrected
     * @return list<FixPreviewGroup>
     */
    private static function groups(CueList $before, FixProvenance $provenance, array $sourceToBefore, array $cleaned, array $corrected): array
    {
        $outputAt = count($before->cues);
        $droppedAt = $outputAt + count($provenance->outputCues);
        $nodes = $droppedAt + count($provenance->droppedCues);
        $parent = $nodes === 0 ? [] : range(0, $nodes - 1);
        foreach ([[$outputAt, $provenance->outputCues], [$droppedAt, $provenance->droppedCues]] as [$at, $cues]) {
            foreach ($cues as $offset => $cue) {
                foreach ($cue->sourceIndexes as $source) {
                    if (isset($sourceToBefore[$source])) {
                        self::union($parent, $at + $offset, $sourceToBefore[$source]);
                    }
                }
            }
        }
        // Each group's first node, and the node after each one in its group.
        $first = $next = [];
        for ($node = $nodes - 1; $node >= 0; $node--) {
            $root = self::find($parent, $node);
            $next[$node] = $first[$root] ?? -1;
            $first[$root] = $node;
        }

        $reached = array_flip($sourceToBefore);
        $groups = $shared = $groupStarts = $firstBefore = $firstAfter = [];
        for ($head = 0; $head < $nodes; $head++) {
            if ($first[self::find($parent, $head)] !== $head) {
                continue;
            }
            $beforeOffsets = [];
            $afterOffsets = [];
            $outputs = [];
            $sources = [];
            $removed = [];
            $aspects = [];
            $rules = [];
            $starts = [];
            $dropped = false;
            $cleanedText = false;
            for ($node = $head; $node !== -1; $node = $next[$node]) {
                if ($node < $outputAt) {
                    $offset = $node;
                    $beforeOffsets[] = $offset;
                    $starts[] = $before->cues[$offset]->startMs;
                    if (!isset($reached[$offset])) {
                        $removed[] = isset($cleaned[$offset]) ? FixReason::Cleaned : FixReason::Unparsed;
                    }
                    $cleanedText = $cleanedText || isset($corrected[$offset]);
                    continue;
                }
                $cue = $node < $droppedAt ? $provenance->outputCues[$node - $outputAt] : $provenance->droppedCues[$node - $droppedAt];
                if ($node < $droppedAt) {
                    $afterOffsets[] = $node - $outputAt;
                    $outputs[] = $cue;
                    $starts[] = $cue->startMs;
                } else {
                    $dropped = true;
                }
                foreach ($cue->sourceIndexes as $source) {
                    $sources[$source] = $provenance->sourceCues[$source - 1];
                }
                foreach ($cue->steps as $step) {
                    $aspects[$step->reason->value] = ($aspects[$step->reason->value] ?? 0) | $step->aspects;
                }
                foreach ($cue->rules as $rule) {
                    $rules[$rule->value] = $rule;
                }
            }
            sort($beforeOffsets);
            sort($afterOffsets);
            ksort($sources);

            // The clean's text correction is a change SubFixer's own parse cannot see, because
            // SubFixer reads the corrected text.
            $changed = $removed !== [] || $cleanedText || !self::isUnchanged(array_values($sources), $outputs);
            $steps = $changed
                ? [
                    ...array_map(static fn(FixReason $reason): FixStep => new FixStep($reason, FixStep::STRUCTURE), $removed),
                    ...($cleanedText ? [new FixStep(FixReason::Cleaned, FixStep::TEXT)] : []),
                    ...self::lastingSteps($aspects, array_values($sources), $outputs, $dropped),
                ]
                : [];
            $reasons = array_map(static fn(FixStep $step): FixReason => $step->reason, $steps);
            $kinds = self::kinds($steps, count($afterOffsets));
            // A rule counts while its reason lasted, as a step does.
            $lastingRules = array_values(array_filter($rules, static fn(FixRule $rule): bool => in_array($rule->reason(), $reasons, true)));
            $alike = implode('|', array_map(static fn(array $cases): string => implode(' ', array_column($cases, 'value')), [$reasons, $kinds, $lastingRules]));
            [$reasons, $kinds, $lastingRules] = $shared[$alike] ??= [$reasons, $kinds, $lastingRules];
            $groups[] = new FixPreviewGroup($beforeOffsets, $afterOffsets, $reasons, $kinds, $changed, $lastingRules);
            $groupStarts[] = $starts === [] ? 0 : min($starts);
            $firstBefore[] = $beforeOffsets[0] ?? PHP_INT_MAX;
            $firstAfter[] = $afterOffsets[0] ?? PHP_INT_MAX;
        }
        if ($groups === []) {
            return [];
        }
        $order = array_keys($groups);
        array_multisort($groupStarts, $firstBefore, $firstAfter, $order);

        return array_map(static fn(int $at): FixPreviewGroup => $groups[$at], $order);
    }

    /**
     * Whether a group's After cues have the times and text of the cues SubFixer parsed for
     * it, one for one. The comparison is with SubFixer's own parse, so a cue the two parsers
     * read differently is not a change. A merge that a later split undid is not one either.
     *
     * @param list<TracedCue> $sources
     * @param list<TracedCue> $outputs
     */
    private static function isUnchanged(array $sources, array $outputs): bool
    {
        if ($sources === [] || count($sources) !== count($outputs)) {
            return false;
        }
        usort($outputs, static fn(TracedCue $a, TracedCue $b): int => $a->startMs <=> $b->startMs);
        foreach ($sources as $i => $source) {
            $output = $outputs[$i];
            if ($source->startMs !== $output->startMs
                || $source->endMs !== $output->endMs
                || self::lines($source->text) !== self::lines($output->text)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The steps whose change lasted to the output, each with the aspects that lasted.
     *
     * A step counts when an aspect it changed differs between the group's source cues and
     * its output cues, so a lyric moved to the top and lowered again names neither step. A
     * changed group whose every step was undone keeps them all, because some step made the
     * change and hiding it would leave the group without a reason.
     *
     * @param array<string, int> $aspects Each reason's value and the aspects it changed.
     * @param list<TracedCue> $sources
     * @param list<TracedCue> $outputs
     * @return list<FixStep>
     */
    private static function lastingSteps(array $aspects, array $sources, array $outputs, bool $dropped): array
    {
        $words = static fn(TracedCue $cue): string => FixStep::words($cue->text);
        $times = static fn(TracedCue $cue): string => $cue->startMs . '-' . $cue->endMs;
        $top = static fn(TracedCue $cue): string => FixStep::isTop($cue->text) ? 'top' : 'bottom';

        $net = 0;
        if ($dropped || count($sources) !== 1 || count($outputs) !== 1) {
            $net |= FixStep::STRUCTURE;
        }
        if (array_map($words, $sources) !== array_map($words, $outputs)) {
            $net |= FixStep::TEXT;
        }
        if (array_map($times, $sources) !== array_map($times, $outputs)) {
            $net |= FixStep::TIMING;
        }
        if (self::distinct(array_map($top, $sources)) !== self::distinct(array_map($top, $outputs))) {
            $net |= FixStep::POSITION;
        }

        $lasting = [];
        foreach ($aspects as $reason => $changed) {
            if (($changed & $net) !== 0) {
                $lasting[] = new FixStep(FixReason::from($reason), $changed & $net);
            }
        }
        if ($lasting !== []) {
            return $lasting;
        }

        return array_map(
            static fn(string $reason, int $changed): FixStep => new FixStep(FixReason::from($reason), $changed),
            array_keys($aspects),
            $aspects,
        );
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function distinct(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }

    /**
     * The kinds of change a group's steps made.
     *
     * A step's reason names its usual kind, and what lasted can say otherwise. A separation
     * that left one cue only rewrote it, as a lyric line is when its notes and italics are
     * tidied. A placement step whose position change was undone but whose timing held, as
     * when lowering a cue also ends it before the next, retimed it. Overlap removal merged the
     * cues it joined, retimed a cue it shortened, and rewrote a cue a split had parted and it
     * joined again. The clean removed a cue, or rewrote one it corrected.
     *
     * @param list<FixStep> $steps
     * @return list<FixChangeKind>
     */
    private static function kinds(array $steps, int $afterCount): array
    {
        $kinds = [];
        foreach ($steps as $step) {
            $kind = $step->reason->kind();
            if ($kind === FixChangeKind::Split && $afterCount < 2) {
                $kind = FixChangeKind::Rewritten;
            }
            if ($step->reason === FixReason::Cleaned && !$step->touches(FixStep::STRUCTURE)) {
                $kind = FixChangeKind::Rewritten;
            }
            if ($step->reason === FixReason::OverlapsRemoved) {
                $kind = match (true) {
                    $step->touches(FixStep::STRUCTURE) => FixChangeKind::Merged,
                    $step->touches(FixStep::TIMING) => FixChangeKind::Retimed,
                    $step->touches(FixStep::TEXT) => FixChangeKind::Rewritten,
                    default => $kind,
                };
            }
            if ($kind === FixChangeKind::Moved && !$step->touches(FixStep::POSITION)) {
                $kind = match (true) {
                    $step->touches(FixStep::TIMING) => FixChangeKind::Retimed,
                    $step->touches(FixStep::TEXT) => FixChangeKind::Rewritten,
                    default => FixChangeKind::Moved,
                };
            }
            $kinds[$kind->value] = $kind;
        }

        return array_values($kinds);
    }

    /**
     * @param list<FixPreviewGroup> $groups
     * @return array<string, int>
     */
    private static function countKinds(array $groups): array
    {
        $counts = [];
        foreach ($groups as $group) {
            foreach ($group->kinds as $kind) {
                $counts[$kind->value] = ($counts[$kind->value] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** A short key of a cue's times and text, which takes a fifth of the memory the text does. */
    private static function key(int $startMs, int $endMs, string $visibleText): string
    {
        return hash('xxh128', $startMs . '|' . $endMs . '|' . $visibleText, true);
    }

    /** Cue text with its line endings made one, since the fixer writes "\n" alone. */
    private static function lines(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /** @param array<int, int> $parent */
    private static function find(array &$parent, int $node): int
    {
        while ($parent[$node] !== $node) {
            $parent[$node] = $parent[$parent[$node]];
            $node = $parent[$node];
        }

        return $node;
    }

    /** @param array<int, int> $parent */
    private static function union(array &$parent, int $a, int $b): void
    {
        $parent[self::find($parent, $a)] = self::find($parent, $b);
    }
}
