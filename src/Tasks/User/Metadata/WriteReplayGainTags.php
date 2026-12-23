<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TitleAudioFiles;
use App\MediaProcessing\Loudness\LoudnessMeter;
use App\MediaProcessing\Loudness\LoudnessReading;
use App\MediaProcessing\Loudness\ReplayGain;
use App\MediaProcessing\MusicTags\MusicTagContents;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\MusicTags\MusicTagFormat;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsAudioFfmpegCannotDecode;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Writes the ReplayGain 2.0 track and album gains and peaks in music files, so a player brings every
 * song, and every album as a whole, to the same loudness.
 *
 * FFmpeg measures each file, see {@see LoudnessMeter}, and an album is every audio file of the
 * file's title, measured together whichever of them the run was given, because the album gain is
 * the loudness of the whole album. Each format takes the tags its players read: REPLAYGAIN_* Vorbis
 * comments in FLAC and Ogg, TXXX frames in MP3, WAV, and AIFF, free-form iTunes items in MP4, APEv2
 * items, and WMA attributes, the names written in capitals as rsgain and Picard write them. An Opus
 * file takes R128_TRACK_GAIN and R128_ALBUM_GAIN, which RFC 7845 names for Opus, unless Opus Gain
 * Tags says otherwise.
 *
 * Wait When Unsure holds a file whose loudness FFmpeg measured through decoding errors, and a file
 * whose album gain leaves out another file of the album that could not be measured.
 */
#[Task(
    key: '278169b7',
    label: 'Write ReplayGain Tags',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable: Triggerable::Yes,
    description: 'Track and album ReplayGain tags are written in music files, so a player plays every song and every album at the same loudness.',
    icon: 'fa-volume-high',
    category: 'metadata',
    defaults: self::DEFAULTS,
    optionsSchema: self::OPTIONS_SCHEMA,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'The output differs from the original only in its ReplayGain tags, whose values the measurement decides, so it holds no choice a person could correct.',
    ]),
    toolsFor: [
        'Every file it measures' => [ExternalTool::Ffmpeg],
    ],
    searchTerms: ['volume', 'normalize'],
)]
final class WriteReplayGainTags extends AbstractMusicTagTask
{
    use SkipsAudioFfmpegCannotDecode;

    #[SkipReason(when: '*Existing ReplayGain Tags* is *Skip*, and the file already has a track gain, and an album gain when *Write Album Gain* is on.')]
    private const string ALREADY_TAGGED = 'The file already has ReplayGain tags';

    #[SkipReason(when: 'FFmpeg found no sound louder than -70 LUFS in the file, or the file is shorter than the 0.4 seconds one measurement takes.')]
    private const string NO_LOUDNESS = 'The file has no loudness to measure, because it is silent or shorter than 0.4 seconds';

    public const string EXISTING_SKIP = 'skip';
    public const string EXISTING_REPLACE = 'replace';
    public const string OPUS_R128 = 'r128';
    public const string OPUS_REPLAYGAIN = 'replaygain';

    public const string DEFAULT_EXISTING_TAGS = self::EXISTING_SKIP;
    public const bool DEFAULT_ALBUM_GAIN = true;
    public const float DEFAULT_TARGET_LOUDNESS = ReplayGain::REFERENCE_LOUDNESS;
    public const string DEFAULT_OPUS_TAGS = self::OPUS_R128;

    /** The four ReplayGain tags, as every format but Opus stores them. */
    private const string TRACK_GAIN = 'REPLAYGAIN_TRACK_GAIN';
    private const string TRACK_PEAK = 'REPLAYGAIN_TRACK_PEAK';
    private const string ALBUM_GAIN = 'REPLAYGAIN_ALBUM_GAIN';
    private const string ALBUM_PEAK = 'REPLAYGAIN_ALBUM_PEAK';

    /** The two gains an Opus file stores, from the R128 reference. */
    private const string R128_TRACK = 'R128_TRACK_GAIN';
    private const string R128_ALBUM = 'R128_ALBUM_GAIN';

    public const array DEFAULTS = [
        // A run on a folder never hands it the videos beside the music.
        'include_extensions' => ['@audio'],
        // A file's own tags say whether it is done, and Existing ReplayGain Tags decides.
        'skip_processed' => false,
        'existing_tags' => self::DEFAULT_EXISTING_TAGS,
        'album_gain' => self::DEFAULT_ALBUM_GAIN,
        'target_loudness' => self::DEFAULT_TARGET_LOUDNESS,
        'opus_tags' => self::DEFAULT_OPUS_TAGS,
    ];

    public const array OPTIONS_SCHEMA = [
        [
            'key' => 'existing_tags',
            'type' => 'select',
            'label' => 'Existing ReplayGain Tags',
            'description' => 'A file that already has ReplayGain tags is skipped, or measured again and its tags replaced.',
            'options' => [
                ['value' => self::EXISTING_SKIP, 'label' => 'Skip'],
                ['value' => self::EXISTING_REPLACE, 'label' => 'Replace'],
            ],
        ],
        [
            'key' => 'album_gain',
            'type' => 'checkbox',
            'label' => 'Write Album Gain',
            'description' => 'Each album is measured as a whole and its gain is written in every file, so a player that uses album gain keeps the quiet and loud songs of an album as they were mastered.',
        ],
        [
            'key' => 'target_loudness',
            'type' => 'number',
            'label' => 'Target Loudness',
            'description' => 'The gains bring each file to this loudness. ReplayGain 2.0 uses -18 LUFS, which players expect.',
            'min' => -30,
            'max' => -5,
            'step' => 0.5,
            'unit' => 'LUFS',
            'folded' => true,
        ],
        [
            'key' => 'opus_tags',
            'type' => 'select',
            'label' => 'Opus Gain Tags',
            'description' => 'Opus files take the R128 gain tags of the Opus standard, or the ReplayGain tags of the other formats, which some players also read in Opus files. Either one replaces the other.',
            'options' => [
                ['value' => self::OPUS_R128, 'label' => 'R128 Tags'],
                ['value' => self::OPUS_REPLAYGAIN, 'label' => 'ReplayGain Tags'],
            ],
            'folded' => true,
        ],
    ];

    /** @var array<string, LoudnessReading|Result<LoudnessReading>> Each file measured in this batch, by path, or why it could not be. */
    private array $readings = [];

    /** @var array<int, array{reading: ?LoudnessReading, leftOut: list<string>}> Each album measured in this batch, by title. */
    private array $albums = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        MusicTagFiles $musicTags,
        OutputTempPathProvider $outputTempPaths,
        FileInstaller $fileInstaller,
        private readonly LoudnessMeter $meter,
        private readonly TitleAudioFiles $titleAudioFiles,
        private readonly TaskRunOptions $taskOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler, $musicTags, $outputTempPaths, $fileInstaller);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        // The processor outlives the run, so nothing measured for one batch is kept for the next.
        $this->readings = [];
        $this->albums = [];
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $undecodable = self::undecodableAudioSkip($taskRunFile);
        if ($undecodable !== null) {
            return $undecodable;
        }
        $tags = $this->musicTagsOf($taskRunFile);
        if ($tags instanceof TaskSkip) {
            return ItemResult::skipped($tags);
        }
        if ($tags->isFailure()) {
            return Result::parsingFailure('Could not read the file\'s tags')->withCause($tags);
        }
        ['format' => $format, 'contents' => $contents] = $tags->getValue();
        $opusR128 = $format === MusicTagFormat::OggOpus && $this->option('opus_tags', self::DEFAULT_OPUS_TAGS) === self::OPUS_R128;
        $withAlbum = Cast::toBool($this->taskOptions->get('album_gain', self::DEFAULT_ALBUM_GAIN));
        if ($this->option('existing_tags', self::DEFAULT_EXISTING_TAGS) === self::EXISTING_SKIP && self::tagged($contents, $opusR128, $withAlbum)) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_TAGGED));
        }

        $path = $taskRunFile->getEffectivePath();
        $reading = $this->reading($path);
        if ($reading instanceof Result) {
            return Result::commandFailure('Could not measure the loudness')->withCause($reading);
        }
        $loudness = $reading->loudness();
        if ($loudness === null) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_LOUDNESS));
        }
        $target = Cast::toFloat($this->taskOptions->get('target_loudness', self::DEFAULT_TARGET_LOUDNESS), self::DEFAULT_TARGET_LOUDNESS);
        $album = $withAlbum ? $this->album($taskRunFile) : null;
        if ($album instanceof Result) {
            return Result::databaseFailure('Could not read the files of the album')->withCause($album);
        }
        $albumReading = $album === null ? null : $album['reading'];
        $albumLoudness = $albumReading?->loudness();
        $gains = [
            'track' => ReplayGain::gain($loudness, $target),
            'trackPeak' => $reading->peak,
            'album' => $albumLoudness === null ? null : ReplayGain::gain($albumLoudness, $target),
            'albumPeak' => $albumReading?->peak,
        ];
        $edit = self::edit($gains, $opusR128);
        $replaced = self::tagged($contents, $opusR128, false);
        $report = $this->report($gains, $opusR128, $replaced, $this->runOptions->isDryRun());

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(new ProcessOutcomeBuilder()->markWouldChange()->report($report)->build());
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $written = $this->writeInPlaceOf($taskRunFile, $format, $edit, $this->unsure($reading, $album === null ? [] : $album['leftOut']), 'the tagged file waits');
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not write the ReplayGain tags')->withCause($written);
        }
        $review = $written->getValue();
        $outcome = new ProcessOutcomeBuilder()
            ->markChanged()
            ->markNeedsUpdate()
            ->report(is_string($review) ? $report->withDetail(FileReportDetail::text($review)) : $report)
            ->build();

        return Result::successWithObject(is_string($review) ? $outcome->needingALook($review) : $outcome);
    }

    /**
     * The tags the gains write, and the ones they take the place of. An Opus file keeps one kind of
     * gain tag, so the R128 tags take out the ReplayGain tags and the other way around.
     *
     * @param array{track: float, trackPeak: float, album: ?float, albumPeak: ?float} $gains
     */
    private static function edit(array $gains, bool $opusR128): MusicTagEdit
    {
        if ($opusR128) {
            $set = [self::R128_TRACK => ReplayGain::r128Text($gains['track'])];
            if ($gains['album'] !== null) {
                $set[self::R128_ALBUM] = ReplayGain::r128Text($gains['album']);
            }

            return new MusicTagEdit($set, [self::TRACK_GAIN, self::TRACK_PEAK, self::ALBUM_GAIN, self::ALBUM_PEAK]);
        }
        $set = [self::TRACK_GAIN => ReplayGain::gainText($gains['track']), self::TRACK_PEAK => ReplayGain::peakText($gains['trackPeak'])];
        if ($gains['album'] !== null && $gains['albumPeak'] !== null) {
            $set[self::ALBUM_GAIN] = ReplayGain::gainText($gains['album']);
            $set[self::ALBUM_PEAK] = ReplayGain::peakText($gains['albumPeak']);
        }

        return new MusicTagEdit($set, [self::R128_TRACK, self::R128_ALBUM]);
    }

    /** Whether the file has a track gain, and an album gain when one is asked for, of the kind it takes. */
    private static function tagged(MusicTagContents $contents, bool $opusR128, bool $withAlbum): bool
    {
        [$track, $album] = $opusR128 ? [self::R128_TRACK, self::R128_ALBUM] : [self::TRACK_GAIN, self::ALBUM_GAIN];

        return $contents->has($track) && (!$withAlbum || $contents->has($album));
    }

    /**
     * The file's report: what was written, as each gain and peak.
     *
     * @param array{track: float, trackPeak: float, album: ?float, albumPeak: ?float} $gains
     */
    private function report(array $gains, bool $opusR128, bool $replaced, bool $dryRun): FileReport
    {
        $summary = ($dryRun ? 'Would write' : 'Wrote') . ' a track gain of ' . ReplayGain::gainText($gains['track'])
            . ($gains['album'] === null ? '' : ' and an album gain of ' . ReplayGain::gainText($gains['album']));
        $items = [['text' => 'Track gain ' . ReplayGain::gainText($gains['track']), 'title' => $opusR128 ? self::R128_TRACK : self::TRACK_GAIN]];
        if (!$opusR128) {
            $items[] = ['text' => 'Track peak ' . ReplayGain::peakText($gains['trackPeak']), 'title' => self::TRACK_PEAK];
        }
        if ($gains['album'] !== null) {
            $items[] = ['text' => 'Album gain ' . ReplayGain::gainText($gains['album']), 'title' => $opusR128 ? self::R128_ALBUM : self::ALBUM_GAIN];
            if (!$opusR128 && $gains['albumPeak'] !== null) {
                $items[] = ['text' => 'Album peak ' . ReplayGain::peakText($gains['albumPeak']), 'title' => self::ALBUM_PEAK];
            }
        }

        return FileReport::summary($summary)
            ->withDetail(FileReportDetail::tags($dryRun ? 'Would write' : 'Wrote', $items, $replaced ? FileReportTagTone::Changed : FileReportTagTone::Added));
    }

    /**
     * What makes the file's gains uncertain, as a clause for Wait When Unsure, or null.
     *
     * @param list<string> $leftOut The files of the album that could not be measured.
     */
    private function unsure(LoudnessReading $reading, array $leftOut): ?string
    {
        $clauses = [];
        if ($reading->decodeErrors > 0) {
            $clauses[] = 'FFmpeg reported ' . CountFormatter::withNoun($reading->decodeErrors, 'error', 'errors') . ' while it decoded the file, so its measured loudness may be off';
        }
        if ($leftOut !== []) {
            $clauses[] = 'the album gain leaves out ' . ListWords::joined(array_map(basename(...), $leftOut)) . ', which could not be measured';
        }

        return $clauses === [] ? null : implode(', and ', $clauses);
    }

    /**
     * The reading of one file, measured once in the batch, or the failure that says why it could not
     * be measured.
     *
     * @return LoudnessReading|Result<LoudnessReading>
     */
    private function reading(string $path): LoudnessReading|Result
    {
        if (isset($this->readings[$path])) {
            return $this->readings[$path];
        }
        $measured = $this->meter->measure($path)->log($this->resultHandler, __METHOD__);
        $reading = $measured->isSuccess() ? $measured->getValue() : $measured;
        // A read a time limit ended is not kept, because the next file of the batch has its own time.
        if ($reading instanceof LoudnessReading || WorkStops::in($reading) === null) {
            $this->readings[$path] = $reading;
        }

        return $reading;
    }

    /**
     * The album's blocks and peak, pooled over every audio file of the file's title, and the files
     * left out because they could not be measured. A file in no title is an album of its own.
     *
     * @return array{reading: ?LoudnessReading, leftOut: list<string>}|Result<never>
     */
    private function album(TaskRunFile $taskRunFile): array|Result
    {
        $fileId = $taskRunFile->getMediaFileId();
        $members = $fileId === null ? ['titleId' => 0, 'files' => []] : null;
        if ($members === null && $fileId !== null) {
            $read = $this->titleAudioFiles->ofFile($fileId)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::databaseFailure('Could not read the files of the album')->withCause($read);
            }
            $members = $read->getValue();
        }
        $titleId = $members['titleId'] ?? 0;
        $files = $members['files'] ?? [];
        if ($titleId === 0 || $files === []) {
            $files = [$taskRunFile->getEffectivePath()];
        }
        if ($titleId !== 0 && isset($this->albums[$titleId])) {
            return $this->albums[$titleId];
        }
        $blocks = [];
        $peak = 0.0;
        $leftOut = [];
        foreach ($files as $file) {
            $reading = $this->reading($file);
            if ($reading instanceof Result) {
                // A time limit that ended the read says nothing about the file, so no album gain is
                // written that leaves the file out.
                if (WorkStops::in($reading) !== null) {
                    return Result::commandFailure('Could not measure every file of the album')->withCause($reading);
                }
                $leftOut[] = $file;
                continue;
            }
            $blocks = [...$blocks, ...$reading->blocks];
            $peak = max($peak, $reading->peak);
        }
        $album = ['reading' => $blocks === [] ? null : new LoudnessReading($blocks, $peak), 'leftOut' => $leftOut];
        if ($titleId !== 0) {
            $this->albums[$titleId] = $album;
        }

        return $album;
    }

    private function option(string $key, string $default): string
    {
        return Cast::toString($this->taskOptions->get($key, $default), $default);
    }
}
