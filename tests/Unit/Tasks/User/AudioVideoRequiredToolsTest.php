<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User;

use App\Core\Process\ExternalTool;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Audio\FixAudioDelay;
use App\Tasks\User\Audio\FixIncompatibleAac;
use App\Tasks\User\Check\CheckVideoTruncation;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Convert\ExtractVideo;
use App\Tasks\User\Find\FindAudioStartOffsets;
use App\Tasks\User\Find\FindVideoStartOffsets;
use App\Tasks\User\Fix\RebuildFrameCountMetadata;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\FixAssSubtitlePlayback;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A task refuses to start without a tool only when no file it can take works without that tool.
 *
 * Such a task declares the tool in `requiredTools`. A task with a file that works without it,
 * such as one with nothing to fix or one read from a stored reading, names the tool in
 * `toolsFor` instead, and a file that needs the missing tool is skipped with a reason.
 */
final class AudioVideoRequiredToolsTest extends TestCase
{
    /** @return iterable<string, array{class-string, list<ExternalTool>}> */
    public static function refusingTasks(): iterable
    {
        yield 'Join Video Parts joins every planned group with MKVToolNix and reads with FFprobe and MediaInfo' => [
            JoinVideoParts::class,
            [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MkvPropEdit, ExternalTool::Ffprobe, ExternalTool::MediaInfo],
        ];
        yield 'Convert to MKV remuxes every file it takes with mkvmerge' => [ConvertToMkv::class, [ExternalTool::MkvMerge, ExternalTool::Ffprobe, ExternalTool::MediaInfo]];
        yield 'Convert to MP4 remuxes every file it takes with FFmpeg and reads the output with MediaInfo' => [
            ConvertToMp4::class,
            [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ];
        yield 'Check Video Truncation decodes every file with FFmpeg' => [CheckVideoTruncation::class, [ExternalTool::Ffmpeg]];
    }

    /**
     * @param class-string $class
     * @param list<ExternalTool> $tools
     */
    #[DataProvider('refusingTasks')]
    public function testATaskNoFileOfWhichWorksWithoutAToolRequiresIt(string $class, array $tools): void
    {
        self::assertSame($tools, self::task($class)->requiredTools);
    }

    /** @return iterable<string, array{class-string, ExternalTool}> */
    public static function runningTasks(): iterable
    {
        yield 'Fix Audio Sync Delay leaves a file with no delay alone' => [FixAudioDelay::class, ExternalTool::Ffmpeg];
        yield 'Fix AAC 5.1 Channel Layout leaves a file with no six-channel AAC alone' => [FixIncompatibleAac::class, ExternalTool::Ffmpeg];
        yield 'Fix ASS Black Screen rules files out from the library' => [FixAssSubtitlePlayback::class, ExternalTool::Ffprobe];
        yield 'Rebuild Frame Count Metadata leaves a file with a frame count alone' => [RebuildFrameCountMetadata::class, ExternalTool::MkvMerge];
        yield 'Split Multi-Episode Files leaves a file of one episode alone' => [SplitMultiEpisodeFile::class, ExternalTool::Ffmpeg];
        yield 'Extract Audio leaves a file with no track selected alone' => [ExtractAudio::class, ExternalTool::MkvMerge];
        yield 'Extract Video leaves a file with no track selected alone' => [ExtractVideo::class, ExternalTool::MkvMerge];
        yield 'Find Audio Start Offsets reads a stored mkvmerge reading' => [FindAudioStartOffsets::class, ExternalTool::MkvMerge];
        yield 'Find Video Start Offsets reads a stored mkvmerge reading' => [FindVideoStartOffsets::class, ExternalTool::MkvMerge];
    }

    /** @param class-string $class */
    #[DataProvider('runningTasks')]
    public function testATaskWithAFileThatWorksWithoutAToolNamesItForSomeFiles(string $class, ExternalTool $tool): void
    {
        $task = self::task($class);

        self::assertNotContains($tool, $task->requiredTools);
        self::assertContains($tool, array_merge(...array_values($task->toolsFor)));
    }

    /** @param class-string $class */
    private static function task(string $class): Task
    {
        $attributes = (new \ReflectionClass($class))->getAttributes(Task::class);
        self::assertCount(1, $attributes);

        return $attributes[0]->newInstance();
    }
}
