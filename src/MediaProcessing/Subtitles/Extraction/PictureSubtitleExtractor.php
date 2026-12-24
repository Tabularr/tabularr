<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Files\FileExtension;
use App\Core\Files\FittedFileName;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Extracts image-based subtitle tracks of any container into the files the picture readers take: a
 * PGS track as a `.sup` file, a VobSub track as an `.idx` file and the `.sub` file beside it, and a
 * DVB track as a transport stream of that track alone.
 *
 * Every track is read through {@see EmbeddedSubtitleReader}. An MKV's PGS and VobSub tracks come out
 * as mkvextract writes them, a PGS track by the MKV's index where it holds every block, and another
 * container's PGS tracks with FFmpeg, as every task extracts them. FFmpeg writes no VobSub file, so a VobSub track of another
 * container, such as an MP4 or a DVD's VOB file, is first copied alone into an MKV in the temp
 * folder, mkvextract writes its two files from there, and the MKV is deleted. mkvextract writes no
 * DVB track, so FFmpeg copies a DVB track of any container, an MKV included, into a transport
 * stream, the form a broadcast carries it in, with the times FFmpeg reads, which start where the
 * video starts. A VobSub track of a VOB file whose DVD's IFO file is known is written with the
 * colors and the language of that IFO, with no MKV between.
 *
 * Before it copies anything, it asks for the room the copies need in the temp folder, each track's
 * stream size and twice that for a VobSub track that goes through a temp MKV, as every output asks
 * for its room, so a full temp disk is refused with a sentence that names its folder. Every file it
 * writes there is recorded as a temp file of the run, so a run that is stopped has it deleted at
 * once, and {@see release()} forgets the record once the task deletes the file.
 */
class PictureSubtitleExtractor
{
    /** The Matroska codec id of a DVB subtitle, which an MKV's track and a track of another container both carry here. */
    public const string DVB_CODEC = 'S_DVBSUB';

    public function __construct(
        private readonly SubtitleExtractorUsingMkvMerge $mkvExtractor,
        private readonly SubtitleExtractorUsingFfmpeg $ffmpegExtractor,
        private readonly CommandRunner $runner,
        private readonly EmbeddedSubtitleReader $reader,
        private readonly TaskRunFileFactory $taskRunFileFactory,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly ResultHandler $resultHandler,
        private readonly OutputTempPathProvider $temps,
        private readonly OutputRoom $room,
    ) {}

    /** Whether a track is a DVB subtitle, which this extractor writes as a transport stream. */
    public static function isDvb(SubtitleTrack $track): bool
    {
        return strtoupper($track->getCodecId()) === self::DVB_CODEC;
    }

    /**
     * Writes each track to its track's subtitle file, which a DVB track's is changed to name a
     * `.ts` file. On a failure every file written is deleted.
     *
     * @return Result<null>
     */
    public function extract(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): Result
    {
        if ($tracks->isEmpty()) {
            return Result::invalidArgumentFailure('Subtitle tracks not found.', LogLevel::Error);
        }
        $matroska = strtolower($taskRunFile->getExtension()) === 'mkv';
        $dvb = $tracks->filter(self::isDvb(...));
        $vobSub = $tracks->filter(static fn(SubtitleTrack $track): bool => !self::isDvb($track)
            && SubtitleFormat::fromExtension($track->getExtension()) === SubtitleFormat::VobSub);
        $others = $tracks->filter(static fn(SubtitleTrack $track): bool => !self::isDvb($track)
            && ($matroska || SubtitleFormat::fromExtension($track->getExtension()) !== SubtitleFormat::VobSub));
        foreach ($dvb as $track) {
            $track->setSubtitleFile($this->taskRunFileFactory->createSubtitleFile(preg_replace('/\.[^.\/\\\\]*$/', '', $track->getSubtitleFile()->getRealPath()) . '.ts'));
        }
        $room = $this->roomFor($taskRunFile, $tracks, $matroska)->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return Result::fileSystemFailure('Could not extract the image-based subtitles')->withCause($room);
        }
        foreach (self::filesOf($tracks) as $file) {
            $this->temps->recordWritten($file, $taskRunFile->getRealPath());
        }

        if (!$others->isEmpty()) {
            $result = ($matroska
                ? $this->mkvExtractor->extractSubtitles($taskRunFile, $others)
                : $this->ffmpegExtractor->extractSubtitles($taskRunFile, $others))->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return $this->failed($taskRunFile, $tracks, $result);
            }
        }
        if (!$matroska) {
            $dvd = [];
            foreach ($vobSub as $track) {
                $stream = $track->getDvdStream();
                if ($stream !== null) {
                    $dvd[] = ['stream' => $stream, 'file' => $track->getSubtitleFile()->getRealPath()];
                }
            }
            if ($dvd !== []) {
                $result = $this->reader->extractDvdTracks($taskRunFile->getRealPath(), $dvd)->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    return $this->failed($taskRunFile, $tracks, $result);
                }
            }
            foreach ($vobSub as $track) {
                if ($track->getDvdStream() !== null) {
                    continue;
                }
                $result = $this->vobSubThroughMatroska($taskRunFile, $track)->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    return $this->failed($taskRunFile, $tracks, $result);
                }
            }
        }
        foreach ($dvb as $track) {
            $result = $this->copyDvb($taskRunFile->getRealPath(), $track, $matroska, $track->getSubtitleFile()->getRealPath(), $this->run(...));
            if ($result->isFailure()) {
                return $this->failed($taskRunFile, $tracks, $result);
            }
        }

        return Result::success();
    }

    /**
     * Writes one image-based track into `$base` with the ending of its kind, by the same choices
     * {@see extract()} makes for a task, so its cues are those the task read, and answers the file. The
     * tools run as `$run` runs them.
     *
     * @param \Closure(CommandLine): Result<mixed> $run
     * @return Result<string>
     */
    public function copyTrack(string $videoPath, SubtitleTrack $track, string $base, \Closure $run): Result
    {
        $matroska = strtolower(FileExtension::of($videoPath)) === 'mkv';
        $isVobSub = SubtitleFormat::fromExtension($track->getExtension()) === SubtitleFormat::VobSub;
        $file = $base . (self::isDvb($track) ? '.ts' : ($isVobSub ? '.idx' : '.sup'));
        $stream = $track->getDvdStream();
        $room = $this->room->check(dirname($file), max(0, (int) $track->getNumberOfBytes()), OutputRoom::pictureSubtitlesOf($videoPath));
        if ($room->isFailure()) {
            return $room;
        }
        $copied = match (true) {
            self::isDvb($track) => $this->copyDvb($videoPath, $track, $matroska, $file, $run),
            $matroska => $this->reader->extractMatroskaTracks($videoPath, [$track->getId() => $file], $run),
            $stream !== null => $this->reader->extractDvdTracks($videoPath, [['stream' => $stream, 'file' => $file]]),
            $isVobSub => $this->copyVobSubThroughMatroska($videoPath, $track, $file, $run),
            default => $this->reader->extractWithFfmpeg($videoPath, ['-y'], [['map' => '0:s:' . $track->getId(), 'codec' => 'copy', 'file' => $file]], 'it is not a Matroska file', $run),
        };

        return $copied->isFailure() ? $copied : Result::successWithString($file, '', LogLevel::Debug);
    }

    /**
     * @param \Closure(CommandLine): Result<mixed> $run
     * @return Result<null>
     */
    private function copyDvb(string $videoPath, SubtitleTrack $track, bool $matroska, string $file, \Closure $run): Result
    {
        return $this->failedWith('FFmpeg could not copy the DVB subtitle track', $this->reader->extractWithFfmpeg(
            $videoPath,
            ['-y'],
            [[
                'map' => '0:' . ($matroska ? '' : 's:') . $track->getId(),
                'codec' => 'copy',
                'options' => ['-mpegts_copyts', '1', '-f', 'mpegts'],
                'file' => $file,
            ]],
            'mkvextract writes no DVB track',
            $run,
        ));
    }

    /**
     * Copies a VobSub track of a container other than MKV alone into a temp MKV beside its `.idx`
     * file, named as the `.idx` file is and fitted to the longest file name, writes the `.idx` and
     * `.sub` files from it with mkvextract, and deletes the MKV.
     *
     * @return Result<null>
     */
    private function vobSubThroughMatroska(TaskRunFile $taskRunFile, SubtitleTrack $track): Result
    {
        return $this->copyVobSubThroughMatroska($taskRunFile->getRealPath(), $track, $track->getSubtitleFile()->getRealPath(), $this->run(...));
    }

    /**
     * @param \Closure(CommandLine): Result<mixed> $run
     * @return Result<null>
     */
    private function copyVobSubThroughMatroska(string $videoPath, SubtitleTrack $track, string $idx, \Closure $run): Result
    {
        // The track's own name is fitted to the longest file name, so the MKV's is fitted too.
        $mkv = dirname($idx) . '/' . FittedFileName::fit('', pathinfo($idx, PATHINFO_FILENAME), '.remux.mkv');
        $this->temps->recordWritten($mkv, $videoPath);
        try {
            $copied = $this->failedWith('FFmpeg could not copy the VobSub track into an MKV', $this->reader->extractWithFfmpeg(
                $videoPath,
                ['-y'],
                [['map' => '0:s:' . $track->getId(), 'codec' => 'copy', 'options' => ['-f', 'matroska'], 'file' => $mkv]],
                'FFmpeg writes no VobSub file',
                $run,
            ));
            if ($copied->isFailure()) {
                return $copied;
            }

            return $this->failedWith('mkvextract could not write the VobSub track', $this->reader->extractMatroskaTracks($mkv, [0 => $idx], $run));
        } finally {
            if (is_file(WindowsLongPath::forPhp($mkv))) {
                @unlink(WindowsLongPath::forPhp($mkv));
            }
            $this->temps->release($mkv);
        }
    }

    /**
     * Forgets the record of the files the tracks were extracted into, which the task calls once it
     * has deleted them, or kept them as the run's options say.
     */
    public function release(SubtitleTrackCollection $tracks): void
    {
        foreach (self::filesOf($tracks) as $file) {
            $this->temps->release($file);
        }
    }

    /**
     * Succeeds when the temp folder has room for every file the tracks are copied into, each
     * track's stream size, and twice that for a VobSub track of a container other than MKV, whose
     * temp MKV stays while mkvextract writes its two files. A track whose stream size the container
     * does not give counts nothing, because no estimate is better than one that refuses a file that
     * fits.
     *
     * @return Result<null>
     */
    private function roomFor(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, bool $matroska): Result
    {
        $bytes = 0;
        $folder = null;
        foreach ($tracks as $track) {
            $size = (int) $track->getNumberOfBytes();
            $throughMatroska = !$matroska && !self::isDvb($track) && SubtitleFormat::fromExtension($track->getExtension()) === SubtitleFormat::VobSub;
            $bytes += max(0, $size) * ($throughMatroska ? 2 : 1);
            $folder ??= dirname($track->getSubtitleFile()->getRealPath());
        }
        if ($folder === null || $bytes === 0) {
            return Result::success('No stream size to check.', LogLevel::Debug);
        }

        return $this->room->check($folder, $bytes, OutputRoom::pictureSubtitlesOf($taskRunFile->getRealPath()));
    }

    /**
     * The files the tracks are extracted into: a VobSub track's `.idx` file and the `.sub` file
     * beside it, and every other track's own file.
     *
     * @return list<string>
     */
    private static function filesOf(SubtitleTrackCollection $tracks): array
    {
        $files = [];
        foreach ($tracks as $track) {
            $path = $track->getSubtitleFile()->getRealPath();
            $files[] = $path;
            if (strtolower(FileExtension::of($path)) === 'idx') {
                $files[] = substr($path, 0, -4) . '.sub';
            }
        }

        return $files;
    }

    /**
     * Runs a tool the reader asks for, a failure when it fails or leaves input unread.
     *
     * @return Result<null>
     */
    private function run(CommandLine $command): Result
    {
        $result = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
        $result = $result->isFailure() ? $result : UnreadInput::failure($this->runner->output()) ?? $result;

        return $result->isFailure() ? $result : Result::success();
    }

    /**
     * A failure that says what could not be done, with the tool's own message under it, which a run's
     * row prints under this line.
     *
     * @param Result<null> $result
     * @return Result<null>
     */
    private function failedWith(string $failure, Result $result): Result
    {
        $result = $result->log($this->resultHandler, __METHOD__);

        return $result->isFailure() ? Result::commandFailure($failure)->withCause($result) : Result::success();
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<null>
     */
    private function failed(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, Result $cause): Result
    {
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
        $this->release($tracks);

        return Result::commandFailure('Could not extract the image-based subtitles')->withCause($cause);
    }
}
