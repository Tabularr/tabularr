<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffChoice;
use App\Web\Presenters\Diff\CueDiffEdit;
use App\Web\Presenters\Diff\CueDiffGroup;
use App\Web\Presenters\Diff\CueDiffNote;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Builds the Fix panel from the focused source and the options its tasks apply.
 *
 * A request reads one subtitle. Its fingerprint travels with the preview to Apply.
 *
 * @phpstan-import-type FixPreviewData from FixPreview
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int, text?: string}|null}
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type FixPanel array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, options: StepOptionsView, videoId: int, diff: CueDiff|null, beforeText: string, afterText: string, warning: string, result: RowResult|null}
 */
final readonly class SubtitleFixStep
{
    /** A bold, underline, strikethrough, or font tag, which a player shows as styling. */
    private const string STYLING_TAG = '/<\/?(?:b|u|s|font)(?:\s[^<>]*)?>/i';

    public function __construct(
        private SubtitleStepOptions $stepOptions,
        private SubtitlePreviewReader $reader,
        private SubtitleStepTextReader $textReader,
        private FixPreview $fixPreview,
        private TaskRegistry $taskRegistry,
        private LanguageUtils $languageUtils,
        private MercureSettings $mercureSettings,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param list<string> $excluded
     * @return array{panel: FixPanel, results: array<string, RowResult>, focus: string}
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
        $kinds = [];
        $holdsOf = [];
        foreach ($request->selections as $selection) {
            $source = $inventory->find($selection->key);
            if ($source === null) {
                continue;
            }
            $kinds[$source->origin->value] = $source->origin;
            if (isset($routed[$selection->key]) && !in_array($selection->key, $excluded, true)) {
                $keys[] = $selection->key;
                $holdsOf[$selection->key] = new CueHolds($selection->cueEdits, $selection->undoneChanges);
            }
        }
        $tasks = [];
        foreach ([SubtitleOrigin::External, SubtitleOrigin::Embedded] as $kind) {
            if (isset($kinds[$kind->value])) {
                $tasks[SubtitleApplyAction::Fix->taskClass($kind)] = $kind;
            }
        }
        $options = $this->stepOptions->describe($tasks, $request->options, [], $preset);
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
        $panel = [
            'focus' => $focus,
            'external' => $source?->isExternal() ?? false,
            'videoName' => $video === null ? '' : ($video->episodeCode() !== '' ? $video->episodeCode() : $video->titleName),
            'name' => $source === null ? '' : $this->nameOf($source),
            'position' => $position === false ? 0 : $position + 1,
            'total' => count($keys),
            'previous' => $position === false ? '' : ($keys[$position - 1] ?? ''),
            'next' => $position === false ? '' : ($keys[$position + 1] ?? ''),
            'state' => 'empty',
            'reason' => '',
            'mercureUrl' => '',
            'options' => $options,
            'videoId' => $video === null ? 0 : $video->videoId,
            'diff' => null,
            'beforeText' => '',
            'afterText' => '',
            'warning' => '',
            'result' => null,
        ];
        if ($source === null || $video === null) {
            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }

        $read = $this->read($video, $source);
        if ($read['state'] !== 'ready') {
            $panel['state'] = $read['state'];
            $panel['reason'] = $read['reason'];
            if ($read['state'] === 'pending') {
                $panel['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)]);
            }

            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }

        $defaults = [];
        foreach ($this->taskRegistry->forClass(SubtitleApplyAction::Fix->taskClass($source->origin))?->getDefaultOptions() ?? [] as $key => $value) {
            $defaults[(string) $key] = $value;
        }
        $values = [...$defaults, ...$request->options];
        $mp4 = !$source->isExternal() && ContainerFormat::fromExtension(TempDirectoryNames::extensionOf($video->path)) === ContainerFormat::Mp4;
        $removeOverlaps = Cast::toBool($values[FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL] ?? FixEmbeddedSubtitles::DEFAULT_MP4_OVERLAP_REMOVAL);
        $holds = $holdsOf[$focus] ?? new CueHolds();
        $fixed = $this->fixPreview->fromText($read['text'], $read['name'], $values, $mp4 && $removeOverlaps, $holds)
            ->log($this->resultHandler, __METHOD__);
        if ($fixed->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not preview Fix on ') . $source->key() . ': ' . $fixed->getMessage(), LogChannel::SUBTITLE_MANAGER);
            $panel['state'] = 'failed';
            $panel['reason'] = ReaderMessage::of($fixed);

            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }
        $fix = $fixed->getValue();
        $panel['state'] = 'ready';
        $panel['reason'] = $fix['refused'];
        $panel['beforeText'] = $read['text'];
        $panel['afterText'] = $fix['afterText'];
        $panel['warning'] = $mp4 && !$removeOverlaps
            ? 'An MP4 shows one cue at a time. Apply fails if the fixed track still overlaps.'
            : ($fix['cleanSkipped'] === '' ? '' : SubtitleCleaningTaskOption::skippedNote());
        $panel['diff'] = self::diff($fix, $holds);
        $fingerprint = $read['fingerprint'];
        $count = count(array_filter($fix['groups'], static fn(FixPreviewGroup $group): bool => $group->changed));
        $chips = match (true) {
            $fix['refused'] !== '' => [['text' => 'Cannot fix', 'kind' => 'warn']],
            $count > 0 => [['text' => CountFormatter::withNoun($count, 'change', 'changes'), 'kind' => 'note']],
            default => [['text' => 'No Change', 'kind' => 'muted']],
        };
        if ($count > 0 && !$source->isExternal() && $fix['refused'] === '') {
            $chips[] = ['text' => 'Extracted, fixed, and put back', 'kind' => 'note'];
        }
        $panel['result'] = [
            'chips' => $chips,
            'changed' => $count > 0 && $fix['refused'] === '',
            'fingerprint' => $fingerprint?->toPage(),
        ];

        return ['panel' => $panel, 'results' => [$focus => $panel['result']], 'focus' => $focus];
    }

    /** @return array{state: string, reason: string, text: string, name: string, fingerprint: ?SourceFingerprint} */
    private function read(VideoSubtitles $video, SubtitleSource $source): array
    {
        if ($source->isExternal()) {
            $read = $this->textReader->readExternal($source);
            if (!$read->isRead()) {
                return self::unreadable($read->reason);
            }

            return ['state' => 'ready', 'reason' => '', 'text' => $read->text, 'name' => $source->path, 'fingerprint' => $read->fingerprint];
        }

        $content = $this->reader->read(new LocatedSubtitleSource($video, $source));
        if ($content->state === SubtitlePreviewState::Pending) {
            return ['state' => 'pending', 'reason' => '', 'text' => '', 'name' => '', 'fingerprint' => null];
        }
        if ($content->state !== SubtitlePreviewState::Ready || $content->textPath === null) {
            return self::unreadable($content->reason !== '' ? $content->reason : 'The track has no text to fix.');
        }
        // The embedded text cache's own copy of the track, under the data root.
        $text = @file_get_contents($content->textPath);
        if ($text === false) {
            return self::unreadable('The subtitle cannot be read.');
        }

        return ['state' => 'ready', 'reason' => '', 'text' => $text, 'name' => SubtitleApplyGates::extractedTrackName($source, 'srt'), 'fingerprint' => $source->fingerprint?->ofText($text, strtolower(TempDirectoryNames::extensionOf($content->textPath)))];
    }

    /**
     * Whether a row of one cue on each side reads the same on both sides while the bold,
     * underline, strikethrough, or font tags a player shows differ, as when Restyle Punctuation and
     * Capitals removes a font color. An italic tag is left out, because the text a viewer sees
     * already draws italics, and an italic tag closed at the end of a cue styles nothing more.
     */
    private static function onlyStylingChanged(CueList $before, CueList $after, FixPreviewGroup $group): bool
    {
        if (count($group->before) !== 1 || count($group->after) !== 1) {
            return false;
        }
        $old = $before->cues[$group->before[0]] ?? null;
        $new = $after->cues[$group->after[0]] ?? null;
        if ($old === null || $new === null || $old->text !== $new->text) {
            return false;
        }
        $styling = static fn(string $markup): array => preg_match_all(self::STYLING_TAG, $markup, $tags) > 0 ? array_map(strtolower(...), $tags[0]) : [];

        return $styling($old->markup) !== $styling($new->markup);
    }

    /** @return array{state: string, reason: string, text: string, name: string, fingerprint: null} */
    private static function unreadable(string $reason): array
    {
        return ['state' => 'failed', 'reason' => $reason, 'text' => '', 'name' => '', 'fingerprint' => null];
    }

    /**
     * The diff of a fix: one row per fix group, each reason linking to the option behind it.
     *
     * A changed row offers Undo, which leaves its change out and names every source cue the
     * change took. A row whose change a person left out is Undone, with Redo, and a row of a cue a
     * person edited is Edited, with Undo, which gives the cue back to the fix. A row made from one
     * source cue, whose After side holds at most one cue, lets a person edit that cue.
     *
     * @param FixPreviewData $fix
     */
    private static function diff(array $fix, CueHolds $holds = new CueHolds()): CueDiff
    {
        $count = [];
        foreach ($fix['before']->cues as $cue) {
            $identity = CueHolds::identity($cue);
            $count[$identity] = ($count[$identity] ?? 0) + 1;
        }
        $groupOf = static function (FixPreviewGroup $group) use ($fix, $holds, $count): CueDiffGroup {
            $identities = array_map(static fn(int $offset): string => CueHolds::identity($fix['before']->cues[$offset]), $group->before);
            $unique = $identities !== [] && array_filter($identities, static fn(string $identity): bool => ($count[$identity] ?? 0) !== 1) === [];
            $edited = count($identities) === 1 && isset($holds->edits[$identities[0]]);
            $undone = $identities !== [] && !$edited && array_filter($identities, static fn(string $identity): bool => !$holds->isUndone($identity)) === [];
            $kinds = match (true) {
                $edited => [SubtitleDiffKinds::EDITED],
                $undone => [SubtitleDiffKinds::UNDONE],
                $group->changed => $group->kinds === [] ? [FixChangeKind::Rewritten->value] : array_map(static fn(FixChangeKind $kind): string => $kind->value, $group->kinds),
                default => [],
            };
            $choice = match (true) {
                !$unique => null,
                $edited => new CueDiffChoice($identities[0], CueDiffChoice::UNDO, true, CueDiffChoice::EDIT),
                $undone => new CueDiffChoice(implode(' ', $identities), CueDiffChoice::REDO, true, CueDiffChoice::CHANGE),
                $group->changed => new CueDiffChoice(implode(' ', $identities), CueDiffChoice::UNDO, false, CueDiffChoice::CHANGE),
                default => null,
            };
            $editable = $unique && count($identities) === 1 && count($group->after) <= 1;
            $shown = $group->after === [] ? $fix['before']->cues[$group->before[0] ?? 0] ?? null : $fix['after']->cues[$group->after[0]] ?? null;

            return new CueDiffGroup(
                before: $group->before,
                after: $group->after,
                kinds: $kinds,
                notes: $edited || $undone ? [] : array_map(static fn(FixReason $reason): CueDiffNote => new CueDiffNote($reason->label(), $reason->optionKey()), $group->reasons),
                choice: $choice,
                // A row whose sides read the same but whose styling a player shows changed draws its
                // tags, so the change shows.
                markup: $group->changed && !$edited && self::onlyStylingChanged($fix['before'], $fix['after'], $group),
                // The change labels say, one sentence for each rule, what changed the cue, because
                // a change such as an italic tag closed at the end of a cue shows nothing in either side.
                labelTooltip: $edited || $undone ? '' : implode(' ', $group->sentences()),
                edit: $editable && $shown !== null ? new CueDiffEdit($identities[0], $holds->edits[$identities[0]] ?? SubtitleCleanDiff::editable($shown->markup), $edited) : null,
            );
        };
        $groups = static function () use ($fix, $groupOf): \Generator {
            foreach ($fix['groups'] as $group) {
                yield $groupOf($group);
            }
        };

        // A Before cue that shows nothing, as many a cue Fix removes does, writes Empty, so its row
        // says why its Before is blank.
        return CueDiffBuilder::build($fix['before'], $fix['after'], $groups, SubtitleDiffKinds::fixStep(), timing: true, markEmpty: true);
    }

    private function nameOf(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return $source->fileName;
        }
        $language = $source->languageName($this->languageUtils) ?: 'No language';

        return implode(', ', [$source->title !== '' ? $source->title : $language, 'Track ' . ($source->streamOrder ?? '?'), $source->format->label()]);
    }
}
