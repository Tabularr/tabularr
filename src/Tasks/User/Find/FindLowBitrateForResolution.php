<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Facts\VideoPictures;

/**
 * Finds videos whose bitrate is low for their resolution and codec, which shows as blocks, banding,
 * and smeared detail. Each resolution has a lowest bitrate for H.264, and an HEVC, AV1, or VP9 video
 * is compared with its codec's share of that figure, because those codecs need fewer bits for the
 * same picture. Every other codec is compared with the H.264 figure, which is lenient for the older
 * ones such as MPEG-2, because they need more.
 *
 * The defaults are published figures and not any library's. A resolution's figure is the lowest
 * bitrate at which Apple's HLS Authoring Specification streams that frame size in H.264, the figure
 * below which Apple streams a smaller picture instead. Apple gives 4K and 1440p only in HEVC, so those
 * two are Apple's HEVC figures over HEVC's share. The manual page names each source.
 *
 * A resolution between two of the figures takes the lower one, so 900p takes 720p's, 540p takes
 * SD's, and 5K and 8K take 4K's. A resolution under 480p has no figure below it, so it takes SD's
 * figure scaled by its share of 480p's pixels, which gives 0.41 Mbps for 360p, close to Apple's
 * 0.365 Mbps for 640x360.
 */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Low bitrate', 'not_match' => 'Enough bitrate', 'none' => 'No low bitrates', 'noun' => 'low bitrate', 'nouns' => 'low bitrates'],
    key          : 'ee821e77',
    label        : 'Find Low Bitrate for Resolution',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists videos whose bitrate is under the lowest bitrate set for their resolution and codec.',
    icon         : 'fa-gauge-simple',
    category     : 'find',
    defaults     : [
        'check_file_use'     => false,
        'skip_processed'     => false,
        'include_extensions' => ['@video'],
        'lowest_4k_mbps'     => self::DEFAULT_4K_MBPS,
        'lowest_1440p_mbps'  => self::DEFAULT_1440P_MBPS,
        'lowest_1080p_mbps'  => self::DEFAULT_1080P_MBPS,
        'lowest_720p_mbps'   => self::DEFAULT_720P_MBPS,
        'lowest_sd_mbps'     => self::DEFAULT_SD_MBPS,
        'hevc_share'         => self::DEFAULT_HEVC_SHARE,
        'av1_share'          => self::DEFAULT_AV1_SHARE,
        'vp9_share'          => self::DEFAULT_VP9_SHARE,
    ],
    optionsSchema: [
        [
            'key'         => 'lowest_4k_mbps',
            'type'        => 'number',
            'label'       => 'Lowest 4K Bitrate',
            'description' => 'A 4K video is listed when its video bitrate is under this figure, which is for H.264. 5K and 8K videos take this figure too.',
            'min'         => 0,
            'step'        => 0.01,
            'unit'        => 'Mbps',
            'heading'     => 'Lowest Bitrate for H.264',
        ],
        [
            'key'         => 'lowest_1440p_mbps',
            'type'        => 'number',
            'label'       => 'Lowest 1440p Bitrate',
            'description' => 'A 1440p video is listed when its video bitrate is under this figure, which is for H.264.',
            'min'         => 0,
            'step'        => 0.01,
            'unit'        => 'Mbps',
            'heading'     => 'Lowest Bitrate for H.264',
        ],
        [
            'key'         => 'lowest_1080p_mbps',
            'type'        => 'number',
            'label'       => 'Lowest 1080p Bitrate',
            'description' => 'A 1080p video is listed when its video bitrate is under this figure, which is for H.264.',
            'min'         => 0,
            'step'        => 0.01,
            'unit'        => 'Mbps',
            'heading'     => 'Lowest Bitrate for H.264',
        ],
        [
            'key'         => 'lowest_720p_mbps',
            'type'        => 'number',
            'label'       => 'Lowest 720p Bitrate',
            'description' => 'A 720p or 900p video is listed when its video bitrate is under this figure, which is for H.264.',
            'min'         => 0,
            'step'        => 0.01,
            'unit'        => 'Mbps',
            'heading'     => 'Lowest Bitrate for H.264',
        ],
        [
            'key'         => 'lowest_sd_mbps',
            'type'        => 'number',
            'label'       => 'Lowest SD Bitrate',
            'description' => 'A 480p, 540p, or 576p video is listed when its video bitrate is under this figure, which is for H.264. A smaller video is compared with this figure scaled down by its size.',
            'min'         => 0,
            'step'        => 0.01,
            'unit'        => 'Mbps',
            'heading'     => 'Lowest Bitrate for H.264',
        ],
        [
            'key'         => 'hevc_share',
            'type'        => 'number',
            'label'       => 'HEVC Share of the H.264 Bitrate',
            'description' => 'An HEVC video is compared with this share of the figure for its resolution, because HEVC needs fewer bits than H.264 for the same picture.',
            'min'         => 1,
            'unit'        => '%',
            'folded'      => true,
        ],
        [
            'key'         => 'av1_share',
            'type'        => 'number',
            'label'       => 'AV1 Share of the H.264 Bitrate',
            'description' => 'An AV1 video is compared with this share of the figure for its resolution, because AV1 needs fewer bits than H.264 for the same picture.',
            'min'         => 1,
            'unit'        => '%',
            'folded'      => true,
        ],
        [
            'key'         => 'vp9_share',
            'type'        => 'number',
            'label'       => 'VP9 Share of the H.264 Bitrate',
            'description' => 'A VP9 video is compared with this share of the figure for its resolution, because VP9 needs fewer bits than H.264 for the same picture.',
            'min'         => 1,
            'unit'        => '%',
            'folded'      => true,
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_BITRATE, 'label' => 'Video Bitrate', 'type' => 'bitrate', 'scope' => 'file'],
        ['key' => self::RESULT_LOWEST, 'label' => 'Lowest Bitrate', 'type' => 'bitrate', 'scope' => 'file'],
        ['key' => self::RESULT_SHARE, 'label' => 'Share of Lowest %', 'type' => 'integer', 'scope' => 'file'],
    ],
    resultLayout: [
        ['result' => self::RESULT_SHARE, 'sort' => 'asc'],
        ['result' => self::RESULT_BITRATE],
        ['result' => self::RESULT_LOWEST],
        ['column' => 'video.resolution'],
        ['column' => 'video.format'],
        ['column' => 'general.overall_bit_rate'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
)]
class FindLowBitrateForResolution extends AbstractBatchProcessor
{
    /** Apple's lowest 4K figure, 11.6 Mbps in HEVC, over HEVC's 75% share. */
    public const float DEFAULT_4K_MBPS = 15.5;

    /** Apple's 1440p figure, 8.1 Mbps in HEVC, over HEVC's 75% share. */
    public const float DEFAULT_1440P_MBPS = 10.8;

    /** Apple's lowest 1920x1080 figure in H.264. */
    public const float DEFAULT_1080P_MBPS = 6.0;

    /** Apple's lowest 1280x720 figure in H.264. */
    public const float DEFAULT_720P_MBPS = 3.0;

    /** Apple's lowest 768x432 figure in H.264, the frame size of Apple's list nearest a DVD's 720x480. */
    public const float DEFAULT_SD_MBPS = 0.73;

    /** Apple's 1080p figures, 4.5 Mbps in HEVC over 6.0 Mbps in H.264. */
    public const int DEFAULT_HEVC_SHARE = 75;

    /** Facebook's 2018 measure of AV1 against x264, which needed about half the bits for the same picture. */
    public const int DEFAULT_AV1_SHARE = 50;

    /** The same measure put VP9 a third above AV1, so about 75% of H.264, as HEVC. */
    public const int DEFAULT_VP9_SHARE = 75;

    public const string RESULT_BITRATE = 'video_bitrate';

    public const string RESULT_LOWEST = 'lowest_bitrate';

    public const string RESULT_SHARE = 'share_of_lowest';

    /** The lines of the SD figure, which a smaller picture scales by. */
    private const int SD_LINES = 480;

    /** The lines a picture under every tier is counted as, the lowest tier's. */
    private const int FEWEST_LINES = 144;

    /**
     * Each resolution's option, by the label {@see VideoPictures::resolution()} gives, for the labels that take
     * a figure as it stands. A label under 480p scales the SD figure instead.
     */
    private const array OPTION_OF_LABEL = [
        '8K'    => 'lowest_4k_mbps',
        '5K'    => 'lowest_4k_mbps',
        '4K'    => 'lowest_4k_mbps',
        '1440p' => 'lowest_1440p_mbps',
        '1080p' => 'lowest_1080p_mbps',
        '900p'  => 'lowest_720p_mbps',
        '720p'  => 'lowest_720p_mbps',
        '576p'  => 'lowest_sd_mbps',
        '540p'  => 'lowest_sd_mbps',
        '480p'  => 'lowest_sd_mbps',
    ];

    /** Each option's default. */
    private const array DEFAULT_OF_OPTION = [
        'lowest_4k_mbps'    => self::DEFAULT_4K_MBPS,
        'lowest_1440p_mbps' => self::DEFAULT_1440P_MBPS,
        'lowest_1080p_mbps' => self::DEFAULT_1080P_MBPS,
        'lowest_720p_mbps'  => self::DEFAULT_720P_MBPS,
        'lowest_sd_mbps'    => self::DEFAULT_SD_MBPS,
    ];

    /**
     * The codecs with a share of their own, by MediaInfo's Format lowercased, with the name a report
     * gives and the option of the share. Every other codec takes the whole H.264 figure.
     */
    private const array SHARED_CODECS = [
        'hevc' => ['HEVC', 'hevc_share', self::DEFAULT_HEVC_SHARE],
        'av1'  => ['AV1', 'av1_share', self::DEFAULT_AV1_SHARE],
        'vp9'  => ['VP9', 'vp9_share', self::DEFAULT_VP9_SHARE],
    ];

    /** MediaInfo's Format of H.264, which the figures are for. */
    private const string AVC = 'avc';

    /** The bitrate's source when the video track gives none and the file's overall bitrate is used. */
    private const string ESTIMATED = "The file's overall bitrate less its audio";

    /** The bitrate's source when the video track's own figure is too far from the file's to be the stream's. */
    private const string DISAGREES = "The file's overall bitrate less its audio, because the video track's %s is far from it";

    /**
     * How far a video track's bitrate may lie from the file's overall bitrate less its audio, as a
     * share of the latter, before the track's figure is taken as unknown. On lab guest 1425, with
     * MediaInfo 24.01 and 25.04, every figure that was the stream's own, from mkvmerge's statistics
     * tags or an MP4, lay within 1% of it, and every one that was not, the encoder's target on a
     * short clip or a source's statistics tags that an ffmpeg encode kept, lay 11% or more away.
     * Attachments and subtitle tracks, which the file's figure counts too, add a few percent, and so
     * does an audio track with no bitrate, which counts as video.
     */
    public const float FARTHEST_SHARE = 0.10;

    #[SkipReason(when: "The video's bitrate is at or over the lowest bitrate the run sets for its resolution and codec.")]
    private const string ENOUGH = '{bitrate}, at or over the lowest bitrate of {lowest} for {kind}';

    #[SkipReason(when: 'MediaInfo gave neither the video track nor the file a bitrate or a size and length to work one out from, so nothing could be compared.', blocked: true)]
    private const string NO_BITRATE = 'MediaInfo gives no bitrate for the video or the file';

    #[SkipReason(when: 'The file has no video stream with a picture size, only audio or a cover image, so there is no picture to check.', blocked: true)]
    private const string NO_VIDEO = 'The file has no video stream';

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly MediaInfoService $mediainfoService,
        private readonly TaskRunOptions   $taskRunOptions,
        private readonly LiveFileQuery    $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The files with a video stream whose bitrate is under the run's lowest bitrate for its
     * resolution and codec, the bitrate worked out as {@see bitrate()} works it out: the track's
     * own, its stream size over its length, or the file's overall bitrate less its audio.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $label = VideoPictures::resolutionSql('mv');
        $lowest = [];
        $bindings = [];
        foreach (VideoPictures::RESOLUTIONS as $tier) {
            $floor = SqlFragment::placeholders([$this->lowestBitsPerSecond($tier)], $allocator, SQLITE3_FLOAT);
            $lowest[] = "WHEN '{$tier}' THEN {$floor->sql}";
            $bindings += $floor->bindings;
        }
        $shares = [];
        foreach (self::SHARED_CODECS as $format => [, $option, $default]) {
            $share = SqlFragment::placeholders([$this->share($option, $default)], $allocator, SQLITE3_FLOAT);
            $shares[] = "WHEN '{$format}' THEN {$share->sql}";
            $bindings += $share->bindings;
        }
        $format = 'LOWER(' . LiveFileQuery::trimmed("COALESCE(mv.format, '')") . ')';
        $overall = '(SELECT MAX(g.overall_bit_rate) FROM mediainfo_general_tracks g WHERE g.media_file_id = mv.media_file_id)';
        $audio = '(SELECT COALESCE(SUM(MAX(COALESCE(a.bit_rate, 0), 0)), 0) FROM mediainfo_audio_tracks a WHERE a.media_file_id = mv.media_file_id)';
        // The file's figure stands in for the track's only where the file has one picture stream.
        $trusted = "{$overall} > {$audio}"
            . ' AND (SELECT COUNT(*) FROM mediainfo_video_tracks pv WHERE pv.media_file_id = mv.media_file_id AND (pv.width > 0 OR pv.height > 0) AND (' . VideoPictures::streamSql('pv') . ')) = 1';
        $far = SqlFragment::placeholders([self::FARTHEST_SHARE], $allocator, SQLITE3_FLOAT);
        $bindings += $far->bindings;
        $bitrate = "CASE WHEN mv.bit_rate > 0 AND {$trusted} AND ABS(mv.bit_rate - ({$overall} - {$audio})) > {$far->sql} * ({$overall} - {$audio}) THEN {$overall} - {$audio}"
            . ' WHEN mv.bit_rate > 0 THEN mv.bit_rate'
            . ' WHEN mv.stream_size > 0 AND mv.duration > 0 THEN mv.stream_size * 8.0 / mv.duration'
            . " WHEN {$overall} > {$audio} THEN {$overall} - {$audio} END";
        $condition = new SqlFragment(
            '(mv.width > 0 OR mv.height > 0) AND (' . VideoPictures::streamSql('mv') . ')'
            . " AND ({$bitrate}) < (CASE {$label} " . implode(' ', $lowest) . ' END) * (CASE ' . $format . ' ' . implode(' ', $shares) . ' ELSE 1.0 END)',
            $bindings,
        );

        return $this->liveFileQuery->select($this->liveFileQuery->hasTrack('mediainfo_video_tracks', 'mv', $condition), $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }
        $record = $mediainfoResult->getValue();

        $video = VideoPictures::mainStream($record);
        $tier = $video === null ? null : VideoPictures::resolution($video);
        if ($video === null || $tier === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_VIDEO));
        }
        [$bitrate, $estimated, $trackFigure] = self::bitrate($video, $record);
        if ($bitrate === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_BITRATE));
        }

        $codec = strtolower(trim((string) $video->format));
        [$codecName, $share] = $this->codecShare($codec, trim((string) $video->format));
        $lowest = $this->lowestBitsPerSecond($tier) * $share;
        $kind = $tier . ' ' . $codecName;
        if ($bitrate >= $lowest) {
            $reason = TaskSkip::of(self::ENOUGH, bitrate: self::mbps($bitrate), lowest: self::mbps($lowest), kind: $kind);

            return ItemResult::unchanged($estimated ? $reason->withDetail(self::sourceDetail($trackFigure)) : $reason);
        }

        $this->recordFileResult($taskRunFile, null, [
            self::RESULT_BITRATE => (int) round($bitrate),
            self::RESULT_LOWEST  => (int) round($lowest),
            self::RESULT_SHARE   => (int) round(100 * $bitrate / $lowest),
        ]);
        $report = FileReport::summary(self::mbps($bitrate) . ', under the lowest bitrate of ' . self::mbps($lowest) . ' for ' . $kind)
            ->withDetail(FileReportDetail::tags('Share of the lowest bitrate', TitleComparisonReport::tags([(string) (int) round(100 * $bitrate / $lowest) . '%']), FileReportTagTone::Found));
        if ($estimated) {
            $report = $report->withDetail(self::sourceDetail($trackFigure));
        }

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'The video bitrate is low for its resolution.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run's lowest bitrate for H.264 at a resolution, in bits a second.
     */
    private function lowestBitsPerSecond(string $tier): float
    {
        $option = self::OPTION_OF_LABEL[$tier] ?? null;
        if ($option !== null) {
            return $this->mbpsOption($option) * 1_000_000;
        }
        $lines = VideoPictures::lines($tier) ?? self::FEWEST_LINES;

        return $this->mbpsOption('lowest_sd_mbps') * 1_000_000 * ($lines / self::SD_LINES) ** 2;
    }

    private function mbpsOption(string $option): float
    {
        $default = self::DEFAULT_OF_OPTION[$option];

        return max(0.0, Cast::toFloat($this->taskRunOptions->get($option, $default), $default));
    }

    /** A codec's share of the H.264 figure, a fraction, from its option in percent. */
    private function share(string $option, int $default): float
    {
        return max(1, Cast::toInt($this->taskRunOptions->get($option, $default), $default)) / 100;
    }

    /**
     * The name a report gives the codec and its share of the H.264 figure.
     *
     * @return array{string, float}
     */
    private function codecShare(string $codec, string $format): array
    {
        if (isset(self::SHARED_CODECS[$codec])) {
            [$name, $option, $default] = self::SHARED_CODECS[$codec];

            return [$name, $this->share($option, $default)];
        }

        return [$codec === self::AVC ? 'H.264' : ($format === '' ? 'video' : $format), 1.0];
    }

    /**
     * The video's bitrate in bits a second, whether it is worked out from the whole file, and the
     * track's own figure when the file's took its place: the track's own, its stream size over its
     * length, or the file's overall bitrate less its audio tracks' bitrates. An audio track with no
     * bitrate leaves the estimate high, so a file is listed by it only when it is low with that audio
     * counted as video. A track's own figure more than {@see FARTHEST_SHARE} away from the file's is
     * not the stream's, so the file's takes its place where the file has one picture stream, which
     * the file's figure would otherwise count twice. An audio track with no bitrate counts as video
     * here too, because on the lab no file gave the video a bitrate of its own and an audio track
     * none, but one whose video figure was the encoder's target on a short clip.
     *
     * @return array{?float, bool, ?int}
     */
    private static function bitrate(MediaInfoVideo $video, MediaInfoRecord $record): array
    {
        $overall = $record->general->overallBitRate ?? 0;
        $audio = 0;
        foreach ($record->audioTracks as $track) {
            $audio += max(0, $track->bitRate ?? 0);
        }
        $fromFile = $overall > $audio ? (float) ($overall - $audio) : null;

        if (($video->bitRate ?? 0) > 0) {
            if ($fromFile !== null && count(VideoPictures::pictureStreams($record)) === 1 && abs($video->bitRate - $fromFile) > self::FARTHEST_SHARE * $fromFile) {
                return [$fromFile, true, $video->bitRate];
            }

            return [(float) $video->bitRate, false, null];
        }
        if (($video->streamSize ?? 0) > 0 && ($video->duration ?? 0.0) > 0.0) {
            return [$video->streamSize * 8 / $video->duration, false, null];
        }

        return $fromFile !== null && $overall > 0 ? [$fromFile, true, null] : [null, false, null];
    }

    /** Where the bitrate came from, with the track's own figure when the file's took its place. */
    private static function sourceDetail(?int $trackFigure): FileReportDetail
    {
        $source = $trackFigure === null ? self::ESTIMATED : sprintf(self::DISAGREES, self::mbps($trackFigure));

        return FileReportDetail::tags('Bitrate', TitleComparisonReport::tags([$source]), FileReportTagTone::Fact);
    }

    /** A bitrate in megabits a second, with two decimals under 1 Mbps, where one would hide the figure. */
    private static function mbps(float $bitsPerSecond): string
    {
        $mbps = $bitsPerSecond / 1_000_000;

        return number_format($mbps, $mbps < 1.0 ? 2 : 1, '.', ',') . ' Mbps';
    }
}
