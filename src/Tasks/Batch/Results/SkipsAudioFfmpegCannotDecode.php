<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Models\Result;
use App\MediaProcessing\Audio\TakStreamInfo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * The reasons a task that decodes a file's audio with FFmpeg gives for audio FFmpeg cannot decode,
 * which it would otherwise fail with a message that reads like a fault on every run: an OptimFROG
 * file, for which FFmpeg has neither a decoder nor a demuxer, and a TAK file that TAK 1 wrote, whose
 * codec type {@see TakStreamInfo} reads from its header. The file is still a music file: a scan
 * lists it, and the tasks that write tags or cover art, which decode nothing, still reach it.
 */
trait SkipsAudioFfmpegCannotDecode
{
    #[SkipReason(when: 'The file is OptimFROG audio, which FFmpeg cannot decode, so the task cannot read its sound. The tasks that write tags and cover art still change it.', blocked: true)]
    private const string FFMPEG_CANNOT_DECODE = 'FFmpeg cannot decode OptimFROG audio';

    #[SkipReason(when: 'The file is TAK audio that TAK 1 wrote, which FFmpeg cannot decode, so the task cannot read its sound. The tasks that write tags and cover art still change it.', blocked: true)]
    private const string FFMPEG_CANNOT_DECODE_TAK_ONE = 'FFmpeg cannot decode TAK audio that TAK 1 wrote';

    /**
     * The skipped result of an OptimFROG file, which an `.ofr` extension names, or of a TAK file
     * whose header names a codec type FFmpeg cannot decode, otherwise null.
     *
     * @return Result<ProcessOutcome>|null
     */
    private static function undecodableAudioSkip(TaskRunFile $taskRunFile): ?Result
    {
        return match (strtolower($taskRunFile->getExtension())) {
            'ofr' => ItemResult::skippedFile(TaskSkip::of(self::FFMPEG_CANNOT_DECODE), $taskRunFile->getRealPath()),
            'tak' => TakStreamInfo::ffmpegCannotDecode($taskRunFile->getRealPath())
                ? ItemResult::skippedFile(TaskSkip::of(self::FFMPEG_CANNOT_DECODE_TAK_ONE), $taskRunFile->getRealPath())
                : null,
            default => null,
        };
    }
}
