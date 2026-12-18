<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * The reason a task that decodes a file's audio with FFmpeg gives for an OptimFROG file, because
 * FFmpeg has neither a decoder nor a demuxer for OptimFROG and would fail the file with a message
 * that reads like a fault. The file is still a music file: a scan lists it, and the tasks that
 * write tags or cover art, which decode nothing, still reach it.
 */
trait SkipsAudioFfmpegCannotDecode
{
    #[SkipReason(when: 'The file is OptimFROG audio, which FFmpeg cannot decode, so the task cannot read its sound. The tasks that write tags and cover art still change it.', blocked: true)]
    private const string FFMPEG_CANNOT_DECODE = 'FFmpeg cannot decode OptimFROG audio';

    /**
     * The skipped result of an OptimFROG file, which an `.ofr` extension names, otherwise null.
     *
     * @return Result<ProcessOutcome>|null
     */
    private static function undecodableAudioSkip(TaskRunFile $taskRunFile): ?Result
    {
        return strtolower($taskRunFile->getExtension()) === 'ofr'
            ? ItemResult::skippedFile(TaskSkip::of(self::FFMPEG_CANNOT_DECODE), $taskRunFile->getRealPath())
            : null;
    }
}
