<?php

declare(strict_types=1);

namespace App\Tasks\AudioTracks;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\AudioCodecFamily;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\AddedAudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsAudioFfmpegCannotDecode;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\ChosenItemsEntry;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLabel;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;

/**
 * Adds an audio track encoded from a video's main audio track beside it, for a player or a
 * sound system that cannot play the main track's format, as Add Stereo AAC Track and Add AC3
 * Track from DTS or TrueHD do. Every stream of the file is copied as it is and the new track
 * comes after the file's own audio tracks, in the file's own container.
 *
 * The main audio track is the one the file marks as Default, or the first, among the tracks
 * that are neither a commentary nor an audio description. A file whose main track is already
 * what the task adds, or that already has such a track in the main track's language, keeps its
 * tracks. With Add for Every Language on, the main track of each language gets one.
 *
 * The new file can wait in Staged Files, where Choose New Tracks runs the task again with the new
 * tracks a person keeps, each named by its source's stream order as a {@see ChosenItemsEntry}
 * `stream:N` ID. Under Wait When Unsure
 * the output waits when no track is marked Default and the file has more than one track the task
 * could have taken as the main one, because the first is then only a guess.
 */
abstract class AbstractAddAudioTrackTask extends AbstractBatchProcessor
{
    use SkipsAudioFfmpegCannotDecode;

    /** No track of a file it does not add to is taken as the main one by a run. */
    public const bool DEFAULT_EVERY_LANGUAGE = false;

    /** A player keeps playing the file's own main track unless a person makes the new one the Default. */
    public const bool DEFAULT_MAKE_DEFAULT = false;

    /** Every new track is written in its source's language and no title of its own. */
    public const string DEFAULT_TRACK_TITLE = '';

    /** The longest a new track may run short of or past its source and still count as whole, in seconds. */
    private const float DURATION_TOLERANCE_SECONDS = 1.0;

    /** The fastest sample rate a new track is written at, which every player and sound system takes. */
    private const int MAX_SAMPLE_RATE = 48000;

    #[SkipReason(when: 'The video is not an MKV, an MP4, an M4V, or a MOV, which are the containers Tabularr can add an audio track to.', blocked: true)]
    private const string OTHER_CONTAINER = 'Audio tracks are added to MKV, MP4, M4V, and MOV files only. Convert this video to MKV first';

    #[SkipReason(when: 'The file has no audio track.')]
    private const string NO_AUDIO = 'The file has no audio track';

    #[SkipReason(when: 'Every audio track of the file is a commentary or an audio description, so it has no main audio track.')]
    private const string NO_MAIN_TRACK = 'Every audio track is a commentary or an audio description';

    #[SkipReason(when: 'The main audio track is already in the format the task adds.')]
    private const string MAIN_ALREADY = 'The main audio track is already {added}';

    #[SkipReason(when: 'Another audio track of the file is already in the format the task adds, in the language of the main track.')]
    private const string ALREADY_HAS = 'The file already has {added} in {language}';

    #[SkipReason(when: 'The main audio track is in a format the task does not make its track from, such as AAC for *Add AC3 Track from DTS or TrueHD*.')]
    private const string MAIN_NOT_A_SOURCE = 'The main audio track is {format}, which this task does not add a track for';

    #[SkipReason(when: 'A person ran the task again from Choose New Tracks on its staged output, and none of the tracks they checked is one the task can make its track from now.')]
    private const string NO_CHOSEN_SOURCE = 'None of the new tracks you kept can be made from this file now';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediaInfo,
        private readonly TrackSnapshotService $snapshots,
        protected readonly FfmpegProcessor $ffmpeg,
        private readonly TrackRoleDetector $roles,
        private readonly TrackLanguageNormalizer $languages,
        protected readonly LanguageUtils $languageUtils,
        protected readonly TaskRunOptions $taskRunOptions,
        private readonly TaskPlanRegistry $plans,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** Whether the task makes its track from `$track`, such as a DTS or a TrueHD track. */
    abstract protected function isSource(TrackSnapshot $track): bool;

    /** Whether `$track` already is what the task adds, such as a stereo AAC track. */
    abstract protected function isAdded(TrackSnapshot $track): bool;

    /** The track to add, made from `$source`, the audio track at `$audioIndex` among the file's audio tracks. */
    abstract protected function addedFrom(TrackSnapshot $source, int $audioIndex): AddedAudioTrack;

    /** The MediaInfo format of the new track, such as AAC or AC-3, which the check of the output reads. */
    abstract protected function addedFormat(): string;

    /** What the task adds, with its article, such as "a stereo AAC track". */
    abstract protected function addedWithArticle(): string;

    /** One of what the task adds and several, such as "stereo AAC track" and "stereo AAC tracks". */
    abstract protected function addedNoun(): string;

    abstract protected function addedNouns(): string;

    /** The ID Choose Source Tracks names a track by, its stream order. */
    public static function itemId(TrackSnapshot $track): string
    {
        return 'stream:' . $track->streamOrder;
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $undecodable = self::undecodableAudioSkip($taskRunFile);
        if ($undecodable !== null) {
            return $undecodable;
        }
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(static::class));
        $read = $this->mediaInfo->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($read);
        }
        $record = $read->getValue();
        $built = $this->snapshots->fromMediaInfo($record, $taskRunFile->getMediaFileId() ?? 0, $taskRunFile->getRealPath(), strtolower($taskRunFile->getExtension()))
            ->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the tracks')->withCause($built);
        }
        $audio = array_values(array_filter($built->getValue()->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio));
        usort($audio, static fn(TrackSnapshot $a, TrackSnapshot $b): int => $a->streamOrder <=> $b->streamOrder);
        if ($audio === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_AUDIO));
        }
        $spoken = array_values(array_filter($audio, fn(TrackSnapshot $track): bool => !$this->roles->isCommentary($track) && !$this->roles->isDescriptive($track)));
        if ($spoken === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_MAIN_TRACK));
        }

        $choice = $this->choose($taskRunFile, $spoken);
        if ($choice['sources'] === []) {
            return ItemResult::unchanged($choice['skip'] ?? TaskSkip::of(self::NO_MAIN_TRACK));
        }
        if (!VideoContainers::has(VideoContainers::REWRITE_TRACKS, $taskRunFile->getExtension())) {
            return ItemResult::skipped(TaskSkip::of(self::OTHER_CONTAINER));
        }

        $added = [];
        foreach ($choice['sources'] as $source) {
            $added[] = $this->addedFrom($source, (int) array_search($source, $audio, true));
        }
        $adjustment = $this->adjustment($spoken, $choice['sources']);
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report($this->addedReport($choice['sources'], $added, true, $choice['unsure'])->withAdjustment($adjustment))->build());
        }

        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->ffmpeg->setIsDryRun(false);
        $this->ffmpeg->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpeg->setFinalize(false);
        $this->ffmpeg->setPreserveContainer(true);
        $this->ffmpeg->setForcedOutputContainer(null);
        $written = $this->ffmpeg->addAudioTracks($taskRunFile, count($audio), $added)->log($this->resultHandler, __METHOD__);
        if ($written->isFailureOrNoOp()) {
            return Result::commandFailure('Could not add the audio tracks')->withCause($written);
        }
        $checked = $this->checkOutput($this->ffmpeg->getTempFile(), $record, $audio, $choice['sources'], $added);
        if ($checked->isFailure()) {
            $this->ffmpeg->cleanup();

            return $checked;
        }

        $review = $this->holdWhenUnsure($taskRunFile, $choice['unsure'], 'the new file waits');
        $installed = $this->ffmpeg->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not install the file with its new audio tracks')->withCause($installed);
        }
        $report = $this->addedReport($choice['sources'], $added, false, $choice['unsure'], $review)->withAdjustment($adjustment);
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build();

        return Result::successWithObject($review === null ? $outcome : $outcome->needingALook($review));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->ffmpeg->cleanup();
    }

    /**
     * The tracks to make new ones from, the reason the file keeps its tracks when there are none,
     * and what makes the task unsure of its choice, or null.
     *
     * @param list<TrackSnapshot> $spoken
     * @return array{sources: list<TrackSnapshot>, skip: ?TaskSkip, unsure: ?string}
     */
    private function choose(TaskRunFile $taskRunFile, array $spoken): array
    {
        $chosen = $this->plans->entryForPath($taskRunFile->getRealPath());
        if ($chosen instanceof ChosenItemsEntry) {
            $sources = array_values(array_filter($spoken, fn(TrackSnapshot $track): bool => $chosen->keeps(self::itemId($track)) && $this->isSource($track)));

            return ['sources' => $sources, 'skip' => $sources === [] ? TaskSkip::of(self::NO_CHOSEN_SOURCE) : null, 'unsure' => null];
        }

        $groups = $this->everyLanguage() ? $this->byLanguage($spoken) : [$spoken];
        $sources = [];
        $skip = null;
        $unsure = [];
        foreach ($groups as $group) {
            $main = self::mainOf($group);
            $answer = $this->answerFor($main, $this->everyLanguage() ? $group : $spoken);
            if ($answer !== null) {
                $skip ??= $answer;
                continue;
            }
            $sources[] = $main;
            $candidates = array_filter($group, fn(TrackSnapshot $track): bool => $this->isSource($track) && !$this->isAdded($track));
            if (!self::hasDefault($group) && count($candidates) > 1) {
                $unsure[] = NameMark::fromStars('no audio track is marked *Default*, so Tabularr took the first of ') . count($candidates) . ' audio tracks it could use, '
                    . TrackLabel::line($this->languageUtils, $main) . ', as the main one';
            }
        }

        return ['sources' => $sources, 'skip' => $skip, 'unsure' => $unsure === [] ? null : implode('; ', $unsure)];
    }

    /**
     * Why `$main` gets no new track, or null when it gets one. `$among` holds the tracks whose
     * language is compared with the main track's.
     *
     * @param list<TrackSnapshot> $among
     */
    private function answerFor(TrackSnapshot $main, array $among): ?TaskSkip
    {
        if ($this->isAdded($main)) {
            return TaskSkip::of(self::MAIN_ALREADY, added: $this->addedWithArticle());
        }
        foreach ($among as $track) {
            if ($track !== $main && $this->isAdded($track) && $this->sameLanguage($track, $main)) {
                return TaskSkip::of(self::ALREADY_HAS, added: $this->addedWithArticle(), language: TrackLabel::language($this->languageUtils, $main->languageTag()));
            }
        }
        if (!$this->isSource($main)) {
            return TaskSkip::of(self::MAIN_NOT_A_SOURCE, format: $main->format === '' ? 'in an unknown format' : $this->formatName($main));
        }

        return null;
    }

    /**
     * The track's format as the media table names it while the setting that turns those names on is
     * on, MP3 for MediaInfo's "MPEG Audio" of Layer 3, and MediaInfo's own format while it is off.
     * A skip's sentence is stored once for every file it names, so it is named when the run writes it.
     */
    private function formatName(TrackSnapshot $track): string
    {
        if (!$this->config->settingBool('ui.mediainfo_friendly_labels')) {
            return $track->format;
        }
        $format = TrackLabel::format($track);

        return MediaInfoDisplayLabels::label($format['kind'], $format['format'], $format['profile'] === '' ? null : $format['profile']) ?? $track->format;
    }

    /** Whether two tracks share a language, which an undetermined track does with every track. */
    private function sameLanguage(TrackSnapshot $a, TrackSnapshot $b): bool
    {
        $first = $this->languages->normalize($a->language);
        $second = $this->languages->normalize($b->language);
        if ($first === null || $second === null || $first === 'und' || $second === 'und') {
            return true;
        }

        return $this->languages->isOriginal($first, $second);
    }

    /**
     * The spoken tracks by language, in the order each language first comes in the file.
     *
     * @param list<TrackSnapshot> $spoken
     * @return list<list<TrackSnapshot>>
     */
    private function byLanguage(array $spoken): array
    {
        $groups = [];
        foreach ($spoken as $track) {
            $code = $this->languages->normalize($track->language);
            $groups[$code === null ? 'und' : $this->languages->wholeLanguageOf($code)][] = $track;
        }

        return array_values($groups);
    }

    /** @param list<TrackSnapshot> $tracks */
    private static function mainOf(array $tracks): TrackSnapshot
    {
        foreach ($tracks as $track) {
            if ($track->flag('default') === TrackFlagState::KnownTrue) {
                return $track;
            }
        }

        return $tracks[0];
    }

    /** @param list<TrackSnapshot> $tracks */
    private static function hasDefault(array $tracks): bool
    {
        return array_any($tracks, static fn(TrackSnapshot $track): bool => $track->flag('default') === TrackFlagState::KnownTrue);
    }

    /**
     * Checks the written file before it takes the original's place: every track of the original
     * is still there, each new track is in the format and the channels asked for, and each runs
     * as long as its source, within a second.
     *
     * @param list<TrackSnapshot> $audio
     * @param list<TrackSnapshot> $sources
     * @param list<AddedAudioTrack> $added
     * @return Result<null>
     */
    private function checkOutput(string $output, MediaInfoRecord $record, array $audio, array $sources, array $added): Result
    {
        $read = $this->mediaInfo->getMediaInfoForPathInMemory($output)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the new file')->withCause($read);
        }
        $written = $read->getValue();
        $writtenAudio = $written->audioTracks;
        usort($writtenAudio, static fn(MediaInfoAudio $a, MediaInfoAudio $b): int => ($a->streamOrder ?? 0) <=> ($b->streamOrder ?? 0));
        if (count($writtenAudio) !== count($audio) + count($added)
            || count($written->videoTracks) !== count($record->videoTracks)
            || count($written->textTracks) !== count($record->textTracks)) {
            return Result::commandFailure(sprintf(
                "The new file does not hold every track\nThe original has %d video, %d audio, and %d subtitle tracks, and the new file %d, %d, and %d, where it should have %d audio tracks.",
                count($record->videoTracks),
                count($audio),
                count($record->textTracks),
                count($written->videoTracks),
                count($writtenAudio),
                count($written->textTracks),
                count($audio) + count($added),
            ));
        }
        $sourceDurations = [];
        foreach ($record->audioTracks as $track) {
            $sourceDurations[$track->streamOrder ?? -1] = $track->duration;
        }
        foreach ($added as $offset => $track) {
            $new = $writtenAudio[count($audio) + $offset];
            if (strcasecmp((string) $new->format, $this->addedFormat()) !== 0 || $new->channels !== $track->channels) {
                return Result::commandFailure(sprintf(
                    "The new audio track is not what was asked for\nIt is %s with %s channels, where %s with %d channels was asked for.",
                    $new->format ?? 'an unknown format',
                    $new->channels ?? 'no',
                    $this->addedFormat(),
                    $track->channels,
                ));
            }
            $expected = $sourceDurations[$sources[$offset]->streamOrder] ?? null;
            if ($expected !== null && $expected > 0 && $new->duration !== null && abs($new->duration - $expected) > self::DURATION_TOLERANCE_SECONDS) {
                return Result::commandFailure(sprintf(
                    "The new audio track does not run as long as its source\nIt runs %.1f seconds, and its source %.1f seconds.",
                    $new->duration,
                    $expected,
                ));
            }
        }

        return Result::success();
    }

    /**
     * The sample rate a track made from `$source` is written at: its own when a player takes it,
     * and 48 kHz for a faster one, such as a 96 kHz TrueHD track, which an AC3 track cannot hold.
     */
    protected static function sampleRateFor(TrackSnapshot $source): int
    {
        return ($source->samplingRate ?? 0) > self::MAX_SAMPLE_RATE ? self::MAX_SAMPLE_RATE : 0;
    }

    /**
     * The language tag a track made from `$source` takes: the source's language as the three
     * letters both an MKV and an MP4 hold, or an empty string for a source with none, which
     * leaves the new track undetermined too.
     */
    protected function languageFor(TrackSnapshot $source): string
    {
        $code = $this->languages->normalize($source->language);
        if ($code === null || $code === 'und') {
            return '';
        }

        return $this->languageUtils->iso639Code($code) ?? (preg_match('/^[a-z]{3}$/', $code) === 1 ? $code : '');
    }

    /** The codec family of a track, such as `dca` for DTS or `aac`, as {@see AudioCodecFamily} reads it. */
    protected static function familyOf(TrackSnapshot $track): ?string
    {
        return AudioCodecFamily::resolve($track->format, $track->formatCommercial, null, $track->formatProfile);
    }

    /** The title every new track takes, which is blank unless a person gives one. */
    protected function trackTitle(): string
    {
        return trim(Cast::toString($this->taskRunOptions->get('track_title', self::DEFAULT_TRACK_TITLE), self::DEFAULT_TRACK_TITLE));
    }

    protected function makesDefault(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('make_default', self::DEFAULT_MAKE_DEFAULT), self::DEFAULT_MAKE_DEFAULT);
    }

    private function everyLanguage(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('every_language', self::DEFAULT_EVERY_LANGUAGE), self::DEFAULT_EVERY_LANGUAGE);
    }

    /**
     * What Choose New Tracks opens on: one new track for every spoken track the task could make
     * one from, named by its source, with the ones this run added checked.
     *
     * @param list<TrackSnapshot> $spoken
     * @param list<TrackSnapshot> $sources
     * @return array<string, mixed>
     */
    private function adjustment(array $spoken, array $sources): array
    {
        $items = [];
        $named = [];
        foreach ($spoken as $track) {
            if (!$this->isSource($track) || $this->isAdded($track)) {
                continue;
            }
            $used = in_array($track, $sources, true);
            $named[] = $track;
            $items[] = [
                'id' => self::itemId($track),
                'label' => ucfirst($this->addedNoun()) . ' from ' . TrackLabel::line($this->languageUtils, $track),
                'detail' => $used ? 'Added by the run' : 'Check it to add it too',
                'kept' => $used,
            ];
        }

        return ['kind' => StagedAdjustmentKind::ChooseItems->value, 'items' => $items, ItemsAdjustment::KEEPING_NONE_IS_ORIGINAL => true, ItemsAdjustment::FORMATS => TrackLabel::formats($named)];
    }

    /**
     * A run that holds the file for a look gives its review reason as the sentence about the main
     * track, because both say the same thing and Staged Files shows a sentence that is the reason once.
     *
     * @param list<TrackSnapshot> $sources
     * @param list<AddedAudioTrack> $added
     */
    private function addedReport(array $sources, array $added, bool $dryRun, ?string $unsure, ?string $review = null): FileReport
    {
        $verb = $dryRun ? 'Would add' : 'Added';
        $items = [];
        foreach ($sources as $offset => $source) {
            $items[] = [
                'text' => TrackLabel::language($this->languageUtils, $source->languageTag()),
                'title' => sprintf('%s with %d channels at %d kbps, made from %s', $this->addedFormat(), $added[$offset]->channels, $added[$offset]->bitrateKbps, TrackLabel::line($this->languageUtils, $source)),
            ];
        }
        $report = FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($sources), $this->addedNoun(), $this->addedNouns()))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Added)->withFormats(TrackLabel::formats($sources)));

        // Each main track the sentence names is one of the sources.
        return $unsure === null ? $report : $report->withDetail(FileReportDetail::text($review ?? 'Tabularr is unsure of the main track, because ' . $unsure . '.')->withFormats(TrackLabel::formats($sources)));
    }
}
