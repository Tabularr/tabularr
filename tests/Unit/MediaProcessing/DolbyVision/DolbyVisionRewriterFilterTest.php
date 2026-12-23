<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\DolbyVision;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\DolbyVision\DolbyVisionRewriter;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/** What the rewriter keeps of an FFmpeg it asked for its filters. */
final class DolbyVisionRewriterFilterTest extends TestCase
{
    /** A time limit that ended the question is no FFmpeg without the filter, so the next file asks again. */
    public function testAQuestionATimeLimitEndedIsAskedAgain(): void
    {
        $answers = [Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit), Result::success()];
        $asked = 0;
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function () use (&$answers, &$asked): Result {
            $asked++;

            return array_shift($answers) ?? Result::success();
        });
        $runner->method('stdout')->willReturn("Bitstream filters:\nnull\n");
        $rewriter = new DolbyVisionRewriter(
            ToolPaths::offPath(),
            $runner,
            self::createStub(OutputTempPathProvider::class),
            self::createStub(Mp4StreamCopy::class),
            self::createStub(FfprobeClient::class),
            new ResultHandler(new SpyLogger()),
            new SpyLogger(),
        );

        self::assertSame([true, false, false, 2], [$rewriter->hasDoviRpuFilter(), $rewriter->hasDoviRpuFilter(), $rewriter->hasDoviRpuFilter(), $asked]);
    }
}
