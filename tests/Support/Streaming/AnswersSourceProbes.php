<?php

declare(strict_types=1);

namespace Tests\Support\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Streaming\SourceProbe;
use Tests\Support\ToolPaths;

/**
 * A {@see SourceProbe} whose ffprobe gives a set answer, for a test case that starts sessions.
 * The default answer is a file whose clock starts at 0 and whose first video track is the film.
 */
trait AnswersSourceProbes
{
    private static function sourceProbe(string $answer = '{"format":{"start_time":"0.000000"},"streams":[{"codec_type":"video","codec_name":"h264"}]}'): SourceProbe
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::success());
        $runner->method('output')->willReturn($answer);

        return new SourceProbe(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $runner);
    }
}
