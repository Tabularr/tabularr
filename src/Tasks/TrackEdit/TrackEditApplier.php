<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\Plans\TrackSpec;

/**
 * Routes a {@see TrackEditEntry} to the right applier and executes it. Every applied change
 * installs a new `media_files` version through
 * {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}, which the processors do in their
 * finalize(), so lineage lands on its own.
 *
 * | Container | Change set | Applier |
 * |---|---|---|
 * | mkv | props only: flags, title and language, with the order and kept set unchanged | mkvpropedit in place |
 * | mkv | order changed or tracks dropped | mkvmerge remux |
 * | mp4 | any change | ffmpeg remux |
 * | other | anything | skipped, unless {@see TrackEditConverter} converts the video with the edit |
 *
 * The mkvpropedit, mkvmerge and ffmpeg argument builders are pure and unit-tested against
 * their exact argv. apply() only wires them to the processors.
 */
final class TrackEditApplier
{
    // Modes returned by decideMode().
    public const string MODE_SKIP = 'skip';
    public const string MODE_NOCHANGE = 'nochange';
    public const string MODE_PROPS = 'props';
    public const string MODE_REMUX = 'remux';
    public const string MODE_FFMPEG = 'ffmpeg';

    // What an entry changes, as change() finds it.
    private const string STRUCTURE = 'structure';
    private const string PROPERTIES = 'properties';

    /** Reads a source's flags as {@see TrackFileSnapshot::asMkv()} does, for a video a run converts. */
    private const string AS_MKV = 'as-mkv';

    /** The flags MediaInfo reports as service kinds, and the abbreviation of each. */
    private const array SERVICE_KIND_FLAGS = ['hearing_impaired' => 'HI', 'visual_impaired' => 'VI', 'commentary' => 'C', 'original' => 'O'];

    /** The plan's flag names and the ffmpeg disposition each one writes, in ffmpeg's order. */
    private const array FFMPEG_DISPOSITIONS = [
        'default' => 'default',
        'forced' => 'forced',
        'hearing_impaired' => 'hearing_impaired',
        'visual_impaired' => 'visual_impaired',
        'commentary' => 'comment',
        'original' => 'original',
    ];

    public function __construct(
        private readonly MkvPropEditProcessor $mkvPropEditProcessor,
        private readonly MkvMergeProcessor    $mkvMergeProcessor,
        private readonly FfmpegProcessor      $ffmpegProcessor,
        private readonly LoggerInterface      $logger,
        private readonly ResultHandler        $resultHandler,
        private readonly TrackPropertyRecorder $trackPropertyRecorder,
        private readonly TrackLanguageNormalizer $languageNormalizer,
        private readonly TrackSourceMatcher $sourceMatcher,
    ) {}

    /**
     * Writes the edit, or skips a file whose container cannot hold it. The sentence of a skip of an
     * MP4 that would lose its Default track, or of a MOV that cannot hold a language or a flag, names
     * Convert Unsupported Videos to MKV, so it is logged at the info level only for a task that has
     * the option, `$offersConversion`, and at the debug level for any other, which says why it skips
     * in its own words.
     *
     * @return Result<TrackEditDisposition> the success payload says what was done
     */
    public function apply(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record, bool $dryRun, bool $offersConversion = false): Result
    {
        $container = strtolower($item->getExtension());
        if (!VideoContainers::has(VideoContainers::EDIT_TRACKS, $container)) {
            return Result::successWithObject(TrackEditDisposition::Skipped, NameMark::fromStars('*Edit Tracks* cannot write the tracks of a file in the "') . $container . '" container.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $safety = $this->validateSourceInventory($item, $entry, $record)->log($this->resultHandler, __METHOD__);
        if ($safety->isFailure()) {
            return $safety;
        }

        $refusal = Mp4TrackDefaults::refusalReason($container, TrackEditDefaultProjection::streams($entry, $record))
            ?? MovTrackLimits::refusalReason($container, TrackEditDefaultProjection::written($entry));
        if ($refusal !== null) {
            return Result::successWithObject(TrackEditDisposition::Skipped, $refusal, $offersConversion ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $mode = $this->decideMode($container, $entry, $record);

        $this->logger->debug('mode=' . $mode . ' for ' . LogText::path($item->getRealPath()), LogCategory::forClass(self::class));

        return match ($mode) {
            self::MODE_SKIP => Result::successWithObject(TrackEditDisposition::Skipped, NameMark::fromStars('*Edit Tracks* cannot write the tracks of a file in the "') . $container . '" container.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class)),
            self::MODE_NOCHANGE => Result::successWithObject(TrackEditDisposition::Completed, 'The file already conforms, so there is nothing to do.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class)),
            self::MODE_PROPS => $this->applyMkvProps($item, $entry, $record, $dryRun),
            self::MODE_REMUX => $this->applyMkvRemux($item, $entry, $record, $dryRun),
            self::MODE_FFMPEG => $this->applyFfmpeg($item, $entry, $record, $dryRun),
            default => Result::logicFailure('Unknown apply mode: ' . $mode)->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /** Deletes what a failed edit wrote. An output that was installed, or that waits in Staged Files, is under another name. */
    public function cleanup(): void
    {
        $this->mkvMergeProcessor->cleanup();
        $this->ffmpegProcessor->cleanup();
    }

    /**
     * Validate the immutable plan against the source file immediately before any processor
     * is called. Launch-time validation protects the request boundary. This second check
     * protects against a changed file, stale metadata or a forged plan reaching the worker.
     * Edit Tracks also calls it before it skips a file whose presets never settle, because a
     * file replaced after the launch is not the file those presets left.
     *
     * @return Result<null>
     */
    public function validateSourceInventory(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record): Result
    {
        if ($record->general?->isTruncated() === true) {
            return Result::invalidMetadataFailure('Source is truncated. Track edits were not applied.')->withCategory(LogCategory::forClass(self::class));
        }

        $source = $this->sourceTracks($record);
        $byId = [];
        foreach ($source as $track) {
            if (isset($byId[$track['id']])) {
                return Result::invalidMetadataFailure(TrackSourceMatcher::SHARED_POSITION)->withCategory(LogCategory::forClass(self::class));
            }
            $byId[$track['id']] = $track;
        }

        $mismatch = $this->sourceMatcher->mismatch($entry->source, array_map(static fn(array $track): TrackSourceRef => new TrackSourceRef(
            $track['id'],
            $track['uid'],
            $track['type'],
            $track['languageRaw'],
            $track['title'],
            $track['format'],
            $track['channels'],
        ), $source), $entry->tracks);
        if ($mismatch !== null) {
            return Result::invalidMetadataFailure($mismatch, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $seen = [];
        $keptByKind = [
            StreamKind::Video->value => 0,
            StreamKind::Audio->value => 0,
            StreamKind::Text->value => 0,
        ];
        foreach ($entry->tracks as $spec) {
            $id = $spec->sourceStreamOrder;
            if (isset($seen[$id])) {
                return Result::invalidArgumentFailure(sprintf(TrackSourceMatcher::REPEATED_TRACK, $id), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
            $seen[$id] = true;
            $current = $byId[$id] ?? null;
            if ($current === null) {
                return Result::invalidArgumentFailure(sprintf(TrackSourceMatcher::OTHER_TRACK, $id), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
            if ($current['type'] !== $spec->streamKind) {
                return Result::invalidArgumentFailure(sprintf(TrackSourceMatcher::OTHER_TRACK, $id), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
            if ($spec->uid !== null && $spec->uid !== '' && $current['uid'] !== '' && $spec->uid !== $current['uid']) {
                return Result::invalidArgumentFailure(sprintf(TrackSourceMatcher::OTHER_TRACK, $id), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
            $keptByKind[$spec->streamKind->value]++;
        }

        foreach ([StreamKind::Video, StreamKind::Audio] as $kind) {
            $sourceCount = count(array_filter(
                $source,
                static fn(array $track): bool => $track['type'] === $kind,
            ));
            if ($sourceCount > 0 && $keptByKind[$kind->value] < 1) {
                return Result::invalidArgumentFailure(sprintf(
                    'A file keeps at least one %s track. To keep only the %s, run Extract %s.',
                    $kind->value,
                    $kind === StreamKind::Audio ? 'video' : 'audio',
                    $kind === StreamKind::Audio ? 'Video' : 'Audio',
                ), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success();
    }

    /**
     * Choose the apply mode for a title-resolved entry. It is pure.
     */
    public function decideMode(string $container, TrackEditEntry $entry, MediaInfoRecord $record): string
    {
        if (!VideoContainers::has(VideoContainers::EDIT_TRACKS, $container)) {
            return self::MODE_SKIP;
        }
        $isMp4 = VideoContainers::has(VideoContainers::MP4_FAMILY, $container);

        return match ($this->change($entry, $this->sourceTracks($record, $container))) {
            null => self::MODE_NOCHANGE,
            self::STRUCTURE => $isMp4 ? self::MODE_FFMPEG : self::MODE_REMUX,
            default => $isMp4 ? self::MODE_FFMPEG : self::MODE_PROPS,
        };
    }

    /**
     * Whether the file has an edit that only an MKV can hold: any edit of a video in a container
     * Edit Tracks does not write, one that would leave an MP4 without a Default track of a kind, and
     * one that would leave a MOV with a language or a flag it cannot hold. A file with no edit needs
     * no MKV, whatever its container is. It is pure.
     */
    public function needsMkv(string $container, TrackEditEntry $entry, MediaInfoRecord $record): bool
    {
        if (VideoContainers::has(VideoContainers::EDIT_TRACKS, $container)) {
            return (Mp4TrackDefaults::refusedKind($container, TrackEditDefaultProjection::streams($entry, $record)) !== null
                    || MovTrackLimits::unheld($container, TrackEditDefaultProjection::written($entry)) !== null)
                && $this->decideMode(strtolower($container), $entry, $record) !== self::MODE_NOCHANGE;
        }

        return $this->change($entry, $this->sourceTracks($record, self::AS_MKV)) !== null;
    }

    /**
     * What the entry changes in the source: its structure, when a track is removed or moved, its
     * properties, when a kept track gets another title, language, or flag, or null for nothing.
     *
     * @param list<array{id:int,uid:string,type:StreamKind,format:string,channels:?int,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}> $source
     */
    private function change(TrackEditEntry $entry, array $source): ?string
    {
        $sourceIds = array_map(static fn(array $t): int => $t['id'], $source);
        $keptIds = array_map(static fn(TrackSpec $s): int => $s->sourceStreamOrder, $entry->tracks);

        // A structural change needs a remux, meaning a track was dropped or the kept order
        // differs from the source file order.
        $sourceKeptInFileOrder = array_values(array_filter($sourceIds, static fn(int $id): bool => in_array($id, $keptIds, true)));
        if (count($keptIds) !== count($sourceIds) || $keptIds !== $sourceKeptInFileOrder) {
            return self::STRUCTURE;
        }

        // The same set in the same order, so this is a props-only edit or nothing at all.
        $byId = [];
        foreach ($source as $t) {
            $byId[$t['id']] = $t;
        }
        foreach ($entry->tracks as $spec) {
            if ($this->specDiffersFromSource($spec, $byId[$spec->sourceStreamOrder] ?? null)) {
                return self::PROPERTIES;
            }
        }

        return null;
    }

    /**
     * The source tracks the entry leaves out, in file order, for the task monitor's report.
     * It is pure.
     *
     * @return list<array{type: StreamKind, language: string, title: string}>
     */
    public function droppedTracks(TrackEditEntry $entry, MediaInfoRecord $record): array
    {
        $keptIds = array_map(static fn(TrackSpec $s): int => $s->sourceStreamOrder, $entry->tracks);

        $dropped = [];
        foreach ($this->sourceTracks($record) as $track) {
            if (!in_array($track['id'], $keptIds, true)) {
                $dropped[] = ['type' => $track['type'], 'language' => $track['languageRaw'], 'title' => $track['title']];
            }
        }
        return $dropped;
    }

    /**
     * @param array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}|null $current
     */
    private function specDiffersFromSource(TrackSpec $spec, ?array $current): bool
    {
        if ($current === null) {
            return true;
        }
        if ($spec->titleEdit->operation !== 'leave' && TrackTitleResolver::resolve($spec->titleEdit, $current['title']) !== $current['title']) {
            return true;
        }
        if ($spec->languageEdit !== null && !$this->languageUnchanged($spec->languageEdit, $current)) {
            return true;
        }
        if ($this->flagDiffers($spec, 'default', $current['default']) || $this->flagDiffers($spec, 'forced', $current['forced'])) {
            return true;
        }
        foreach (['enabled', ...array_keys(self::SERVICE_KIND_FLAGS)] as $name) {
            if ($this->serviceFlagDiffers($spec, $name, $current)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a flag other than default and forced must be written. MediaInfo reports the
     * enabled flag of no track and the rest only as {@see ServiceKind::reportsTrackFlags()}
     * says, and an edit to a flag it does not report is always written.
     *
     * @param array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}|null $current
     */
    private function serviceFlagDiffers(TrackSpec $spec, string $name, ?array $current): bool
    {
        $edit = $this->flag($spec, $name);

        return $edit !== TrackFlagEdit::Leave && $edit->value() !== ($current['service'][$name] ?? null);
    }

    private function flag(TrackSpec $spec, string $name): TrackFlagEdit
    {
        return $spec->flags[$name] ?? TrackFlagEdit::Leave;
    }

    private function flagDiffers(TrackSpec $spec, string $name, ?bool $current): bool
    {
        $edit = $this->flag($spec, $name);
        return $edit !== TrackFlagEdit::Leave && $edit->value() !== $current;
    }

    /**
     * True when the spec's language is unchanged from the source track in effect.
     *
     * The modal submits the raw region-preserving value such as `en-US`, while the planner
     * submits the normalized form such as `en`. Either matching the source counts as no
     * change, so a regional tag survives without a needless rewrite, while a real language
     * or region change such as `en-US` to `en-GB` still registers. A plain code also equals
     * its other length, so `eng` is no change to a track tagged `en`, while `yue` is one to a
     * track tagged `zh`.
     *
     * @param array{language:string,languageRaw:string} $current
     */
    private function languageUnchanged(string $specLanguage, array $current): bool
    {
        $spec = strtolower($specLanguage);
        if ($spec === strtolower($current['language']) || $spec === strtolower($current['languageRaw'])) {
            return true;
        }
        $raw = strtolower($current['languageRaw']);

        return (strlen($spec) === 2 && $this->languageNormalizer->forContainer($spec, 'mp4') === $raw)
            || (strlen($raw) === 2 && $this->languageNormalizer->forContainer($raw, 'mp4') === $spec);
    }

    /** @return Result<TrackEditDisposition> */
    private function applyMkvProps(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record, bool $dryRun): Result
    {
        $byId = [];
        foreach ($this->sourceTracks($record) as $t) {
            $byId[$t['id']] = $t;
        }

        $this->mkvPropEditProcessor->clearTrackArguments();
        $this->mkvPropEditProcessor->setIsDryRun($dryRun);
        $this->mkvPropEditProcessor->setFinalize(true);

        // MediaInfo before 26.05 reports none of a Matroska track's service flags, and no
        // MediaInfo reports the Enabled flag, so an edit that writes one reads the file itself
        // first, in a dry run too. Without that the flag would be written again at every run of a
        // schedule or call of a trigger, each time as a new version of the file. A file that
        // cannot be read is not edited, because the edit could not be told from no edit.
        $inTheFile = null;
        if ($this->writesAnUnreportedFlag($entry, $byId)) {
            $read = $this->trackPropertyRecorder->read($item->getRealPath());
            if ($read->isFailure()) {
                $this->mkvPropEditProcessor->clearTrackArguments();
                return Result::commandFailure('Could not read the tracks before the edit')->withCause($read);
            }
            /** @var array<array-key, array<string, bool|string|null>> $inTheFile */
            $inTheFile = $read->getValue();
        }

        $queued = 0;
        foreach ($entry->tracks as $spec) {
            $current = $byId[$spec->sourceStreamOrder] ?? null;
            if ($current !== null && $inTheFile !== null) {
                $current = self::withFlagsOfTheFile($current, $inTheFile[self::trackKey($spec)] ?? null);
            }
            $queued += $this->queueMkvPropSetters($spec, $current);
        }

        if ($queued === 0) {
            return Result::successWithObject(TrackEditDisposition::Completed, 'No property changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // An in-place edit keeps no copy, so the properties are read first and stored with the
        // run, and File History writes them back. No record means no undo, so a file that cannot
        // be read is not edited.
        $before = $inTheFile ?? [];
        if (!$dryRun && $inTheFile === null) {
            $read = $this->trackPropertyRecorder->read($item->getRealPath());
            if ($read->isFailure()) {
                $this->mkvPropEditProcessor->clearTrackArguments();
                return Result::commandFailure('Could not read the tracks before the edit')->withCause($read);
            }
            /** @var array<array-key, array<string, bool|string|null>> $before */
            $before = $read->getValue();
        }

        $applyResult = $this->mkvPropEditProcessor->applyTrackProperties($item)->log($this->resultHandler, __METHOD__);
        // A hard-linked file the policy skips is deferred, so the task returns the no-op as it is.
        if ($applyResult->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applyResult);
        }
        if ($applyResult->isDryRunNoOp()) {
            return Result::successWithObject(TrackEditDisposition::Changed, 'Dry run: would edit track properties.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        }
        if ($applyResult->isFailure()) {
            return MatroskaHeaderKeeper::failureOf($applyResult->getMessage(), $applyResult);
        }
        $this->trackPropertyRecorder->recordEdit($item, $before);

        return Result::successWithObject(TrackEditDisposition::Changed, 'Track properties applied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the entry edits a flag that the MediaInfo record does not report for its track, which
     * is the Enabled flag of every track and each service flag of a Matroska track that MediaInfo
     * before 26.05 read.
     *
     * @param array<int, array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}> $byId
     */
    private function writesAnUnreportedFlag(TrackEditEntry $entry, array $byId): bool
    {
        foreach ($entry->tracks as $spec) {
            $current = $byId[$spec->sourceStreamOrder] ?? null;
            foreach (['enabled', ...array_keys(self::SERVICE_KIND_FLAGS)] as $name) {
                if ($this->flag($spec, $name) !== TrackFlagEdit::Leave && ($current['service'][$name] ?? null) === null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A source track with each flag the MediaInfo record does not report taken from the file's own
     * properties, as {@see TrackPropertyRecorder::read()} gives them for the track. A flag the
     * record reports keeps the record's value, and a track the file does not list stays as it is.
     *
     * @param array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>} $current
     * @param array<string, bool|string|null>|null $properties
     * @return array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}
     */
    private static function withFlagsOfTheFile(array $current, ?array $properties): array
    {
        if ($properties === null) {
            return $current;
        }
        foreach (['enabled', ...array_keys(self::SERVICE_KIND_FLAGS)] as $name) {
            if (($current['service'][$name] ?? null) === null && is_bool($properties[$name] ?? null)) {
                $current['service'][$name] = $properties[$name];
            }
        }

        return $current;
    }

    /**
     * The key mkvpropedit edits the spec's track by, which is its UID, or its position in the file
     * when it has none, so a track without a UID is still edited in place. The position is the
     * MediaInfo stream order counted from 1, which is the order the file lists its tracks in, as
     * {@see TrackPropertyRecorder::snapshot()} counts them too.
     */
    private static function trackKey(TrackSpec $spec): string
    {
        return MkvPropEditProcessor::trackKey($spec->uid, $spec->sourceStreamOrder + 1);
    }

    /**
     * Queue the mkvpropedit setters that differ. Returns how many were queued.
     *
     * @param array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}|null $current
     */
    private function queueMkvPropSetters(TrackSpec $spec, ?array $current): int
    {
        $uid = self::trackKey($spec);
        $queued = 0;

        $title = TrackTitleResolver::resolve($spec->titleEdit, (string) ($current['title'] ?? ''));
        if ($spec->titleEdit->operation !== 'leave' && ($current === null || $title !== $current['title'])) {
            $this->mkvPropEditProcessor->setTrackTitle($uid, $title);
            $queued++;
        }
        if ($spec->languageEdit !== null && ($current === null || !$this->languageUnchanged($spec->languageEdit, $current))) {
            // A regional tag such as `en-US` cannot live in the legacy `language` element,
            // so this also writes `language-ietf` and sets the base code from the primary
            // subtag, for players that read only the legacy element.
            if (str_contains($spec->languageEdit, '-')) {
                $this->mkvPropEditProcessor->setTrackLanguageIetf($uid, $spec->languageEdit);
                $this->mkvPropEditProcessor->setTrackLanguage($uid, strtolower(explode('-', $spec->languageEdit, 2)[0]));
            } else {
                $this->mkvPropEditProcessor->setTrackLanguage($uid, $spec->languageEdit);
            }
            $queued++;
        }
        $queued += $this->queueKnownFlag($spec, 'default', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackDefault($uid, $value);
        });
        $queued += $this->queueKnownFlag($spec, 'forced', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackForced($uid, $value);
        });
        $queued += $this->queueServiceFlag($spec, 'enabled', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackEnabled($uid, $value);
        });
        $queued += $this->queueServiceFlag($spec, 'hearing_impaired', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackHearingImpaired($uid, $value);
        });
        $queued += $this->queueServiceFlag($spec, 'visual_impaired', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackVisualImpaired($uid, $value);
        });
        $queued += $this->queueServiceFlag($spec, 'commentary', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackCommentary($uid, $value);
        });
        $queued += $this->queueServiceFlag($spec, 'original', $current, function (bool $value) use ($uid): void {
            $this->mkvPropEditProcessor->setTrackOriginal($uid, $value);
        });

        return $queued;
    }

    /** @param array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}|null $current */
    private function queueKnownFlag(TrackSpec $spec, string $name, ?array $current, callable $setter): int
    {
        $edit = $this->flag($spec, $name);
        if ($edit === TrackFlagEdit::Leave || ($current !== null && $edit->value() === $current[$name])) {
            return 0;
        }
        $setter((bool) $edit->value());
        return 1;
    }

    /** @param array{id:int,uid:string,type:StreamKind,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}|null $current */
    private function queueServiceFlag(TrackSpec $spec, string $name, ?array $current, callable $setter): int
    {
        if (!$this->serviceFlagDiffers($spec, $name, $current)) {
            return 0;
        }
        $setter((bool) $this->flag($spec, $name)->value());
        return 1;
    }

    /** @return Result<TrackEditDisposition> */
    private function applyMkvRemux(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record, bool $dryRun): Result
    {
        $args = $this->buildMkvMergeArgs($entry, $record);
        // A worker runs job after job with one processor, and a task before this one may have
        // left it to install nothing, or to take the output of a tool that failed.
        $this->mkvMergeProcessor->setIsDryRun($dryRun);
        $this->mkvMergeProcessor->setIsIgnoreErrors(false);
        $this->mkvMergeProcessor->setFinalize(true);
        $this->mkvMergeProcessor->setTrackEditArgs($args['preInput'], $args['order']);

        $remuxResult = $this->mkvMergeProcessor->remux($item)->log($this->resultHandler, __METHOD__);
        // Reset here so a reused processor instance never carries this job's arguments
        // forward.
        $this->mkvMergeProcessor->setTrackEditArgs([], []);

        if ($remuxResult->isDryRunNoOp()) {
            return Result::successWithObject(TrackEditDisposition::Changed, 'Dry run: would remux with mkvmerge.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        }
        if ($remuxResult->isFailure()) {
            return Result::commandFailure($remuxResult->getMessage());
        }
        return Result::successWithObject(TrackEditDisposition::Changed, 'Remuxed with mkvmerge.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Build the mkvmerge keep-list and per-track flag tokens, which go before the input,
     * plus the `--track-order` selectors. Each token is one raw argv element, and
     * {@see \App\Core\Process\CommandLine} says why nothing is escaped. It is pure.
     *
     * @param array<int, int>|null $mkvMergeIds the id mkvmerge gives each track by its stream order, for a
     *     source that is not Matroska, where a track without one is left out, or null for a
     *     Matroska file, whose ids are its stream orders
     * @return array{preInput: list<string>, order: list<string>}
     */
    public function buildMkvMergeArgs(TrackEditEntry $entry, ?MediaInfoRecord $record = null, ?array $mkvMergeIds = null): array
    {
        $order = [];
        $keptVideo = [];
        $keptAudio = [];
        $keptSubtitle = [];
        $sourceTitles = $record === null ? [] : array_column($this->sourceTracks($record), 'title', 'id');
        $ids = [];
        foreach ($entry->tracks as $spec) {
            $id = $mkvMergeIds === null ? $spec->sourceStreamOrder : $mkvMergeIds[$spec->sourceStreamOrder] ?? null;
            if ($id === null) {
                continue;
            }
            $ids[$spec->sourceStreamOrder] = $id;
            $order[] = '0:' . $id;
            if ($spec->streamKind === StreamKind::Video) {
                $keptVideo[] = (string) $id;
            } elseif ($spec->streamKind === StreamKind::Audio) {
                $keptAudio[] = (string) $id;
            } elseif ($spec->streamKind === StreamKind::Text) {
                $keptSubtitle[] = (string) $id;
            }
        }

        $preInput = [];
        // A keep-list drops every unlisted track of that type. mkvmerge copies every track
        // of a type that has no list, so each type gets one, video included.
        $preInput[] = $keptVideo !== [] ? '--video-tracks' : '--no-video';
        if ($keptVideo !== []) {
            $preInput[] = implode(',', $keptVideo);
        }
        $preInput[] = $keptAudio !== [] ? '--audio-tracks' : '--no-audio';
        if ($keptAudio !== []) {
            $preInput[] = implode(',', $keptAudio);
        }
        $preInput[] = $keptSubtitle !== [] ? '--subtitle-tracks' : '--no-subtitles';
        if ($keptSubtitle !== []) {
            $preInput[] = implode(',', $keptSubtitle);
        }

        foreach ($entry->tracks as $spec) {
            if (!isset($ids[$spec->sourceStreamOrder])) {
                continue;
            }
            $id = (string) $ids[$spec->sourceStreamOrder];
            $this->appendMkvMergeFlag($preInput, '--default-track-flag', $id, $spec->flags['default'] ?? TrackFlagEdit::Leave);
            $this->appendMkvMergeFlag($preInput, '--forced-display-flag', $id, $spec->flags['forced'] ?? TrackFlagEdit::Leave);
            $this->appendMkvMergeFlag($preInput, '--track-enabled-flag', $id, $spec->flags['enabled'] ?? TrackFlagEdit::Leave);

            if ($spec->languageEdit !== null) {
                $preInput[] = '--language';
                $preInput[] = $id . ':' . $spec->languageEdit;
            }
            $title = TrackTitleResolver::resolve($spec->titleEdit, (string) ($sourceTitles[$spec->sourceStreamOrder] ?? ''));
            if ($spec->titleEdit->operation !== 'leave') {
                $preInput[] = '--track-name';
                $preInput[] = $id . ':' . $title;
            }
            $this->appendMkvMergeFlag($preInput, '--hearing-impaired-flag', $id, $spec->flags['hearing_impaired'] ?? TrackFlagEdit::Leave);
            $this->appendMkvMergeFlag($preInput, '--visual-impaired-flag', $id, $spec->flags['visual_impaired'] ?? TrackFlagEdit::Leave);
            $this->appendMkvMergeFlag($preInput, '--commentary-flag', $id, $spec->flags['commentary'] ?? TrackFlagEdit::Leave);
            $this->appendMkvMergeFlag($preInput, '--original-flag', $id, $spec->flags['original'] ?? TrackFlagEdit::Leave);
        }

        return ['preInput' => $preInput, 'order' => $order];
    }

    /** @param list<string> $args */
    private function appendMkvMergeFlag(array &$args, string $option, string $id, TrackFlagEdit $edit): void
    {
        if ($edit === TrackFlagEdit::Leave) {
            return;
        }
        $args[] = $option;
        $args[] = $id . ':' . ($edit === TrackFlagEdit::On ? '1' : '0');
    }

    /** @return Result<TrackEditDisposition> */
    private function applyFfmpeg(TaskRunFile $item, TrackEditEntry $entry, MediaInfoRecord $record, bool $dryRun): Result
    {
        $this->ffmpegProcessor->setIsDryRun($dryRun);
        $this->ffmpegProcessor->setIsIgnoreErrors(false);
        $this->ffmpegProcessor->setFinalize(true);
        $this->ffmpegProcessor->setForcedOutputContainer(null);
        $this->ffmpegProcessor->setPreserveContainer(true);

        $editResult = $this->ffmpegProcessor->applyTrackEdits(
            $item,
            $this->buildFfmpegArgs($entry, $record, strtolower($item->getExtension())),
            TrackEditDefaultProjection::streams($entry, $record),
        )->log($this->resultHandler, __METHOD__);
        if ($editResult->isDryRunNoOp()) {
            return Result::successWithObject(TrackEditDisposition::Changed, 'Dry run: would remux with ffmpeg.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
        }
        if ($editResult->isFailure()) {
            return Result::commandFailure($editResult->getMessage())->withCause($editResult);
        }
        return Result::successWithObject(TrackEditDisposition::Changed, 'Remuxed with ffmpeg.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Build the ffmpeg map, disposition and metadata tokens for a track edit of a video of the MP4
     * family, using the output stream index, which is the position in the kept order, and the muxer
     * of `$container`, so a MOV stays a QuickTime file. A language is written as `$container` keeps
     * it, which for a MOV is the code of QuickTime's own table, as {@see MovTrackLimits::languageCode()}
     * gives it. Each token is one raw argv element, and
     * {@see \App\Core\Process\CommandLine} says why nothing is escaped. It is pure.
     *
     * A disposition is written relative to the source, as `+default-forced`. A stream copy
     * starts from the input's disposition and a leading sign adds or removes one flag, so a
     * flag the plan leaves is kept without being known. MediaInfo reports no forced state
     * for an MP4 track, so an absolute value could not preserve it.
     *
     * A title the plan leaves is kept by {@see \App\MediaProcessing\Pipeline\Services\Mp4TrackTitles}.
     * MediaInfo joins a track's handler name and its title into one, so a title is written with
     * an empty handler name and reads as itself.
     *
     * @return list<string>
     */
    public function buildFfmpegArgs(TrackEditEntry $entry, ?MediaInfoRecord $record = null, string $container = 'mp4'): array
    {
        $args = [];
        $sourceTitles = $record === null ? [] : array_column($this->sourceTracks($record), 'title', 'id');
        foreach ($entry->tracks as $spec) {
            $args[] = '-map';
            $args[] = '0:' . $spec->sourceStreamOrder;
        }
        foreach (array_values($entry->tracks) as $outputIndex => $spec) {
            $disposition = '';
            foreach (self::FFMPEG_DISPOSITIONS as $flag => $token) {
                $edit = $spec->flags[$flag] ?? TrackFlagEdit::Leave;
                if ($edit !== TrackFlagEdit::Leave) {
                    $disposition .= ($edit === TrackFlagEdit::On ? '+' : '-') . $token;
                }
            }
            if ($disposition !== '') {
                $args[] = '-disposition:' . $outputIndex;
                $args[] = $disposition;
            }

            $title = TrackTitleResolver::resolve($spec->titleEdit, (string) ($sourceTitles[$spec->sourceStreamOrder] ?? ''));
            if ($spec->titleEdit->operation !== 'leave') {
                $args[] = '-metadata:s:' . $outputIndex;
                $args[] = 'title=' . $title;
                $args[] = '-metadata:s:' . $outputIndex;
                $args[] = 'handler_name=';
            }
            if ($spec->languageEdit !== null) {
                $args[] = '-metadata:s:' . $outputIndex;
                $args[] = 'language=' . ($this->languageNormalizer->writtenCode($spec->languageEdit, $container) ?? $spec->languageEdit);
            }
        }
        $args[] = '-f';
        $args[] = ContainerFormat::Mp4->ffmpegMuxer($container) ?? 'mp4';
        return $args;
    }

    /**
     * The flags of a track MediaInfo reports as service kinds, and null for each it does not
     * report for the file.
     *
     * @return array<string, ?bool>
     */
    private function serviceFlags(?string $serviceKind, bool $flagsReported): array
    {
        return array_map(
            static fn(string $abbreviation): ?bool => ServiceKind::contains($serviceKind, $abbreviation) ? true : ($flagsReported ? false : null),
            self::SERVICE_KIND_FLAGS,
        );
    }

    /**
     * Project a mediainfo record into source tracks in file order, sorted by streamOrder,
     * carrying the fields the change decision needs. A flag MediaInfo does not report is off in
     * a Matroska file and unknown in an MP4, apart from the default flag of its video. For a video a
     * run converts it is what mkvmerge writes for it, which is on for Default and off for the rest.
     *
     * @return list<array{id:int,uid:string,type:StreamKind,format:string,channels:?int,title:string,language:string,languageRaw:string,default:?bool,forced:?bool,service:array<string,?bool>}>
     */
    private function sourceTracks(MediaInfoRecord $record, string $container = 'mkv'): array
    {
        $unreported = in_array($container, ['mkv', self::AS_MKV], true) ? false : null;
        $default = $container === self::AS_MKV ? true : $unreported;
        $flagsReported = ServiceKind::reportsTrackFlags($record->general?->mediainfoVersion, $container);

        // `language` keeps the normalized form the planner's specs use, and `languageRaw`
        // carries the region-preserving value the modal shows and submits. The change
        // decision in languageUnchanged() accepts either.
        $tracks = [];
        foreach ($record->videoTracks as $v) {
            $tracks[] = ['id' => $v->streamOrder ?? $v->trackId ?? 0, 'uid' => (string) ($v->uniqueId ?? ''), 'type' => StreamKind::Video, 'format' => (string) ($v->format ?? ''), 'channels' => null, 'title' => (string) ($v->title ?? ''), 'language' => (string) ($v->languageNormalized ?? $v->language ?? ''), 'languageRaw' => (string) ($v->language ?? $v->languageNormalized ?? ''), 'default' => $v->default ?? true, 'forced' => $v->forced ?? $unreported, 'service' => $this->serviceFlags(Cast::toStringOrNull($v->misc['ServiceKind'] ?? null), $flagsReported)];
        }
        foreach ($record->audioTracks as $a) {
            $tracks[] = ['id' => $a->streamOrder ?? $a->trackId ?? 0, 'uid' => (string) ($a->uniqueId ?? ''), 'type' => StreamKind::Audio, 'format' => (string) ($a->format ?? ''), 'channels' => $a->channels, 'title' => (string) ($a->title ?? ''), 'language' => (string) ($a->languageNormalized ?? $a->language ?? ''), 'languageRaw' => (string) ($a->language ?? $a->languageNormalized ?? ''), 'default' => $a->default ?? $default, 'forced' => $a->forced ?? $unreported, 'service' => $this->serviceFlags($a->serviceKind, $flagsReported)];
        }
        foreach ($record->textTracks as $t) {
            $tracks[] = ['id' => $t->streamOrder ?? $t->trackId ?? 0, 'uid' => (string) ($t->uniqueId ?? ''), 'type' => StreamKind::Text, 'format' => (string) ($t->format ?? ''), 'channels' => null, 'title' => (string) ($t->title ?? ''), 'language' => (string) ($t->languageNormalized ?? $t->language ?? ''), 'languageRaw' => (string) ($t->language ?? $t->languageNormalized ?? ''), 'default' => $t->default ?? $default, 'forced' => $t->forced ?? $unreported, 'service' => $this->serviceFlags($t->serviceKind, $flagsReported)];
        }

        usort($tracks, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

        // A source track with neither streamOrder nor trackId falls back to id 0, so two
        // such tracks collide in the by-id map and the last one wins, dropping the other
        // without saying so. It is rare, because mediainfo almost always reports a stream
        // order, and it is surfaced rather than allowed to mis-edit a file with ambiguous
        // track ids.
        $seen = [];
        foreach ($tracks as $track) {
            if (isset($seen[$track['id']])) {
                $this->logger->warning(sprintf(
                    'Duplicate source track ID %d. MediaInfo does not report a distinct '
                    . 'stream order/track ID. Track editing may be unreliable for this file.',
                    $track['id'],
                ), LogCategory::forClass(self::class));
            }
            $seen[$track['id']] = true;
        }

        return $tracks;
    }
}
