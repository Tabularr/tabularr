<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cover\CoverBoxStyle;
use App\MediaProcessing\Subtitles\Cover\CoverFonts;
use App\MediaProcessing\Subtitles\Cover\CoverPreview;
use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffGroup;
use App\Web\Presenters\Diff\CueDiffNote;

/**
 * Builds the Cover panel from the focused SRT and the options Cover Burned-In Subtitles runs
 * with, through the task's own {@see CoverPreview}, so the box the video shows is the script
 * the Apply writes.
 *
 * Each diff row is one fix group: its source cues Before, and the boxes they became After,
 * each with its cover timing against the fixed cue. A row that only Box Lead Time and Box
 * Hold Time changed is timing only, and the view folds it as Fix folds an unchanged cue. A row
 * whose gap the bridge closed is Bridged.
 *
 * @phpstan-import-type CoverPreviewData from CoverPreview
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type CoverPosition array{bottomMargin: int, fontSize: float, boxPadding: float, scriptHeight: int, font: string, previewFont: string}
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}
 * @phpstan-type CoverPanel array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, options: StepOptionsView, videoId: int, diff: CueDiff|null, script: string, cover: CoverPosition, warning: string, result: RowResult|null}
 */
final readonly class SubtitleCoverStep
{
    public function __construct(
        private SubtitleStepOptions $stepOptions,
        private SubtitleStepTextReader $textReader,
        private CoverPreview $coverPreview,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param list<string> $excluded
     * @return array{panel: CoverPanel, results: array<string, RowResult>, focus: string}
     */
    public function panel(SubtitleApplyRequest $request, SubtitleApplyRouting $routing, SubtitleInventory $inventory, array $excluded, string $focus, string $preset): array
    {
        $routed = [];
        foreach ($routing->routes as $route) {
            foreach ($route->sourceKeys as $key) {
                $routed[$key] = true;
            }
        }
        $keys = [];
        foreach ($request->selections as $selection) {
            if (isset($routed[$selection->key]) && !in_array($selection->key, $excluded, true) && $inventory->find($selection->key) !== null) {
                $keys[] = $selection->key;
            }
        }
        $taskClass = SubtitleApplyAction::Cover->taskClass(SubtitleOrigin::External);
        $options = $this->stepOptions->describe([$taskClass => SubtitleOrigin::External], $request->options, [], $preset);
        $defaults = [];
        foreach ($this->taskRegistry->forClass($taskClass)?->getDefaultOptions() ?? [] as $key => $value) {
            $defaults[(string) $key] = $value;
        }
        $values = [...$defaults, ...$request->options];
        $focus = in_array($focus, $keys, true) ? $focus : ($keys[0] ?? '');
        $position = array_search($focus, $keys, true);
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = null;
        foreach ($inventory->videos as $candidate) {
            if ($source !== null && $candidate->videoId === $source->videoId) {
                $video = $candidate;
                break;
            }
        }
        $style = CoverTaskOptions::style($values);
        $panel = [
            'focus' => $focus,
            'external' => true,
            'videoName' => $video === null ? '' : SubtitleStepPresenter::codeOf($video),
            'name' => $source === null ? '' : $source->fileName,
            'position' => $position === false ? 0 : $position + 1,
            'total' => count($keys),
            'previous' => $position === false ? '' : ($keys[$position - 1] ?? ''),
            'next' => $position === false ? '' : ($keys[$position + 1] ?? ''),
            'state' => 'empty',
            'reason' => '',
            'options' => $options,
            'videoId' => $video === null ? 0 : $video->videoId,
            'diff' => null,
            'script' => '',
            'cover' => [
                'bottomMargin' => $style->bottomMargin,
                'fontSize' => $style->fontSize,
                'boxPadding' => $style->boxPadding,
                'scriptHeight' => CoverBoxStyle::SCRIPT_HEIGHT,
                'font' => $style->font,
                'previewFont' => CoverFonts::previewFamily($style->font),
            ],
            'warning' => '',
            'result' => null,
        ];
        if ($source === null || $video === null) {
            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }

        $read = $this->read($source);
        if ($read['reason'] !== '') {
            $panel['state'] = 'failed';
            $panel['reason'] = $read['reason'];

            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }
        $built = $this->coverPreview->fromText($read['text'], $source->path, $values)->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not preview Cover on ') . $source->key() . ': ' . $built->getMessage(), LogChannel::SUBTITLE_MANAGER);
            $panel['state'] = 'failed';
            $panel['reason'] = ReaderMessage::of($built);

            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }
        /** @var CoverPreviewData $cover */
        $cover = $built->getValue();
        $panel['state'] = 'ready';
        $panel['reason'] = $cover['refused'];
        $panel['script'] = $cover['afterText'];
        $panel['warning'] = $cover['cleanSkipped'] === '' ? '' : SubtitleCleaningTaskOption::skippedNote();
        $panel['diff'] = $cover['refused'] === '' ? self::diff($cover, CoverTaskOptions::fixFirst($values)) : null;
        $boxes = substr_count($cover['afterText'], "\nDialogue:");
        $bridged = count($cover['bridgedIndexes']);
        $chips = match (true) {
            $cover['refused'] === CoverPreview::NOTHING_TO_COVER => [['text' => 'Nothing to cover', 'kind' => 'muted']],
            $cover['refused'] !== '' => [['text' => 'Cannot cover', 'kind' => 'warn']],
            default => [['text' => CountFormatter::withNoun($boxes, 'box', 'boxes'), 'kind' => 'neutral']],
        };
        if ($cover['refused'] === '' && $bridged > 0) {
            $chips[] = ['text' => CountFormatter::withNoun($bridged, 'gap closed', 'gaps closed'), 'kind' => 'neutral'];
        }
        $fingerprint = $read['fingerprint'];
        $panel['result'] = [
            'chips' => $chips,
            'changed' => $cover['refused'] === '' && $boxes > 0,
            'fingerprint' => $fingerprint,
        ];

        return ['panel' => $panel, 'results' => [$focus => $panel['result']], 'focus' => $focus];
    }

    /** @return array{reason: string, text: string, fingerprint: array{size: int, mtime: int}|null} */
    private function read(SubtitleSource $source): array
    {
        $read = $this->textReader->readExternal($source);
        $dated = $read->fingerprint;
        if (!$read->isRead() || $dated === null) {
            return self::unreadable($read->reason !== '' ? $read->reason : 'The subtitle cannot be read.');
        }

        return ['reason' => '', 'text' => $read->text, 'fingerprint' => ['size' => $dated->size, 'mtime' => $dated->mtime]];
    }

    /** @return array{reason: string, text: string, fingerprint: null} */
    private static function unreadable(string $reason): array
    {
        return ['reason' => $reason, 'text' => '', 'fingerprint' => null];
    }

    /**
     * The rows of the cover diff. With Fix Subtitles First off, or when the fix groups do not name every
     * fixed cue once, each source cue is its own row. Each box's timing is measured against
     * the fixed cue it covers, and a box whose gap the bridge closed is marked Bridged.
     *
     * @param CoverPreviewData $cover
     */
    private static function diff(array $cover, bool $fixFirst): CueDiff
    {
        $fixGroups = $fixFirst && self::groupsCoverEveryCue($cover['fixGroups'], $cover['fixed'])
            ? $cover['fixGroups']
            : self::oneToOne($cover['before'], $cover['fixed'], !$fixFirst);
        $bridged = array_fill_keys($cover['bridgedIndexes'], true);
        $groupOf = static function (FixPreviewGroup $group) use ($cover, $bridged): CueDiffGroup {
            $kinds = $group->changed ? array_map(static fn($kind): string => $kind->value, $group->kinds) : [];
            $notes = $group->changed
                ? array_map(static fn(FixReason $reason): CueDiffNote => new CueDiffNote($reason->label(), $reason->optionKey()), $group->reasons)
                : [];
            $marks = [];
            foreach ($group->after as $offset) {
                if (isset($bridged[$cover['fixed']->cues[$offset]->index])) {
                    $marks[$offset] = 'Bridged';
                }
            }
            if ($marks !== []) {
                $kinds[] = SubtitleDiffKinds::BRIDGED;
                $notes[] = new CueDiffNote('Close Box Gaps', CoverTaskOptions::CLOSE_GAPS);
            }

            return new CueDiffGroup($group->before, $group->after, $kinds, notes: $notes, afterMarks: $marks);
        };
        $groups = static function () use ($fixGroups, $groupOf): \Generator {
            foreach ($fixGroups as $group) {
                yield $groupOf($group);
            }
        };
        $diff = CueDiffBuilder::build($cover['before'], $cover['after'], $groups, SubtitleDiffKinds::cover(), timing: true, reference: $cover['fixed'], seekAfter: true);

        return $diff->timingOnly > 0 ? $diff->withSame('Timing only', 'cue with cover timing only|cues with cover timing only') : $diff;
    }

    /**
     * Whether the fix groups name each fixed cue exactly once, so a group's After offsets
     * index the cover's cue lists.
     *
     * @param list<FixPreviewGroup> $groups
     */
    private static function groupsCoverEveryCue(array $groups, CueList $fixed): bool
    {
        if ($groups === []) {
            return false;
        }
        $offsets = [];
        foreach ($groups as $group) {
            foreach ($group->after as $offset) {
                $offsets[] = $offset;
            }
        }
        sort($offsets);

        return $offsets === range(0, $fixed->count() - 1);
    }

    /**
     * One unchanged group per fixed cue. With no fix stage, Before and fixed hold the same
     * cues, so each pairs with its source. Otherwise no source is named.
     *
     * @return list<FixPreviewGroup>
     */
    private static function oneToOne(CueList $before, CueList $fixed, bool $paired): array
    {
        $groups = [];
        foreach (array_keys($fixed->cues) as $offset) {
            $groups[] = new FixPreviewGroup($paired && $offset < $before->count() ? [$offset] : [], [$offset], [], [], false);
        }

        return $groups;
    }
}
