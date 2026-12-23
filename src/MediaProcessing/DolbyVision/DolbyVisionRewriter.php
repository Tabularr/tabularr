<?php

declare(strict_types=1);

namespace App\MediaProcessing\DolbyVision;

use App\Core\Files\FileExtension;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\Mp4DolbyVision;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;

/**
 * Writes a new copy of a video whose Dolby Vision data is converted to profile 8.1 or removed,
 * with every picture copied as it is, so nothing is encoded again.
 *
 * The ways were measured on lab guest 1396 with FFmpeg 7.1.6, mkvmerge 92.0, and dovi_tool 2.3.4,
 * and each kept every decoded frame of the picture identical:
 *
 * - An MKV is taken apart with mkvextract, which writes the video as a raw HEVC stream and its
 *   frame times, and put together again with mkvmerge, which takes the new video with those frame
 *   times and every other track, the chapters, the tags, and the attachments from the original.
 *   mkvmerge writes the Dolby Vision configuration from the RPUs it reads, so a profile 8.1 stream
 *   is marked as profile 8.1 and a stream without RPUs is not marked at all.
 * - A profile 7 stream becomes profile 8.1 through `dovi_tool -m 2 convert --discard`, which drops
 *   the enhancement layer and writes each RPU again for profile 8.1 with the identity mapping, so
 *   the player shows the HDR10 base layer with the Dolby Vision metadata. FFmpeg's own `dovi_rpu`
 *   filter cannot do it, because it has no option that changes the profile.
 * - Removal is FFmpeg's `filter_units` filter, which takes out the NAL units of type 62, the RPUs,
 *   and 63, the enhancement layer, in every FFmpeg Tabularr runs with. In an MKV the stream goes
 *   through mkvmerge as above, because FFmpeg copies the original's Dolby Vision configuration into
 *   an MKV it writes, so the new file would still claim Dolby Vision. An MP4 written by FFmpeg
 *   carries that configuration only when asked, so an MP4 is rewritten by FFmpeg in one pass.
 * - AV1 carries its RPUs in metadata units that also hold the HDR10 static metadata, so removal from
 *   AV1 is FFmpeg's `dovi_rpu` filter with `strip`, which takes out the RPUs alone, and which
 *   FFmpeg 7.1 and later have.
 *
 * Every file it writes goes in the `.tmp` folder {@see OutputTempPathProvider} gives beside the
 * original, and {@see self::cleanup()} deletes every one the caller did not install.
 *
 * The class is not final, so a task's test can stand in for the tools it runs.
 */
class DolbyVisionRewriter
{
    /** The failure an FFmpeg without the `dovi_rpu` filter gives for AV1, which a task turns into its skip reason. */
    public const string NO_DOVI_RPU_FILTER = 'This FFmpeg has no dovi_rpu filter';

    /** The frames whose RPUs {@see self::readLayers()} reads, which tell a full enhancement layer from a minimal one. */
    private const int SAMPLE_FRAMES = 120;

    /** The sample entries FFmpeg writes for HEVC and AV1 in an MP4 without Dolby Vision, keyed by the Dolby Vision ones. */
    private const array PLAIN_SAMPLE_ENTRIES = ['dvh1' => 'hvc1', 'dvhe' => 'hev1', 'dav1' => 'av01'];

    /** @var list<string> Every file this rewrite made, deleted by {@see self::cleanup()} unless kept. */
    private array $madeFiles = [];

    /** @var array<string, bool> Whether each FFmpeg program has the `dovi_rpu` filter, by the command that runs it. */
    private array $doviRpuFilter = [];

    public function __construct(
        private readonly ToolPathResolver $tools,
        private readonly CommandRunner $runner,
        private readonly OutputTempPathProvider $tempPaths,
        private readonly Mp4StreamCopy $mp4StreamCopy,
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * What dovi_tool reads from the RPUs of the first frames of the Dolby Vision track, which says
     * whether a profile 7 enhancement layer is full or minimal.
     *
     * @return Result<DoviToolSummary>
     */
    public function readLayers(string $source, DolbyVisionStream $stream): Result
    {
        $sample = $this->tempFile($source, 'hevc');
        $rpu = $this->tempFile($source, 'bin');
        if ($sample->isFailure() || $rpu->isFailure()) {
            return Result::fileSystemFailure('Could not find room beside the video for its working copies.')->withCause($sample->isFailure() ? $sample : $rpu);
        }
        try {
            $extracted = $this->run(
                $this->tools->commandLine(ExternalTool::Ffmpeg)->with(
                    '-hide_banner',
                    '-loglevel',
                    'error',
                    '-y',
                    '-i',
                    $source,
                    '-map',
                    '0:v:' . $stream->videoIndex,
                    '-c',
                    'copy',
                    '-bsf:v',
                    'hevc_mp4toannexb',
                    '-frames:v',
                    (string) self::SAMPLE_FRAMES,
                    '-f',
                    'hevc',
                    $sample->getValue(),
                ),
                'Could not read the first frames of the Dolby Vision video',
            );
            if ($extracted->isFailure()) {
                return $extracted;
            }

            return $this->summary($sample->getValue(), $rpu->getValue(), 'Could not read the Dolby Vision data of the first frames');
        } finally {
            $this->discard($sample->getValue());
            $this->discard($rpu->getValue());
        }
    }

    /**
     * A copy of the file with its profile 7 Dolby Vision converted to profile 8.1 and its
     * enhancement layer dropped. The new file is an MKV for an MKV and an MP4 for an MP4, MOV, or
     * M4V, and its path is the result.
     *
     * @return Result<RewrittenVideo>
     */
    public function convertToProfile81(string $source, DolbyVisionContainer $container, DolbyVisionStream $stream): Result
    {
        $converted = $this->tempFile($source, 'hevc');
        if ($converted->isFailure()) {
            return $converted;
        }

        if ($container === DolbyVisionContainer::Matroska) {
            $video = $this->extractFromMkv($source, $stream);
            if ($video->isFailure()) {
                return $video;
            }
            [$tracks, $raw, $times] = $video->getValue();
        } else {
            // The video goes into an MKV of its own first, so that mkvextract reads its frame
            // times exactly as it does an MKV's.
            $tracks = null;
            $video = $this->videoOfMp4($source, $stream->pictureVideoIndex());
            if ($video->isFailure()) {
                return $video;
            }
            [$raw, $times] = $video->getValue();
        }

        // The RPUs of the original are counted first, because the converted video must carry one
        // for every frame that had one.
        $enhancement = null;
        if ($stream->isTwoTracks()) {
            $enhancement = $this->extractTrack($source, $stream, $tracks, enhancementLayer: true);
            if ($enhancement->isFailure()) {
                return $enhancement;
            }
            $enhancement = $enhancement->getValue();
        }
        $sourceRpu = $this->tempFile($source, 'bin');
        if ($sourceRpu->isFailure()) {
            return $sourceRpu;
        }
        $original = $this->summary($enhancement ?? $raw, $sourceRpu->getValue(), 'Could not read the Dolby Vision data of the video');
        $this->discard($sourceRpu->getValue());
        if ($original->isFailure()) {
            return $original;
        }

        if ($enhancement !== null) {
            // The enhancement layer's own track carries the RPUs, which dovi_tool converts as it
            // reads them and then puts into the base layer.
            $rpu = $this->tempFile($source, 'bin');
            if ($rpu->isFailure()) {
                return $rpu;
            }
            $steps = [
                [$this->doviTool()->with('-m', '2', 'extract-rpu', '-i', $enhancement, '-o', $rpu->getValue()), 'dovi_tool could not read the RPUs of the enhancement layer'],
                [$this->doviTool()->with('inject-rpu', '-i', $raw, '--rpu-in', $rpu->getValue(), '-o', $converted->getValue()), 'dovi_tool could not put the converted RPUs into the base layer'],
            ];
        } else {
            $steps = [[$this->doviTool()->with('-m', '2', 'convert', '--discard', '-i', $raw, '-o', $converted->getValue()), 'dovi_tool could not convert the Dolby Vision data']];
        }
        foreach ($steps as [$command, $failure]) {
            $ran = $this->run($command, $failure);
            if ($ran->isFailure()) {
                return $ran;
            }
        }
        $this->discard($raw);
        if ($enhancement !== null) {
            $this->discard($enhancement);
        }

        $check = $this->tempFile($source, 'bin');
        if ($check->isFailure()) {
            return $check;
        }
        $summary = $this->summary($converted->getValue(), $check->getValue(), 'Could not read the Dolby Vision data of the converted video');
        $this->discard($check->getValue());
        if ($summary->isFailure()) {
            return $summary;
        }
        $read = $summary->getValue();
        $before = $original->getValue();
        if ($read->profile !== 8 || $read->frames !== $before->frames) {
            return Result::unexpectedValueFailure(sprintf(
                'dovi_tool reads profile %d in %d frames of the converted video, where profile 8 in %d frames was expected.',
                $read->profile,
                $read->frames,
                $before->frames,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        $written = $container === DolbyVisionContainer::Matroska
            ? $this->mergeIntoMkv($source, $stream, $tracks ?? [], $converted->getValue(), $times)
            : $this->mergeIntoMp4($source, $stream, $converted->getValue(), $times);
        $this->discard($converted->getValue());
        $this->discard($times);

        return $written->isFailure() ? $written : Result::successWithObject(new RewrittenVideo($written->getValue(), $read, $before));
    }

    /**
     * A copy of the file without its Dolby Vision data, RPUs and enhancement layer alike, which
     * keeps the picture under it. The new file's path is the result.
     *
     * @return Result<RewrittenVideo>
     */
    public function remove(string $source, DolbyVisionContainer $container, DolbyVisionStream $stream): Result
    {
        if ($stream->codec === 'AV1') {
            $written = $this->rewriteWithFfmpeg($source, $container, $stream, 'dovi_rpu=strip=1');

            return $written->isFailure() ? $written : Result::successWithObject(new RewrittenVideo($written->getValue(), null));
        }

        if ($container !== DolbyVisionContainer::Matroska) {
            $written = $this->rewriteWithFfmpeg($source, $container, $stream, 'filter_units=remove_types=62|63');

            return $written->isFailure() ? $written : Result::successWithObject(new RewrittenVideo($written->getValue(), null));
        }

        $tracks = $this->mkvTracks($source);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        if ($stream->isTwoTracks()) {
            // The base layer's track holds no Dolby Vision data of its own, so the copy only leaves
            // the enhancement layer's track out.
            $written = $this->mergeIntoMkv($source, $stream, $tracks->getValue(), null, null);

            return $written->isFailure() ? $written : Result::successWithObject(new RewrittenVideo($written->getValue(), null));
        }

        $raw = $this->extractWithFfmpeg($source, $stream->videoIndex, 'filter_units=remove_types=62|63');
        if ($raw->isFailure()) {
            return $raw;
        }
        $times = $this->mkvTimes($source, $stream, $tracks->getValue());
        if ($times->isFailure()) {
            return $times;
        }
        $written = $this->mergeIntoMkv($source, $stream, $tracks->getValue(), $raw->getValue(), $times->getValue());
        $this->discard($raw->getValue());
        $this->discard($times->getValue());

        return $written->isFailure() ? $written : Result::successWithObject(new RewrittenVideo($written->getValue(), null));
    }

    /**
     * Whether the FFmpeg Tabularr runs has the `dovi_rpu` filter, which removes Dolby Vision from
     * AV1 video. FFmpeg 7.1 and later have it, and Ubuntu 24.04's FFmpeg 6.1.1 has not, as lab
     * guest 1396 measured. The answer is kept for the FFmpeg it came from.
     */
    public function hasDoviRpuFilter(): bool
    {
        $command = $this->tools->commandLine(ExternalTool::Ffmpeg)->with('-hide_banner', '-bsfs');
        $key = $command->render();
        if (!isset($this->doviRpuFilter[$key])) {
            $ran = $this->runner->run($command, logDebug: false)->log($this->resultHandler, __METHOD__);
            // A time limit that ended the question gave no answer about FFmpeg, and the file's next
            // command says the limit passed.
            if (WorkStops::in($ran) !== null) {
                return true;
            }
            $this->doviRpuFilter[$key] = $ran->isSuccess() && preg_match('/^\s*dovi_rpu\s*$/m', $this->runner->stdout()) === 1;
        }

        return $this->doviRpuFilter[$key];
    }

    /**
     * Deletes every file this rewrite made except the one named, which the caller installed or
     * holds in Staged Files and which this rewrite forgets, so a later cleanup leaves it alone.
     */
    public function cleanup(?string $keep = null): void
    {
        foreach ($this->madeFiles as $path) {
            if ($path !== $keep) {
                $this->discard($path);
            }
        }
        $this->madeFiles = [];
    }

    /**
     * The tracks mkvmerge identifies, keyed by MKV track number, each with mkvmerge's own track ID
     * and the properties a new copy of the video track takes over.
     *
     * @return Result<array<int, array{id: int, type: string, properties: array<string, mixed>}>>
     */
    private function mkvTracks(string $source): Result
    {
        $ran = $this->run($this->tools->commandLine(ExternalTool::MkvMerge)->with('-J', $source), 'mkvmerge could not read the tracks of the MKV', stdoutOnly: true);
        if ($ran->isFailure()) {
            return $ran;
        }
        $decoded = Json::decodeValue($this->runner->stdout(), $error);
        if (!is_array($decoded) || !is_array($decoded['tracks'] ?? null)) {
            return Result::invalidJsonFailure('mkvmerge gave no track list for the MKV' . ($error === null ? '.' : ': ' . $error));
        }
        $tracks = [];
        foreach ($decoded['tracks'] as $track) {
            if (!is_array($track) || !is_array($track['properties'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed> $properties */
            $properties = $track['properties'];
            $tracks[Cast::toInt($properties['number'] ?? 0)] = [
                'id'         => Cast::toInt($track['id'] ?? 0),
                'type'       => Cast::toString($track['type'] ?? ''),
                'properties' => $properties,
            ];
        }

        return Result::successWithArray($tracks);
    }

    /**
     * The picture's video track of an MKV as a raw HEVC stream, with the frame times that go back
     * with it, and the MKV's tracks.
     *
     * @return Result<array{0: array<int, array{id: int, type: string, properties: array<string, mixed>}>, 1: string, 2: string}>
     */
    private function extractFromMkv(string $source, DolbyVisionStream $stream): Result
    {
        $tracks = $this->mkvTracks($source);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $raw = $this->extractTrack($source, $stream, $tracks->getValue(), enhancementLayer: false);
        if ($raw->isFailure()) {
            return $raw;
        }
        $times = $this->mkvTimes($source, $stream, $tracks->getValue());
        if ($times->isFailure()) {
            return $times;
        }

        return Result::successWithArray([$tracks->getValue(), $raw->getValue(), $times->getValue()]);
    }

    /**
     * One video track as a raw HEVC stream: the picture's, or the enhancement layer's own track.
     * An MKV's comes from mkvextract and any other file's from FFmpeg.
     *
     * @param array<int, array{id: int, type: string, properties: array<string, mixed>}>|null $tracks The MKV's tracks, or null for a file that is not an MKV.
     * @return Result<string>
     */
    private function extractTrack(string $source, DolbyVisionStream $stream, ?array $tracks, bool $enhancementLayer): Result
    {
        if ($tracks === null) {
            return $this->extractWithFfmpeg($source, $enhancementLayer ? $stream->videoIndex : $stream->pictureVideoIndex());
        }
        $id = $this->mkvTrackId($tracks, $enhancementLayer ? $stream->trackId : ($stream->baseTrackId ?? $stream->trackId));
        if ($id === null) {
            return Result::unexpectedValueFailure('mkvmerge lists no track with the number MediaInfo gives the video.');
        }
        $raw = $this->tempFile($source, 'hevc');
        if ($raw->isFailure()) {
            return $raw;
        }
        $ran = $this->run(
            $this->tools->commandLine(ExternalTool::MkvExtract)->with($source, 'tracks', $id . ':' . $raw->getValue()),
            'mkvextract could not copy out the video track',
        );

        return $ran->isFailure() ? $ran : $raw;
    }

    /**
     * The frame times of the picture's video track of an MKV, in the timestamp file format mkvmerge
     * reads back.
     *
     * @param array<int, array{id: int, type: string, properties: array<string, mixed>}> $tracks
     * @return Result<string>
     */
    private function mkvTimes(string $source, DolbyVisionStream $stream, array $tracks): Result
    {
        $id = $this->mkvTrackId($tracks, $stream->baseTrackId ?? $stream->trackId);
        if ($id === null) {
            return Result::unexpectedValueFailure('mkvmerge lists no track with the number MediaInfo gives the video.');
        }
        $times = $this->tempFile($source, 'txt');
        if ($times->isFailure()) {
            return $times;
        }
        $ran = $this->run(
            $this->tools->commandLine(ExternalTool::MkvExtract)->with($source, 'timestamps_v2', $id . ':' . $times->getValue()),
            'mkvextract could not read the frame times of the video',
        );

        return $ran->isFailure() ? $ran : $times;
    }

    /**
     * One video track as a raw HEVC stream written by FFmpeg, through a filter when one is named.
     *
     * @return Result<string>
     */
    private function extractWithFfmpeg(string $source, int $videoIndex, ?string $filter = null): Result
    {
        $raw = $this->tempFile($source, 'hevc');
        if ($raw->isFailure()) {
            return $raw;
        }
        $ran = $this->run(
            $this->tools->commandLine(ExternalTool::Ffmpeg)->with(
                '-hide_banner',
                '-loglevel',
                'error',
                '-y',
                '-i',
                $source,
                '-map',
                '0:v:' . $videoIndex,
                '-c',
                'copy',
                '-bsf:v',
                'hevc_mp4toannexb' . ($filter === null ? '' : ',' . $filter),
                '-f',
                'hevc',
                $raw->getValue(),
            ),
            'FFmpeg could not copy out the video track',
        );

        return $ran->isFailure() ? $ran : $raw;
    }

    /**
     * One video track of a file that is not an MKV, as a raw HEVC stream and its frame times. FFmpeg
     * copies the track into an MKV of its own, and mkvextract reads the stream and the times from
     * it, as it does for an MKV.
     *
     * @return Result<array{0: string, 1: string}>
     */
    private function videoOfMp4(string $source, int $videoIndex): Result
    {
        $alone = $this->tempFile($source, 'mkv');
        if ($alone->isFailure()) {
            return $alone;
        }
        $raw = $this->tempFile($source, 'hevc');
        if ($raw->isFailure()) {
            return $raw;
        }
        $times = $this->tempFile($source, 'txt');
        if ($times->isFailure()) {
            return $times;
        }
        $steps = [
            [
                $this->tools->commandLine(ExternalTool::Ffmpeg)->with(
                    '-hide_banner',
                    '-loglevel',
                    'error',
                    '-y',
                    '-i',
                    $source,
                    '-map',
                    '0:v:' . $videoIndex,
                    '-c',
                    'copy',
                    // An MKV refuses the MP4's Dolby Vision sample entry, `dvh1`, so the copy
                    // takes the plain HEVC one, as measured on lab guest 1396.
                    '-tag:v',
                    'hvc1',
                    '-f',
                    'matroska',
                    $alone->getValue(),
                ),
                'FFmpeg could not copy out the video track',
            ],
            [
                $this->tools->commandLine(ExternalTool::MkvExtract)->with($alone->getValue(), 'tracks', '0:' . $raw->getValue(), 'timestamps_v2', '0:' . $times->getValue()),
                'mkvextract could not copy out the video track and its frame times',
            ],
        ];
        foreach ($steps as [$command, $failure]) {
            $ran = $this->run($command, $failure);
            if ($ran->isFailure()) {
                return $ran;
            }
        }
        $this->discard($alone->getValue());

        return Result::successWithArray([$raw->getValue(), $times->getValue()]);
    }

    /**
     * A new MKV with the original's tracks, chapters, tags, and attachments, where the Dolby Vision
     * video tracks are replaced by `$video` with the original's frame times, or only left out when
     * `$video` is null.
     *
     * @param array<int, array{id: int, type: string, properties: array<string, mixed>}> $tracks
     * @return Result<string>
     */
    private function mergeIntoMkv(string $source, DolbyVisionStream $stream, array $tracks, ?string $video, ?string $times): Result
    {
        $output = $this->tempFile($source, 'mkv');
        if ($output->isFailure()) {
            return $output;
        }
        $picture = $tracks[$stream->baseTrackId ?? $stream->trackId ?? -1] ?? null;
        $enhancement = $stream->isTwoTracks() ? ($tracks[$stream->trackId ?? -1] ?? null) : null;
        if ($picture === null || ($stream->isTwoTracks() && $enhancement === null)) {
            return Result::unexpectedValueFailure('mkvmerge lists no track with the number MediaInfo gives the video.');
        }

        $left = array_values(array_filter([$video === null ? null : $picture['id'], $enhancement['id'] ?? null], static fn(?int $id): bool => $id !== null));
        $command = $this->tools->commandLine(ExternalTool::MkvMerge)->with('-o', $output->getValue());
        $order = [];
        if ($video !== null && $times !== null) {
            $command = $command->with('--timestamps', '0:' . $times)->withAll($this->videoProperties($picture['properties']))->with($video);
        }
        $command = $command->withWhen($left !== [], '--video-tracks', '!' . implode(',', $left))->with($source);
        foreach ($this->trackIdsInOrder($tracks) as $id) {
            if ($id === $picture['id'] && $video !== null) {
                $order[] = '0:0';
            } elseif (!in_array($id, $left, true)) {
                $order[] = ($video === null ? '0:' : '1:') . $id;
            }
        }
        $command = $command->withWhen($order !== [], '--track-order', implode(',', $order));

        $ran = $this->run($command, 'mkvmerge could not write the new MKV', mkvmergeWarningsPass: true);

        return $ran->isFailure() ? $ran : $output;
    }

    /**
     * A new MP4 with the original's other streams and chapters and `$video` with the original's
     * frame times in place of its Dolby Vision video track. The video goes through an MKV first,
     * because mkvmerge alone takes a raw stream with its frame times, and FFmpeg copies the result
     * into the MP4. FFmpeg stores the video of one input apart from the sound of another when a
     * subtitle track has no line for a while, 8 seconds in a file of two minutes on a lab guest, so the MP4 is copied once
     * more from itself, which FFmpeg reads by its index, in the order of time.
     *
     * The video is tagged `hvc1`, as every H.265 video with an HDR10 picture is, so a player with no Dolby
     * Vision plays that picture. Its record is the one mkvmerge writes for the converted video, which a MOV
     * gets from {@see Mp4StreamCopy::finish()}.
     *
     * @return Result<string>
     */
    private function mergeIntoMp4(string $source, DolbyVisionStream $stream, string $video, string $times): Result
    {
        $timed = $this->tempFile($source, 'mkv');
        $output = $this->tempFile($source, null);
        if ($timed->isFailure() || $output->isFailure()) {
            return $timed->isFailure() ? $timed : $output;
        }
        $ran = $this->run(
            $this->tools->commandLine(ExternalTool::MkvMerge)->with('-o', $timed->getValue(), '--timestamps', '0:' . $times, $video),
            'mkvmerge could not give the video its frame times',
            mkvmergeWarningsPass: true,
        );
        if ($ran->isFailure()) {
            return $ran;
        }
        $converted = $this->ffprobe->streamData($timed->getValue(), true)->log($this->resultHandler, __METHOD__);
        if ($converted->isFailure()) {
            return Result::commandFailure('Could not read the converted video')->withCause($converted);
        }
        $record = Mp4DolbyVision::recordOf($converted->getValue()[0] ?? []);
        $records = $record === null ? [] : [$record];
        $command = $this->tools->commandLine(ExternalTool::Ffmpeg)->with(
            '-hide_banner',
            '-loglevel',
            'error',
            '-y',
            '-i',
            $source,
            '-i',
            $timed->getValue(),
            '-map',
            '1:v:0',
            '-map',
            '0',
            '-map',
            '-0:v:' . $stream->videoIndex,
        );
        if ($stream->isTwoTracks()) {
            $command = $command->with('-map', '-0:v:' . $stream->pictureVideoIndex());
        }
        $apart = $this->tempFile($source, null);
        if ($apart->isFailure()) {
            return $apart;
        }
        $kept = ['-strict', 'unofficial', '-tag:v:0', 'hvc1'];
        $extension = FileExtension::of($source);
        $command = $command->with('-map_metadata', '0', '-map_chapters', '0', '-c', 'copy')->withAll($kept)->with($apart->getValue());
        $written = $this->copyIntoMp4($command, $source, $apart->getValue(), $extension, $records);
        $this->discard($timed->getValue());
        if ($written->isSuccess()) {
            $command = $this->tools->commandLine(ExternalTool::Ffmpeg)
                ->with('-hide_banner', '-loglevel', 'error', '-y', '-i', $apart->getValue(), '-map', '0', '-map_metadata', '0', '-map_chapters', '0', '-c', 'copy')
                ->withAll($kept)->with($output->getValue());
            $written = $this->copyIntoMp4($command, $apart->getValue(), $output->getValue(), $extension, $records, $source);
        }
        $this->discard($apart->getValue());

        return $written->isFailure() ? $written : $output;
    }

    /**
     * Runs a stream copy into an MP4 with what every one of them needs beyond its maps.
     *
     * @param array<int, array<array-key, mixed>> $records the Dolby Vision record of the converted video, by its output stream
     * @param ?string $original the file whose row says what was lost, when it is not the source
     * @return Result<null>
     */
    private function copyIntoMp4(CommandLine $command, string $source, string $output, string $extension, array $records, ?string $original = null): Result
    {
        $prepared = $this->mp4StreamCopy->prepare($command, $source, $extension)->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return Result::commandFailure('Could not read the chapter tracks of the MP4')->withCause($prepared);
        }

        $written = $this->run($prepared->getValue(), 'FFmpeg could not write the new MP4');

        return $written->isFailure() ? $written : $this->mp4StreamCopy->finish($prepared->getValue(), $source, $output, $extension, $records, $original)->log($this->resultHandler, __METHOD__);
    }

    /**
     * A copy written by FFmpeg in one pass, with every stream copied and the Dolby Vision video
     * passed through the filter. An MP4's Dolby Vision sample entry becomes the plain one, and an
     * MKV is written by FFmpeg too, which only AV1 takes, because FFmpeg's `dovi_rpu` filter
     * also takes the Dolby Vision configuration out.
     *
     * @return Result<string>
     */
    private function rewriteWithFfmpeg(string $source, DolbyVisionContainer $container, DolbyVisionStream $stream, string $filter): Result
    {
        $output = $this->tempFile($source, null);
        if ($output->isFailure()) {
            return $output;
        }
        $command = $this->tools->commandLine(ExternalTool::Ffmpeg)->with(
            '-hide_banner',
            '-loglevel',
            'error',
            '-y',
            '-i',
            $source,
            '-map',
            '0',
            '-c',
            'copy',
            '-map_metadata',
            '0',
            '-map_chapters',
            '0',
            '-bsf:v:' . $stream->videoIndex,
            $filter,
        );
        $plain = self::PLAIN_SAMPLE_ENTRIES[strtolower($this->codecTag($source, $stream->videoIndex))] ?? null;
        $command = $command->withWhen($container !== DolbyVisionContainer::Matroska && $plain !== null, '-tag:v:' . $stream->videoIndex, (string) $plain);
        // The Dolby Vision record goes with the data the filter removes. The shared copy below keeps the
        // record of a Dolby Vision source, unless the command says how strictly FFmpeg writes the MP4.
        $command = $command->withWhen($container === DolbyVisionContainer::Mpeg4, '-strict', 'normal')->with($output->getValue());
        if ($container === DolbyVisionContainer::Mpeg4) {
            // An MP4's chapter text tracks are left out and its chapters written again, as every
            // MP4 stream copy of Tabularr does, because the MOV writer refuses such a track.
            $prepared = $this->mp4StreamCopy->prepare($command, $source, FileExtension::of($source))->log($this->resultHandler, __METHOD__);
            if ($prepared->isFailure()) {
                return Result::commandFailure('Could not read the chapter tracks of the MP4')->withCause($prepared);
            }
            $command = $prepared->getValue();
        }
        $ran = $this->run($command, 'FFmpeg could not write the new file');
        if ($ran->isFailure() && str_contains($this->runner->output(), 'dovi_rpu')) {
            return Result::dependencyFailure(self::NO_DOVI_RPU_FILTER)->withCause($ran);
        }
        if ($ran->isSuccess() && $container === DolbyVisionContainer::Mpeg4) {
            $ran = $this->mp4StreamCopy->finish($command, $source, $output->getValue(), FileExtension::of($source))->log($this->resultHandler, __METHOD__);
        }

        return $ran->isFailure() ? $ran : $output;
    }

    /** The four-character code of a video stream as FFprobe reads it, such as `dvh1`, or empty. */
    private function codecTag(string $source, int $videoIndex): string
    {
        $ran = $this->run(
            $this->tools->commandLine(ExternalTool::Ffprobe)->with(
                '-v',
                'error',
                '-select_streams',
                'v:' . $videoIndex,
                '-show_entries',
                'stream=codec_tag_string',
                '-of',
                'csv=p=0',
                $source,
            ),
            'FFprobe could not read the video track',
            stdoutOnly: true,
        );

        // FFprobe's csv writer ends the value with a comma, as in `dvh1,`.
        return $ran->isFailure() ? '' : trim($this->runner->stdout(), " \t\r\n,");
    }

    /**
     * The mkvmerge options that give the new video track the original track's language, name,
     * flags, and display size.
     *
     * @param array<string, mixed> $properties
     * @return list<string>
     */
    private function videoProperties(array $properties): array
    {
        $options = [];
        $language = Cast::toString($properties['language_ietf'] ?? $properties['language'] ?? '');
        if ($language !== '' && $language !== 'und') {
            $options[] = '--language';
            $options[] = '0:' . $language;
        }
        $name = Cast::toString($properties['track_name'] ?? '');
        if ($name !== '') {
            $options[] = '--track-name';
            $options[] = '0:' . $name;
        }
        foreach (['default_track' => '--default-track-flag', 'forced_track' => '--forced-display-flag', 'enabled_track' => '--track-enabled-flag'] as $key => $option) {
            if (array_key_exists($key, $properties)) {
                $options[] = $option;
                $options[] = '0:' . ($properties[$key] === true ? '1' : '0');
            }
        }
        $display = Cast::toString($properties['display_dimensions'] ?? '');
        if (preg_match('/^\d+x\d+$/', $display) === 1) {
            $options[] = '--display-dimensions';
            $options[] = '0:' . $display;
        }

        return $options;
    }

    /**
     * The mkvmerge track IDs of the MKV in the order of its tracks.
     *
     * @param array<int, array{id: int, type: string, properties: array<string, mixed>}> $tracks
     * @return list<int>
     */
    private function trackIdsInOrder(array $tracks): array
    {
        $ids = array_map(static fn(array $track): int => $track['id'], array_values($tracks));
        sort($ids);

        return $ids;
    }

    /**
     * mkvmerge's ID of the track with this MKV track number.
     *
     * @param array<int, array{id: int, type: string, properties: array<string, mixed>}> $tracks
     */
    private function mkvTrackId(array $tracks, ?int $number): ?int
    {
        return $number === null ? null : ($tracks[$number]['id'] ?? null);
    }

    /**
     * What dovi_tool reads from the RPUs of a raw HEVC stream, written to `$rpu` on the way.
     *
     * @return Result<DoviToolSummary>
     */
    private function summary(string $video, string $rpu, string $failure): Result
    {
        $extracted = $this->run($this->doviTool()->with('extract-rpu', '-i', $video, '-o', $rpu), $failure);
        if ($extracted->isFailure()) {
            return $extracted;
        }
        $info = $this->run($this->doviTool()->with('info', '--summary', '-i', $rpu), $failure, stdoutOnly: true);
        if ($info->isFailure()) {
            return $info;
        }
        $summary = DoviToolSummary::parse($this->runner->stdout());

        return $summary === null
            ? Result::unexpectedValueFailure($failure . ': dovi_tool printed no frame count and profile.')
            : Result::successWithObject($summary);
    }

    private function doviTool(): CommandLine
    {
        return $this->tools->commandLine(ExternalTool::DoviTool);
    }

    /**
     * Runs one command and answers a failure that names what could not be done, with the
     * command's own failure as its cause. mkvmerge's exit code 1 means it finished with warnings,
     * which a merge passes.
     *
     * @return Result<null>
     */
    private function run(CommandLine $command, string $failure, bool $stdoutOnly = false, bool $mkvmergeWarningsPass = false): Result
    {
        $ran = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
        if ($ran->isSuccess() || ($mkvmergeWarningsPass && $this->runner->programRan() && $this->runner->returnCode() === 1)) {
            return Result::success();
        }
        $this->logger->debug($failure . ': ' . ($stdoutOnly ? $this->runner->stdout() : $this->runner->output()), LogCategory::forClass(self::class));

        return Result::commandFailure($failure)->withCause($ran);
    }

    /**
     * A fresh path in the `.tmp` folder beside the original, recorded so that
     * {@see self::cleanup()} deletes it.
     *
     * @return Result<string>
     */
    private function tempFile(string $source, ?string $extension): Result
    {
        $path = $this->tempPaths->forSource($source, $extension)->log($this->resultHandler, __METHOD__);
        if ($path->isSuccess()) {
            $this->madeFiles[] = $path->getValue();
        }

        return $path;
    }

    /** Deletes one file this rewrite made and gives its path back to the provider. */
    private function discard(string $path): void
    {
        if (ProducedFile::delete($path)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->tempPaths->release($path);
        }
        $this->madeFiles = array_values(array_filter($this->madeFiles, static fn(string $made): bool => $made !== $path));
    }
}
