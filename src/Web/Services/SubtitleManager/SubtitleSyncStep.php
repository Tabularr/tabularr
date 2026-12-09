<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonStatus;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Web\Presenters\SubtitlePreviewPresenter;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Step 2's Basic Sync panel for one request: the offset and speed, the focused subtitle's
 * cues before and after, the text its video plays, and the result the left column shows.
 *
 * The panel draws its own controls rather than the options panel, because they are the
 * tool. Their values are run options, so a preset and a Save As work as in the other
 * panels. Each cue row carries its source times, which `app/subtitle-step-sync` retimes in
 * the browser while a value changes, before the server draws the panel again.
 *
 * The focused subtitle's timing is compared with another subtitle of its video, as New Subtitles
 * compares it, whether or not New Subtitles lists it. A sure answer is said above the controls,
 * and when one subtitle is checked its offset and speed travel as `suggest`, which
 * `app/subtitle-step-sync` fills in once when the step opens. One offset applies to every
 * checked subtitle, so with more than one checked nothing is filled in. An answer that is not sure
 * says nothing.
 *
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}
 * @phpstan-type SyncRow array{n: int, startMs: int, endMs: int, start: string, end: string, newStart: string, newEnd: string, removed: bool, lines: list<string>, class: string}
 * @phpstan-type SyncComparison array{note: string, waiting: bool, suggest: array{offset_ms: int, speed: string}|null}
 * @phpstan-type SyncPanel array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, playerKind: string, videoId: int, offset: int, speed: string, factor: float, speeds: list<array{value: string, label: string}>, hundredths: bool, invalid: string, noChange: bool, summary: string, refusal: string, staysAsItIs: bool, rows: list<SyncRow>, source: array{kind: string, text: string}|null, after: array{kind: string, text: string}|null, options: StepOptionsView, result: RowResult|null, comparison: SyncComparison|null}
 */
final readonly class SubtitleSyncStep
{
    public function __construct(
        private SubtitleStepOptions $options,
        private SubtitleSyncPreviewer $previewer,
        private LanguageUtils $languageUtils,
        private MercureSettings $mercureSettings,
        private SubtitleComparisonService $comparisons,
    ) {}

    /**
     * @param list<string> $excluded the subtitles unchecked on the left
     * @return array{panel: SyncPanel, results: array<string, RowResult>, focus: string}
     */
    public function panel(
        SubtitleApplyRequest $request,
        SubtitleApplyRouting $routing,
        SubtitleInventory    $inventory,
        array                $excluded,
        string               $focus,
        string               $preset,
    ): array {
        $routed = [];
        foreach ($routing->routes as $route) {
            foreach ($route->sourceKeys as $key) {
                $routed[$key] = true;
            }
        }
        $keys = [];
        $tasks = [];
        foreach ($request->selections as $selection) {
            $source = $inventory->find($selection->key);
            if ($source === null) {
                continue;
            }
            $tasks[SubtitleApplyAction::Sync->taskClass($source->origin)] = $source->origin;
            if (isset($routed[$selection->key]) && !in_array($selection->key, $excluded, true)) {
                $keys[] = $selection->key;
            }
        }
        $options = $this->options->describe($tasks, $request->options, [], $preset);
        $values = [...SubtitleSyncTaskOption::DEFAULTS, ...$options['values']];
        $options['fields'] = [];
        $changeResult = SubtitleSyncTaskOption::fromValues($values);
        $change = $changeResult->isSuccess() ? $changeResult->getValue() : null;

        $focus = in_array($focus, $keys, true) ? $focus : ($keys[0] ?? '');
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = $source === null ? null : self::videoOf($inventory, $source->videoId);
        $preview = $source === null || $video === null ? null : $this->previewer->preview($video, $source, $change);

        $panel = [
            'focus' => $focus,
            'external' => $source?->isExternal() ?? false,
            'videoName' => $video === null ? '' : ($video->episodeCode() !== '' ? $video->episodeCode() : $video->titleName),
            'name' => $source === null ? '' : $this->nameOf($source),
            'position' => $source === null ? 0 : (int) array_search($focus, $keys, true) + 1,
            'total' => count($keys),
            'previous' => '',
            'next' => '',
            'state' => $preview === null ? 'empty' : $preview->state->value,
            'reason' => $preview->reason ?? '',
            'mercureUrl' => $preview?->state === SubtitlePreviewState::Pending && $video !== null
                ? $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)])
                : '',
            'playerKind' => $source !== null && in_array($source->format, [SubtitleFormat::Ass, SubtitleFormat::Ssa], true) ? 'ass' : 'text',
            'videoId' => $video->videoId ?? 0,
            'offset' => Cast::toInt($values[SubtitleSyncTaskOption::OFFSET]),
            'speed' => Cast::toString($values[SubtitleSyncTaskOption::SPEED]),
            'factor' => Cast::toFloat($values[SubtitleSyncTaskOption::FACTOR]),
            'speeds' => SubtitleSpeed::choices(),
            'hundredths' => $preview?->isAss() ?? false,
            'invalid' => $changeResult->isFailure() ? ReaderMessage::of($changeResult) : '',
            'noChange' => $change === null || $change->isNoChange(),
            'summary' => $change?->describe() ?? '',
            'refusal' => $preview?->retiming?->refusal() ?? '',
            'staysAsItIs' => $source !== null && !$source->isExternal() && ($preview?->retiming?->keepsNoCue() ?? false),
            'rows' => [],
            'source' => null,
            'after' => null,
            'options' => $options,
            'result' => null,
            'comparison' => null,
        ];
        if ($source !== null && $video !== null) {
            $panel['comparison'] = $this->comparison($source, $video, count($keys) === 1);
            if ($panel['comparison'] !== null && $panel['comparison']['waiting'] && $panel['mercureUrl'] === '') {
                $panel['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)]);
            }
        }
        if ($source !== null && $panel['position'] > 0) {
            $panel['previous'] = $keys[$panel['position'] - 2] ?? '';
            $panel['next'] = $keys[$panel['position']] ?? '';
        }
        if ($preview !== null && $preview->state === SubtitlePreviewState::Ready && $preview->cues !== null) {
            $kind = $panel['playerKind'];
            $panel['rows'] = array_map(
                static fn(Cue $cue, int $at): array => self::row($cue, $at + 1, $change, $preview->isAss()),
                $preview->cues->cues,
                array_keys($preview->cues->cues),
            );
            $panel['source'] = ['kind' => $kind, 'text' => $preview->sourceText];
            $panel['after'] = $preview->retiming === null ? null : ['kind' => $kind, 'text' => $preview->retiming->text];
            $panel['result'] = self::result($source, $preview, $change);
        }

        return [
            'panel' => $panel,
            'results' => $panel['result'] === null ? [] : [$focus => $panel['result']],
            'focus' => $focus,
        ];
    }

    /**
     * What the timing comparison of the focused subtitle says above the controls, or null when it
     * says nothing: a subtitle whose cues Tabularr cannot read, or a comparison that is not sure.
     * `suggest` is the change to fill in, when one subtitle is checked and the change moves its
     * lines noticeably.
     *
     * @return SyncComparison|null
     */
    private function comparison(SubtitleSource $source, VideoSubtitles $video, bool $alone): ?array
    {
        $request = self::comparisonRequest($source, $video);
        if ($request === null) {
            return null;
        }
        $now = time();
        $comparison = $this->comparisons->known([$request], $now)[$request->key()] ?? $this->comparisons->compare($request, $now);
        $note = $comparison?->syncNote() ?? '';
        if ($comparison === null || $note === '') {
            return null;
        }
        $change = $alone ? $comparison->basicSync() : null;

        return [
            'note' => $note,
            'waiting' => $comparison->status === SubtitleComparisonStatus::Waiting,
            'suggest' => $change === null ? null : [SubtitleSyncTaskOption::OFFSET => $change['offset'], SubtitleSyncTaskOption::SPEED => $change['speed']->value],
        ];
    }

    /**
     * The comparison a subtitle asks for in Edit Subtitles, or null for one whose cues cannot be
     * read. A file's key holds its size and modified time, so a file that changed is compared
     * again, and a track is dated by its video's stamp.
     */
    private static function comparisonRequest(SubtitleSource $source, VideoSubtitles $video): ?SubtitleComparisonRequest
    {
        $stamp = SubtitleComparisonRequest::stamp($video->fingerprint->size, $video->fingerprint->mtime);
        if ($source->isExternal()) {
            if (!CueListLoader::canRead(pathinfo($source->path, PATHINFO_EXTENSION))) {
                return null;
            }

            return new SubtitleComparisonRequest('edit:' . $source->key() . '|' . SubtitleComparisonService::fileStamp($source->path), $video->videoId, $stamp, $source->languageCode, $source->path);
        }
        if (!$source->format->isText()) {
            return null;
        }

        return new SubtitleComparisonRequest('edit:' . $source->key(), $video->videoId, $stamp, $source->languageCode, null, $source->streamOrder ?? -1, $source->uniqueId);
    }

    /**
     * One row of the cue table, where `$line` is the cue's place in the file, counted from 1, by
     * which a change in parts finds the part that moves it.
     *
     * @return SyncRow
     */
    private static function row(Cue $cue, int $line, ?SubtitleSyncChange $change, bool $hundredths): array
    {
        $times = $change === null ? [$cue->startMs, $cue->endMs] : $change->cueTimes($cue->startMs, $cue->endMs, $line, $hundredths);
        $classes = array_keys(array_filter(['is-italic' => $cue->italic, 'is-sound' => $cue->soundDescription, 'is-lyrics' => $cue->lyrics]));

        return [
            'n' => $cue->index,
            'startMs' => $cue->startMs,
            'endMs' => $cue->endMs,
            'start' => SubtitlePreviewPresenter::cueTime($cue->startMs),
            'end' => SubtitlePreviewPresenter::cueTime($cue->endMs),
            'newStart' => $times === null ? '' : SubtitlePreviewPresenter::cueTime($times[0]),
            'newEnd' => $times === null ? '' : SubtitlePreviewPresenter::cueTime($times[1]),
            'removed' => $times === null,
            'lines' => $cue->text === '' ? [] : explode("\n", $cue->text),
            'class' => implode(' ', $classes),
        ];
    }

    /**
     * What the left column shows for the previewed subtitle: how many cues move, and how many
     * the sync removes.
     *
     * @return RowResult|null
     */
    private static function result(SubtitleSource $source, SubtitleSyncPreview $preview, ?SubtitleSyncChange $change): ?array
    {
        $retiming = $preview->retiming;
        if ($retiming === null || $change === null || $change->isNoChange()) {
            return null;
        }
        $fingerprint = $preview->fingerprint === null ? null : ['size' => $preview->fingerprint->size, 'mtime' => $preview->fingerprint->mtime];
        if ($retiming->keepsNoCue() && !$source->isExternal()) {
            return ['chips' => [['text' => 'Stays as it is', 'kind' => 'muted']], 'changed' => false, 'fingerprint' => $fingerprint];
        }
        $chips = [['text' => CountFormatter::withNoun($retiming->kept(), 'cue moved', 'cues moved'), 'kind' => 'neutral']];
        if ($retiming->dropped > 0) {
            $chips[] = ['text' => $retiming->dropped . ' removed', 'kind' => 'danger'];
        }
        if (!$source->isExternal()) {
            $chips[] = ['text' => 'Retimed and put back', 'kind' => 'note'];
        }

        return ['chips' => $chips, 'changed' => true, 'fingerprint' => $fingerprint];
    }

    private static function videoOf(SubtitleInventory $inventory, int $videoId): ?VideoSubtitles
    {
        foreach ($inventory->videos as $video) {
            if ($video->videoId === $videoId) {
                return $video;
            }
        }

        return null;
    }

    /** The name the file bar shows: the external file's name, or the track's language, number and format. */
    private function nameOf(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return $source->fileName;
        }
        $language = $source->languageCode === '' ? 'No language' : $this->languageUtils->displayName($source->language !== '' ? $source->language : $source->languageCode);

        return implode(', ', [$source->title !== '' ? $source->title : $language, 'Track ' . ($source->streamOrder ?? '?'), $source->format->label()]);
    }
}
