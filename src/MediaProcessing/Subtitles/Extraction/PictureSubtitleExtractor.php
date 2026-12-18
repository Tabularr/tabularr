<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Files\FittedFileName;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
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
 * Extracts picture subtitle tracks of any container into the files the picture readers take: a
 * PGS track as a `.sup` file, a VobSub track as an `.idx` file and the `.sub` file beside it, and a
 * DVB track as a transport stream of that track alone.
 *
 * An MKV's PGS and VobSub tracks come out with mkvextract and another container's PGS tracks with
 * FFmpeg, as every task extracts them. FFmpeg writes no VobSub file, so a VobSub track of another
 * container, such as an MP4 or a DVD's VOB file, is first copied alone into an MKV in the temp
 * folder, mkvextract writes its two files from there, and the MKV is deleted. mkvextract writes no
 * DVB track, so FFmpeg copies a DVB track of any container, an MKV included, into a transport
 * stream, the form a broadcast carries it in, with the times FFmpeg reads, which start where the
 * video starts.
 */
class PictureSubtitleExtractor
{
    /** The Matroska codec id of a DVB subtitle, which an MKV's track and a track of another container both carry here. */
    public const string DVB_CODEC = 'S_DVBSUB';

    public function __construct(
        private readonly SubtitleExtractorUsingMkvMerge $mkvExtractor,
        private readonly SubtitleExtractorUsingFfmpeg $ffmpegExtractor,
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly TaskRunFileFactory $taskRunFileFactory,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly ResultHandler $resultHandler,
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

        if (!$others->isEmpty()) {
            $result = ($matroska
                ? $this->mkvExtractor->extractSubtitles($taskRunFile, $others)
                : $this->ffmpegExtractor->extractSubtitles($taskRunFile, $others))->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return $this->failed($taskRunFile, $tracks, $result);
            }
        }
        if (!$matroska) {
            foreach ($vobSub as $track) {
                $result = $this->vobSubThroughMatroska($taskRunFile, $track)->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    return $this->failed($taskRunFile, $tracks, $result);
                }
            }
        }
        foreach ($dvb as $track) {
            $path = preg_replace('/\.[^.\/\\\\]*$/', '', $track->getSubtitleFile()->getRealPath()) . '.ts';
            $track->setSubtitleFile($this->taskRunFileFactory->createSubtitleFile($path));
            $result = $this->run($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with(
                '-y',
                '-i',
                $taskRunFile->getRealPath(),
                '-map',
                '0:' . ($matroska ? '' : 's:') . $track->getId(),
                '-c:s',
                'copy',
                '-mpegts_copyts',
                '1',
                '-f',
                'mpegts',
                $path,
            ), 'FFmpeg could not copy the DVB subtitle track');
            if ($result->isFailure()) {
                return $this->failed($taskRunFile, $tracks, $result);
            }
        }

        return Result::success();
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
        $idx = $track->getSubtitleFile()->getRealPath();
        // The track's own name is fitted to the longest file name, so the MKV's is fitted too.
        $mkv = dirname($idx) . '/' . FittedFileName::fit('', pathinfo($idx, PATHINFO_FILENAME), '.remux.mkv');
        try {
            $copied = $this->run($this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with(
                '-y',
                '-i',
                $taskRunFile->getRealPath(),
                '-map',
                '0:s:' . $track->getId(),
                '-c:s',
                'copy',
                '-f',
                'matroska',
                $mkv,
            ), 'FFmpeg could not copy the VobSub track into an MKV');
            if ($copied->isFailure()) {
                return $copied;
            }

            return $this->run(
                $this->toolPaths->commandLine(ExternalTool::MkvExtract)->with('tracks', $mkv, '0:' . $idx),
                'mkvextract could not write the VobSub track',
            );
        } finally {
            if (is_file(WindowsLongPath::forPhp($mkv))) {
                @unlink(WindowsLongPath::forPhp($mkv));
            }
        }
    }

    /** @return Result<null> */
    private function run(CommandLine $command, string $failure): Result
    {
        $result = $this->runner->run($command)->log($this->resultHandler, __METHOD__);
        $result = $result->isFailure() ? $result : UnreadInput::failure($this->runner->output()) ?? $result;
        if ($result->isFailure()) {
            // The cause carries the tool's own message, which a run's row prints under this line.
            return Result::commandFailure($failure)->withCause($result);
        }

        return Result::success();
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<null>
     */
    private function failed(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, Result $cause): Result
    {
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);

        return Result::commandFailure('Could not extract the picture subtitles')->withCause($cause);
    }
}
