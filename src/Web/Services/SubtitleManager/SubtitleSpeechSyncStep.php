<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Speech\SpeechCertainty;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Speech\SpeechKeptLines;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Speech\SpeechProfiles;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Web\Presenters\SubtitlePreviewPresenter;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Step 2's Sync to Audio panel for one request: what the check of the focused subtitle against
 * the audio of its video found, and what Sync writes.
 *
 * The panel never reads the video. It shows the check {@see SpeechChecks} keeps for the subtitle
 * and the audio track chosen in Run Options, and when none is kept it asks for one, as a person
 * opening the step asks, and waits for Read Audio for Subtitle Checks to publish its end on the video's
 * topic, when the panel draws itself again. A kept check shows the one line of what Sync writes,
 * the speech strip of the speech, the subtitle now, and the subtitle after the sync, each join of
 * a change in parts marked, a table of the parts with a button that plays each from 5 seconds
 * before its first line, and every cue with the times the retimer writes, which can end a cue
 * shorter at a join, and the lines it takes out. A check that found no change gives its reason
 * in one sentence, the figures behind it, and what a person can do instead: Basic Sync, Ask
 * Bazarr to Sync, or another audio track of the video.
 *
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type SpeechRow array{keep?: string, n: int, startMs: int, endMs: int, start: string, end: string, newStartMs: int|null, newEndMs: int|null, newStart: string, newEnd: string, removed: bool, join: bool, lines: list<string>, class: string}
 * @phpstan-type SpeechPart array{number: int, lines: string, at: string, moves: string, speed: string, sure: string, sureReason: string, seekMs: int}
 * @phpstan-type SpeechFact array{label: string, value: string, tooltip?: string}
 * @phpstan-type SpeechStrip array{lengthMs: int, speech: list<array{int, int}>|null, now: list<array{int, int}>, after: list<array{int, int}>, joins: list<int>}
 * @phpstan-type SpeechPanel array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, playerKind: string, videoId: int, kind: string, found: string, refusal: string, facts: list<SpeechFact>, coversOnlyPart: string, takenOut: string, strip: SpeechStrip|null, parts: list<SpeechPart>, rows: list<SpeechRow>, source: array{kind: string, text: string}|null, after: array{kind: string, text: string}|null, audioTracks: list<array{value: string, label: string}>, audioTrack: string, otherTrack: array{value: string, label: string}|null, speeds: string, speedOptions: list<array{value: string, label: string}>, speedChoice: string, options: StepOptionsView, noChange: bool, idleNote: string, result: array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}|null, audioStream: int|null}
 */
final readonly class SubtitleSpeechSyncStep
{
    /** How many stretches the speech strip divides the video into. */
    private const int STRIP_BUCKETS = 400;

    /** How long before a part's first line its Check button starts the video. */
    public const int CHECK_LEAD_MS = 5_000;

    public function __construct(
        private SubtitleStepOptions $options,
        private SubtitleSyncPreviewer $previewer,
        private LanguageUtils $languageUtils,
        private MercureSettings $mercureSettings,
        private SpeechChecks $checks,
        private SpeechProfiles $profiles,
        private MediaInfoRepository $mediaInfo,
        private CueListLoader $cueLoader,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<string> $excluded the subtitles unchecked on the left
     * @return array{panel: SpeechPanel, results: array<string, array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}>, focus: string}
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
        $options['fields'] = [];
        $chosen = Cast::toInt($request->options[SubtitleSyncTaskOption::AUDIO_TRACK] ?? 0);
        $audioStream = $chosen > 0 ? $chosen - 1 : null;
        $speedChoice = Cast::toString($request->options[SubtitleSyncTaskOption::SPEEDS] ?? SubtitleSyncTaskOption::DEFAULT_SPEEDS);
        $speeds = SubtitleSyncTaskOption::speedsOf($speedChoice);

        $focus = in_array($focus, $keys, true) ? $focus : ($keys[0] ?? '');
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = $source === null ? null : self::videoOf($inventory, $source->videoId);
        $position = $source === null ? 0 : (int) array_search($focus, $keys, true) + 1;
        $tracks = $video === null ? [] : $this->audioTracks($video->videoId);

        $panel = [
            'focus' => $focus,
            'external' => $source?->isExternal() ?? false,
            'videoName' => $video === null ? '' : ($video->episodeCode() !== '' ? $video->episodeCode() : $video->titleName),
            'name' => $source === null ? '' : $this->nameOf($source),
            'position' => $position,
            'total' => count($keys),
            'previous' => $position > 1 ? ($keys[$position - 2] ?? '') : '',
            'next' => $position > 0 ? ($keys[$position] ?? '') : '',
            'state' => 'empty',
            'reason' => '',
            'mercureUrl' => '',
            'playerKind' => $source !== null && in_array($source->format, [SubtitleFormat::Ass, SubtitleFormat::Ssa], true) ? 'ass' : 'text',
            'videoId' => $video->videoId ?? 0,
            'kind' => '',
            'found' => '',
            'refusal' => '',
            'facts' => [],
            'coversOnlyPart' => '',
            'takenOut' => '',
            'strip' => null,
            'parts' => [],
            'rows' => [],
            'source' => null,
            'after' => null,
            'audioTracks' => [['value' => '0', 'label' => 'Chosen by Tabularr'], ...array_map(static fn(array $track): array => ['value' => (string) ($track['index'] + 1), 'label' => $track['label']], $tracks)],
            'audioTrack' => (string) $chosen,
            'otherTrack' => null,
            'speeds' => '',
            'speedOptions' => self::speedOptions(),
            'speedChoice' => $speeds === null ? SubtitleSyncTaskOption::DEFAULT_SPEEDS : $speedChoice,
            'options' => $options,
            ...self::footer('empty', false, count($keys)),
            'result' => null,
            'audioStream' => null,
        ];
        if ($source === null || $video === null) {
            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }
        $subject = self::subjectOf($source, $video);
        if ($subject === null) {
            $panel['state'] = 'failed';
            $panel['reason'] = 'The cues of this subtitle cannot be read.';

            return ['panel' => $panel, 'results' => [], 'focus' => $focus];
        }
        $check = $this->checks->forPerson($subject, $audioStream, $speeds);
        if ($check->kind() === SpeechCheckKind::Waiting) {
            $panel['state'] = 'waiting';
            $panel['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::speechChecks($video->videoId)]);

            return ['panel' => [...$panel, ...self::footer('waiting', false, $panel['total'])], 'results' => [], 'focus' => $focus];
        }

        $kind = $check->kind();
        $change = $check->change();
        $panel['kind'] = $kind->value;
        $panel['audioStream'] = $check->audioStream;
        $panel['speeds'] = implode(', ', array_map(static fn(string $speed): string => SubtitleSpeed::tryFrom($speed)?->label() ?? $speed, $check->speedsTried));
        $panel['facts'] = self::facts($check);
        if ($change === null) {
            $panel['state'] = 'ready';
            $panel['found'] = $kind === SpeechCheckKind::InSync ? SpeechCheckWords::found($check) : '';
            $panel['refusal'] = $kind === SpeechCheckKind::InSync ? '' : ucfirst(SpeechCheckWords::reason($check)) . '.';
            $panel['otherTrack'] = $kind === SpeechCheckKind::InSync ? null : self::otherTrack($tracks, $check, $source->languageCode, $this->languageUtils);
        } else {
            $panel['found'] = SpeechCheckWords::found($check);
            $panel['coversOnlyPart'] = $check->coversOnlyPart ? 'The subtitle covers only ' . SpeechCheckWords::percent($check->coverage) . ' of the video, so it may belong to another cut.' : '';
            $panel['takenOut'] = $check->removedLines === [] ? '' : self::linesInWords($check->removedLines)
                . (count($check->removedLines) === 1 ? ' is taken out.' : ' are taken out.');
            $panel['parts'] = count($check->parts) > 1 ? self::parts($check) : [];
        }

        $keepEvery = SubtitleSyncTaskOption::keepsEveryLine($request->options);
        $choices = self::choicesOf($request, $focus);
        $kept = SpeechKeptLines::linesOf($choices) ?? [];
        $panel['keepEvery'] = $keepEvery;
        $preview = $this->previewer->preview($video, $source, $change);
        $checked = $change;
        if ($change !== null && ($keepEvery || $kept !== []) && $preview->state === SubtitlePreviewState::Ready && $preview->cues !== null) {
            $change = SpeechKeptLines::chosen($change, $preview->cues->cues, $keepEvery, $choices);
            $preview = $this->previewer->preview($video, $source, $change);
        }
        if ($preview->state !== SubtitlePreviewState::Ready || $preview->cues === null) {
            $panel['state'] = $preview->state === SubtitlePreviewState::Pending ? 'pending' : 'failed';
            $panel['reason'] = $preview->reason;
            if ($preview->state === SubtitlePreviewState::Pending) {
                $panel['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)]);
            }

            return ['panel' => [...$panel, ...self::footer($panel['state'], $change !== null, $panel['total'])], 'results' => [], 'focus' => $focus];
        }
        $panel['state'] = 'ready';
        $panel['rows'] = self::withKeeps(
            $this->rows($preview->cues->cues, $change, $preview->retiming->text ?? null, $preview->extension, $preview->isAss()),
            $checked,
            $change,
            $preview->cues->cues,
            $keepEvery,
        );
        if ($checked !== null) {
            $panel['found'] = self::found($check, $panel['rows']);
        }
        $out = array_values(array_map(static fn(array $row): int => $row['n'], array_filter($panel['rows'], static fn(array $row): bool => $row['removed'])));
        $panel['takenOut'] = $out === [] ? '' : self::linesInWords($out) . (count($out) === 1 ? ' is taken out.' : ' are taken out.');
        if ($panel['parts'] !== []) {
            $panel['parts'] = self::placed($panel['parts'], $check->parts, $panel['rows']);
        }
        $panel['source'] = ['kind' => $panel['playerKind'], 'text' => $preview->sourceText];
        $panel['after'] = $preview->retiming === null ? null : ['kind' => $panel['playerKind'], 'text' => $preview->retiming->text];
        $panel['strip'] = $this->strip($video->videoId, $check, $panel['rows']);
        $panel = [...$panel, ...self::footer('ready', $change !== null, $panel['total'])];
        if ($change !== null && $preview->retiming !== null) {
            $chips = [['text' => CountFormatter::withNoun($preview->retiming->kept(), 'cue moved', 'cues moved'), 'kind' => 'neutral']];
            $out = count($preview->retiming->takenOut) + $preview->retiming->dropped;
            if ($out > 0) {
                $chips[] = ['text' => $out . ' taken out', 'kind' => 'danger'];
            }
            $fingerprint = $preview->fingerprint === null ? null : ['size' => $preview->fingerprint->size, 'mtime' => $preview->fingerprint->mtime];
            $panel['result'] = ['chips' => $chips, 'changed' => true, 'fingerprint' => $fingerprint];
        }

        return [
            'panel' => $panel,
            'results' => $panel['result'] === null ? [] : [$focus => $panel['result']],
            'focus' => $focus,
        ];
    }

    /**
     * The line the step opens with, which counts the lines as the rows show Sync writing them, so
     * a line a person or Keep Every Line kept counts as written, and a kept line with no place in
     * the video is named as one.
     *
     * @param list<SpeechRow> $rows
     */
    public static function found(SpeechCheck $check, array $rows): string
    {
        $takenOut = count(array_filter($rows, static fn(array $row): bool => $row['removed']));
        $placed = count(array_filter($rows, static fn(array $row): bool => ($row['keep'] ?? '') === 'placed'));

        return SpeechCheckWords::found($check, $takenOut, $placed);
    }

    /**
     * The Keep and Remove choices the request holds for a subtitle.
     *
     * @return array<string, 'keep'|'remove'>
     */
    private static function choicesOf(SubtitleApplyRequest $request, string $key): array
    {
        foreach ($request->selections as $selection) {
            if ($selection->key === $key) {
                return $selection->lineOverrides;
            }
        }

        return [];
    }

    /**
     * The rows with what a person can do about a line the check takes out. A line of a scene the
     * video lacks, which has no place between the lines around it, is `placed` while it is kept,
     * so its row is marked and offers Take Out. Any other kept line is `every` while Keep Every
     * Line keeps it, with no choice of its own, and `kept` when a person kept it, which offers
     * Take Out. A line the check would end before the video starts is one it takes out too, and
     * it is kept at the start of the video. A line still taken out is `can_keep`, `can_hold` when
     * the check would end it before the video starts, or `can_place` when it has no place, and
     * offers Keep.
     *
     * @param list<SpeechRow> $rows
     * @param list<Cue> $cues
     * @return list<SpeechRow>
     */
    private static function withKeeps(array $rows, ?SubtitleSyncChange $checked, ?SubtitleSyncChange $written, array $cues, bool $keepEvery): array
    {
        if ($checked === null) {
            return $rows;
        }
        $spans = SpeechKeptLines::spans($cues);
        $out = array_flip($checked->takenOutOf($spans));
        foreach ($rows as $i => $row) {
            $line = $row['n'];
            $rows[$i]['keep'] = match (true) {
                !isset($out[$line]) => '',
                $written?->isPlaced($line) === true && !$row['removed'] => 'placed',
                !$row['removed'] => $keepEvery ? 'every' : 'kept',
                $checked->partOf($line) !== null => 'can_hold',
                $checked->keeping([$line], $spans)->isPlaced($line) => 'can_place',
                default => 'can_keep',
            };
        }

        return $rows;
    }

    /**
     * Whether Sync has nothing to do, and the footer's note when it has not. Sync waits for the
     * check of the subtitle shown to have an answer, because a person judges the answer before
     * anything is written. One subtitle whose answer changes nothing leaves Sync with nothing to
     * do, and with several Sync still runs for the others, whose task skips each one its own
     * check refuses.
     *
     * @param string $state The panel's state: empty, waiting, pending, failed, or ready.
     * @return array{noChange: bool, idleNote: string}
     */
    public static function footer(string $state, bool $hasChange, int $total): array
    {
        return match (true) {
            $state === 'waiting' => ['noChange' => true, 'idleNote' => 'Sync waits for the check against the audio.'],
            $state === 'pending' => ['noChange' => true, 'idleNote' => 'Sync waits for the subtitle to be read.'],
            $state !== 'ready' => ['noChange' => true, 'idleNote' => 'Nothing changes.'],
            default => ['noChange' => !$hasChange && $total === 1, 'idleNote' => 'Nothing changes.'],
        };
    }

    /**
     * The Speeds to Try menu of the step, as the task option offers it.
     *
     * @return list<array{value: string, label: string}>
     */
    private static function speedOptions(): array
    {
        foreach (SubtitleSyncTaskOption::FIELDS as $field) {
            if ($field['key'] === SubtitleSyncTaskOption::SPEEDS) {
                return array_map(static fn(array $option): array => ['value' => Cast::toString($option['value']), 'label' => Cast::toString($option['label'])], $field['options'] ?? []);
            }
        }

        return [];
    }

    /** The subject of a check of this subtitle, or null for one whose cues cannot be read. */
    private static function subjectOf(SubtitleSource $source, VideoSubtitles $video): ?SpeechCheckSubject
    {
        $stamp = SubtitleComparisonRequest::stamp($video->fingerprint->size, $video->fingerprint->mtime);
        if ($source->isExternal()) {
            if (!CueListLoader::canRead(pathinfo($source->path, PATHINFO_EXTENSION))) {
                return null;
            }

            return new SpeechCheckSubject($video->videoId, $stamp, $source->languageCode, $source->path, SubtitleComparisonService::fileStamp($source->path));
        }
        if ($source->format !== SubtitleFormat::Srt) {
            return null;
        }

        return new SpeechCheckSubject($video->videoId, $stamp, $source->languageCode, null, '', $source->streamOrder ?? -1, $source->uniqueId);
    }

    /**
     * The video's audio tracks by their place among its audio tracks, each named by its language
     * and layout, such as "English, 5.1".
     *
     * @return list<array{index: int, language: string, label: string}>
     */
    private function audioTracks(int $videoId): array
    {
        $rows = $this->mediaInfo->findAudioTrackRowsByMediaFileId($videoId);
        usort($rows, static fn(array $a, array $b): int => [Cast::toInt($a['stream_kind_order'] ?? 0), Cast::toInt($a['id'] ?? 0)] <=> [Cast::toInt($b['stream_kind_order'] ?? 0), Cast::toInt($b['id'] ?? 0)]);
        $tracks = [];
        foreach ($rows as $index => $row) {
            $code = Cast::toString($row['language'] ?? '');
            $language = $code === '' ? 'No language' : $this->languageUtils->displayName($code);
            $channels = Cast::toInt($row['channels'] ?? 0);
            $layout = match (true) {
                $channels === 1 => 'mono',
                $channels === 2 => 'stereo',
                $channels > 2 => ($channels - 1) . '.1',
                default => '',
            };
            $title = trim(Cast::toString($row['title'] ?? ''));
            $tracks[] = [
                'index' => $index,
                'language' => $code,
                'label' => implode(', ', array_filter([$language, $layout, $title], static fn(string $part): bool => $part !== '')),
            ];
        }

        return $tracks;
    }

    /**
     * The audio track a refusal offers to try instead: one in the subtitle's own language that
     * the check did not listen to, or for a video with only dubs the first track, or null.
     *
     * @param list<array{index: int, language: string, label: string}> $tracks
     * @return array{value: string, label: string}|null
     */
    private static function otherTrack(array $tracks, SpeechCheck $check, string $subtitleLanguage, LanguageUtils $languages): ?array
    {
        $own = $languages->normalizeToIso2($subtitleLanguage) ?? strtolower($subtitleLanguage);
        $dubOnly = $check->kind() === SpeechCheckKind::OnlyDub || $check->profileRefusal === SpeechProfileRefusal::OnlyDubs;
        foreach ($tracks as $track) {
            if ($track['index'] === $check->audioStream) {
                continue;
            }
            $same = $own !== '' && ($languages->normalizeToIso2($track['language']) ?? strtolower($track['language'])) === $own;
            if ($same || ($dubOnly && $track === $tracks[0])) {
                $name = $track['language'] === '' ? 'Audio Track ' . ($track['index'] + 1) : $languages->displayName($track['language']) . ' Audio Track';

                return ['value' => (string) ($track['index'] + 1), 'label' => 'Use the ' . $name];
            }
        }

        return null;
    }

    /**
     * How much of the video the cues spread over, before the sync. Cues that run past the end of a
     * shorter cut of the video spread over the whole video, because a share above 100% means nothing
     * to a person.
     */
    private static function spread(float $coverage): string
    {
        if ($coverage <= 0.0) {
            return '';
        }

        return $coverage >= 0.995 ? ', over the whole video' : ', over ' . SpeechCheckWords::percent($coverage) . ' of the video';
    }

    /**
     * The figures behind what the check found, for the short list under its sentence. A check
     * that stopped before it lined the cues up, such as one with too few spoken lines, measured
     * no coverage and no clearness, so neither is shown.
     *
     * @return list<SpeechFact>
     */
    public static function facts(SpeechCheck $check): array
    {
        $facts = [];
        if ($check->audioLanguage !== '' || $check->audioLayout !== '') {
            $facts[] = ['label' => 'Audio', 'value' => implode(', ', array_filter([$check->audioLanguage, $check->audioLayout, $check->audioChannel === '' ? '' : $check->audioChannel . ' channel'], static fn(string $part): bool => $part !== ''))];
        }
        if ($check->profileRefusal !== null) {
            return $facts;
        }
        $facts[] = ['label' => 'Spoken Lines', 'value' => CountFormatter::format($check->spokenLines) . ' of ' . CountFormatter::format($check->lineCount)
            . self::spread($check->coverage)];
        if ($check->ratio > 0.0) {
            $facts[] = ['label' => 'How Sure', 'value' => SpeechCertainty::of($check)->label(), 'tooltip' => SpeechCheckWords::certaintyReason($check)];
        }

        return $facts;
    }

    /**
     * Each part of a change in parts: its lines, where it sits in the video, how far it moves, its
     * speed, how sure the check is of its place and why, and where its Check button starts the video.
     *
     * @return list<SpeechPart>
     */
    public static function parts(SpeechCheck $check): array
    {
        $parts = [];
        foreach ($check->parts as $i => $part) {
            $first = $part->firstLine();
            $last = $part->lastLine() ?? $check->lineCount;
            $parts[] = [
                'number' => $i + 1,
                'lines' => $first === $last ? (string) $first : $first . ' to ' . $last,
                'at' => '',
                'moves' => abs($part->offsetMs) < SpeechCheck::IN_SYNC_MS ? 'Not moved' : DurationFormatter::offsetWords(abs($part->offsetMs)) . ($part->offsetMs < 0 ? ' earlier' : ' later'),
                'speed' => SpeechCheck::speedOf($part->factor)?->label() ?? (abs($part->factor - 1.0) < 0.00002 ? 'No Change' : 'Stretched'),
                'sure' => isset($check->partRatios[$i]) ? SpeechCertainty::ofRatio($check->partRatios[$i])->label() : '',
                'sureReason' => isset($check->partRatios[$i]) ? SpeechCheckWords::partCertaintyReason($check->partRatios[$i]) : '',
                'seekMs' => 0,
            ];
        }

        return $parts;
    }

    /**
     * The parts with where each sits in the video after the sync and where its Check button
     * starts the video, from the rows of its first and last line.
     *
     * @param list<SpeechPart> $parts
     * @param list<SubtitleSyncPart> $changeParts
     * @param list<SpeechRow> $rows
     * @return list<SpeechPart>
     */
    private static function placed(array $parts, array $changeParts, array $rows): array
    {
        foreach ($parts as $i => $part) {
            $changePart = $changeParts[$i] ?? null;
            if ($changePart === null) {
                continue;
            }
            $kept = array_values(array_filter($rows, static fn(array $row): bool => !$row['removed'] && $changePart->covers($row['n'])));
            $first = $kept[0] ?? null;
            $last = $kept === [] ? null : $kept[count($kept) - 1];
            if ($first === null || $last === null || $first['newStartMs'] === null) {
                continue;
            }
            $parts[$i]['at'] = $first['newStart'] . ' to ' . $last['newEnd'];
            $parts[$i]['seekMs'] = max(0, $first['newStartMs'] - self::CHECK_LEAD_MS);
        }

        return $parts;
    }

    /**
     * The cue rows with the times the retimer writes, read back from its text in file order, so a
     * cue that ends shorter at a join shows the end the file gets. A cue the change takes out, or
     * one moved before the start of the video, is removed, and the first and last cue of each part
     * of a change in parts are marked as at a join.
     *
     * @param list<Cue> $cues
     * @return list<SpeechRow>
     */
    private function rows(array $cues, ?SubtitleSyncChange $change, ?string $retimed, string $extension, bool $hundredths): array
    {
        /** @var list<array{int, int}> $written */
        $written = [];
        if ($change !== null && $retimed !== null) {
            $loaded = $this->cueLoader->fromText($retimed, $extension)->log($this->resultHandler, __METHOD__);
            if ($loaded->isSuccess()) {
                $written = array_map(static fn(Cue $cue): array => [$cue->startMs, $cue->endMs], $loaded->getValue()->cues);
            }
        }
        $joins = [];
        if ($change !== null && count($change->parts) > 1) {
            foreach ($change->parts as $i => $part) {
                if ($i > 0) {
                    $joins[$part->firstLine()] = true;
                }
                $last = $part->lastLine();
                if ($last !== null && $i < count($change->parts) - 1) {
                    $joins[$last] = true;
                }
            }
        }
        $rows = [];
        $newTimes = self::newTimes($cues, $change, $written, $hundredths);
        foreach (array_values($cues) as $at => $cue) {
            $line = $at + 1;
            $times = $newTimes[$line] ?? null;
            $removed = $times === null;
            $classes = array_keys(array_filter(['is-italic' => $cue->italic, 'is-sound' => $cue->soundDescription, 'is-lyrics' => $cue->lyrics]));
            $rows[] = [
                'n' => $line,
                'startMs' => $cue->startMs,
                'endMs' => $cue->endMs,
                'start' => SubtitlePreviewPresenter::cueTime($cue->startMs),
                'end' => SubtitlePreviewPresenter::cueTime($cue->endMs),
                'newStartMs' => $times[0] ?? null,
                'newEndMs' => $times[1] ?? null,
                'newStart' => $times === null ? '' : SubtitlePreviewPresenter::cueTime($times[0]),
                'newEnd' => $times === null ? '' : SubtitlePreviewPresenter::cueTime($times[1]),
                'removed' => $removed,
                'join' => isset($joins[$line]),
                'lines' => $cue->text === '' ? [] : explode("\n", $cue->text),
                'class' => implode(' ', $classes),
            ];
        }

        return $rows;
    }

    /**
     * The new start and end of each cue, by its line number, with null for a cue the change takes
     * out. A kept cue shows the times the written file gives it, so a line the retimer ends at a
     * join shows that shorter end. The retimer writes the cues in the order they start when parts
     * cross, so each kept line takes the written cue that starts where the change puts it, and the
     * written cues are taken in turn only when their starts do not match the change's.
     *
     * @param list<Cue> $cues
     * @param list<array{int, int}> $written The written file's cues, in the order it lists them.
     * @return array<int, array{int, int}|null>
     */
    public static function newTimes(array $cues, ?SubtitleSyncChange $change, array $written, bool $hundredths): array
    {
        $times = [];
        foreach (array_values($cues) as $at => $cue) {
            $times[$at + 1] = $change === null ? [$cue->startMs, $cue->endMs] : $change->cueTimes($cue->startMs, $cue->endMs, $at + 1, $hundredths);
        }
        if ($change === null || $written === []) {
            return $times;
        }
        $startingAt = [];
        foreach ($written as $at => [$start]) {
            $startingAt[$start][] = $at;
        }
        $matched = [];
        foreach ($times as $line => $cue) {
            if ($cue === null) {
                continue;
            }
            $at = isset($startingAt[$cue[0]]) ? array_shift($startingAt[$cue[0]]) : null;
            if ($at === null) {
                $matched = null;
                break;
            }
            $matched[$line] = $written[$at];
        }
        if ($matched !== null) {
            return array_replace($times, $matched);
        }
        $next = 0;
        foreach ($times as $line => $cue) {
            if ($cue !== null && isset($written[$next])) {
                $times[$line] = $written[$next];
                $next++;
            }
        }

        return $times;
    }

    /**
     * The three lanes of the speech strip over the length of the video: where the kept profile is
     * loud enough to hold speech, where the cues are now, and where they are after the sync, with
     * the time of each join.
     *
     * @param list<SpeechRow> $rows
     * @return SpeechStrip|null
     */
    private function strip(int $videoId, SpeechCheck $check, array $rows): ?array
    {
        $length = max($check->videoMs, $check->lastLineMs);
        if ($length <= 0) {
            return null;
        }
        $profile = $this->profiles->profile($videoId)->log($this->resultHandler, __METHOD__);
        $speech = self::speechLane($profile->isSuccess() ? $profile->getValue() : null, $check, $length);
        $now = [];
        $after = [];
        foreach ($rows as $row) {
            $now[] = [$row['startMs'], $row['endMs']];
            if (!$row['removed'] && $row['newStartMs'] !== null && $row['newEndMs'] !== null) {
                $after[] = [$row['newStartMs'], $row['newEndMs']];
            }
        }
        $joins = [];
        foreach (array_slice($check->parts, 1) as $part) {
            $first = $rows[$part->firstLine() - 1] ?? null;
            if ($first !== null && $first['newStartMs'] !== null) {
                $joins[] = $first['newStartMs'];
            }
        }

        return ['lengthMs' => $length, 'speech' => $speech, 'now' => self::merged($now, $length), 'after' => self::merged($after, $length), 'joins' => $joins];
    }

    /**
     * The stretches of speech the strip's Speech row draws, from the speech profile Tabularr keeps
     * for the video, or null when the strip leaves the row out. Tabularr keeps one profile a video,
     * of the audio track the last read listened to, so the row is left out when that is another
     * track than the one this check listened to, because the speech of a dub beside this check's
     * lines would show them off where they are not, and when no profile is kept, because an empty
     * row would say that nobody speaks.
     *
     * @return list<array{int, int}>|null
     */
    public static function speechLane(?SpeechProfile $profile, SpeechCheck $check, int $lengthMs): ?array
    {
        if ($profile === null || $check->audioStream !== null && $profile->track->index !== $check->audioStream) {
            return null;
        }

        return self::loudRuns($profile->bytes, $lengthMs);
    }

    /**
     * The stretches of the strip where the profile is louder than its median, merged into runs.
     *
     * @return list<array{int, int}>
     */
    private static function loudRuns(string $bytes, int $lengthMs): array
    {
        $units = strlen($bytes);
        if ($units === 0) {
            return [];
        }
        $bucketMs = max(10, intdiv($lengthMs, self::STRIP_BUCKETS));
        $levels = [];
        for ($from = 0; $from < $lengthMs; $from += $bucketMs) {
            $a = intdiv($from, 10);
            $b = min($units, intdiv($from + $bucketMs, 10));
            $sum = 0;
            for ($i = $a; $i < $b; $i++) {
                $sum += ord($bytes[$i]);
            }
            $levels[] = $b > $a ? $sum / ($b - $a) : 0.0;
        }
        $sorted = $levels;
        sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)] ?? 0.0;
        $runs = [];
        foreach ($levels as $i => $level) {
            if ($level > $median) {
                $runs[] = [$i * $bucketMs, ($i + 1) * $bucketMs];
            }
        }

        return self::merged($runs, $lengthMs);
    }

    /**
     * Spans joined where they touch or overlap at the strip's scale, so the lane draws a few
     * hundred rectangles at most.
     *
     * @param list<array{int, int}> $spans
     * @return list<array{int, int}>
     */
    private static function merged(array $spans, int $lengthMs): array
    {
        usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $gap = intdiv($lengthMs, self::STRIP_BUCKETS);
        /** @var list<int> $starts */
        $starts = [];
        /** @var list<int> $ends */
        $ends = [];
        foreach ($spans as $span) {
            [$start, $end] = $span;
            $lastAt = count($ends) - 1;
            if ($lastAt >= 0 && $start <= $ends[$lastAt] + $gap) {
                $ends[$lastAt] = max($ends[$lastAt], $end);
            } else {
                $starts[] = $start;
                $ends[] = $end;
            }
        }

        return array_map(static fn(int $start, int $end): array => [$start, $end], $starts, $ends);
    }

    /**
     * Line numbers as runs in words, such as "Lines 12, 13, and 40 to 52".
     *
     * @param list<int> $lines
     */
    private static function linesInWords(array $lines): string
    {
        sort($lines);
        $firsts = [];
        $lasts = [];
        foreach ($lines as $line) {
            $lastAt = count($lasts) - 1;
            if ($lastAt >= 0 && $lasts[$lastAt] === $line - 1) {
                $lasts[$lastAt] = $line;
            } else {
                $firsts[] = $line;
                $lasts[] = $line;
            }
        }
        $words = array_map(static fn(int $first, int $last): string => $first === $last ? (string) $first : ($last === $first + 1 ? $first . ', ' . $last : $first . ' to ' . $last), $firsts, $lasts);
        $last = array_pop($words);
        $list = $words === [] ? (string) $last : implode(', ', $words) . (count($words) > 1 ? ',' : '') . ' and ' . $last;

        return CountFormatter::noun(count($lines), 'Line ', 'Lines ') . $list;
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
