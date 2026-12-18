<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use App\Core\Files\FittedFileName;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * A VobSub track of a container other than MKV is copied alone into a temp MKV beside the track's
 * `.idx` file, which mkvextract writes from it, and the MKV is deleted whether the read succeeds or
 * fails. The track's own temp name is already fitted to the longest name a file system takes, so the
 * temp MKV's name must fit too.
 */
final class PictureSubtitleExtractorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    /** @var list<list<string>> */
    private array $argvs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->createTemporaryDirectory('picture-extract');
    }

    public function testTheTempMkvOfATrackWithTheLongestNameFitsAndIsDeleted(): void
    {
        $stem = str_repeat('長', 100);
        $idx = $this->dir . '/' . FittedFileName::fit('.', $stem, '_track3_[und].idx');
        self::assertSame(255, strlen(basename($idx)));

        $result = $this->extractor(mkvextractSucceeds: true)->extract(new TaskRunFile($this->dir . '/' . $stem . '.mp4'), new SubtitleTrackCollection([$this->vobSub($idx)]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $mkv = (string) end($this->argvs[0]);
        self::assertLessThanOrEqual(255, strlen(basename($mkv)), 'The temp MKV is named within the limit of a file name.');
        self::assertSame(dirname($idx), dirname($mkv));
        self::assertFileDoesNotExist($mkv);
    }

    public function testTheTempMkvIsDeletedWhenMkvextractFails(): void
    {
        $idx = $this->dir . '/.Film_track3_[und].idx';

        $result = $this->extractor(mkvextractSucceeds: false)->extract(new TaskRunFile($this->dir . '/Film.mp4'), new SubtitleTrackCollection([$this->vobSub($idx)]));

        self::assertTrue($result->isFailure());
        self::assertSame([], glob($this->dir . '/*.mkv') ?: [], 'No temp MKV is left.');
    }

    /**
     * A run's row prints the failure and each cause under it, so a tool's own message is said once,
     * by its cause, and not again inside the line that names the step.
     */
    public function testATempMkvThatCannotBeWrittenSaysFfmpegsMessageOnce(): void
    {
        $idx = $this->dir . '/.Film_track3_[und].idx';

        $result = $this->extractor(mkvextractSucceeds: true, ffmpegFailure: 'No space left on device')->extract(new TaskRunFile($this->dir . '/Film.mp4'), new SubtitleTrackCollection([$this->vobSub($idx)]));

        $lines = [];
        for ($at = $result; $at !== null; $at = $at->getCause()) {
            $lines[] = $at->getMessage();
        }
        self::assertTrue($result->isFailure());
        self::assertSame(1, substr_count(implode("\n", $lines), 'No space left on device'), implode("\n", $lines));
        self::assertContains('FFmpeg could not copy the VobSub track into an MKV', $lines);
        self::assertSame([], glob($this->dir . '/*.mkv') ?: [], 'No temp MKV is left.');
    }

    private function vobSub(string $idx): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId(0);
        $track->setCodecId('dvd_subtitle');
        $track->setExtension('idx');
        $track->setSubtitleFile((new TaskRunFileFactory())->createSubtitleFile($idx));

        return $track;
    }

    private function extractor(bool $mkvextractSucceeds, ?string $ffmpegFailure = null): PictureSubtitleExtractor
    {
        $logger = new SpyLogger();
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($mkvextractSucceeds, $ffmpegFailure): Result {
            $argv = $command->argv();
            $this->argvs[] = $argv;
            if (in_array('matroska', $argv, true)) {
                $out = $argv[array_key_last($argv)];
                if ($ffmpegFailure !== null) {
                    file_put_contents($out, 'PART');

                    return Result::commandFailure($ffmpegFailure);
                }
                // A name past the file system's limit cannot be written, as FFmpeg finds.
                if (strlen(basename($out)) > 255) {
                    return Result::commandFailure('File name too long');
                }
                file_put_contents($out, 'MKV');

                return Result::success();
            }

            return $mkvextractSucceeds ? Result::success() : Result::commandFailure('mkvextract failed');
        });
        $runner->method('output')->willReturn('');

        return new PictureSubtitleExtractor(
            self::createStub(SubtitleExtractorUsingMkvMerge::class),
            self::createStub(SubtitleExtractorUsingFfmpeg::class),
            $runner,
            ToolPaths::offPath(),
            new TaskRunFileFactory(),
            self::createStub(SubtitleHelper::class),
            new ResultHandler($logger),
        );
    }
}
