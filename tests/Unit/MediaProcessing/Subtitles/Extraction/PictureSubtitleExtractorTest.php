<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use App\Core\Files\FittedFileName;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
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

    /** @var list<string> */
    private array $recorded = [];

    /** @var list<string> */
    private array $released = [];

    private float $free = 1e12;

    private SpyLogger $logger;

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

    /**
     * The temp folder is asked for the room the copies need before any tool runs, a VobSub track of
     * an MP4 twice its stream size, because its temp MKV stays while mkvextract writes its files, so
     * a full temp disk is refused with the sentence every output gives, which names the folder.
     */
    public function testAFullTempDiskIsRefusedBeforeTheCopyWithTheSentenceThatNamesItsFolder(): void
    {
        $this->free = 60_000_000.0;
        $track = $this->vobSub($this->dir . '/.Film_track3_[und].idx');
        $track->setNumberOfBytes('43000000');

        $result = $this->extractor(mkvextractSucceeds: true)->extract(new TaskRunFile($this->dir . '/Film.mp4'), new SubtitleTrackCollection([$track]));

        self::assertTrue($result->isFailure());
        self::assertSame([], $this->argvs, 'No tool ran.');
        $refusal = (string) $result->getCause()?->getMessage();
        self::assertStringStartsWith('The disk of ' . $this->dir, str_replace('\\', '/', $refusal));
        self::assertStringContainsString('has 57 MB free, less than the 82 MB the copy of the image-based subtitles of', $refusal);
    }

    /** A DVB track of a known stream size that fits is copied. */
    public function testADvbTrackThatFitsIsCopied(): void
    {
        $this->free = 400_000_000.0;
        $track = $this->vobSub($this->dir . '/.Film_track2_[eng].sup');
        $track->setCodecId('S_DVBSUB');
        $track->setExtension('ts');
        $track->setNumberOfBytes('43000000');

        $result = $this->extractor(mkvextractSucceeds: true)->extract(new TaskRunFile($this->dir . '/Film.ts'), new SubtitleTrackCollection([$track]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('.Film_track2_[eng].ts', basename((string) end($this->argvs[0])));
    }

    /**
     * Every file the copy writes into the temp folder is recorded as the run's before the tool
     * writes it, so a run that is stopped has it deleted at once, and the temp MKV's record is
     * released once the MKV is deleted.
     */
    public function testTheCopiesAreRecordedAsTheRunsTempsSoAStopDeletesThem(): void
    {
        $idx = $this->dir . '/.Film_track3_[und].idx';
        $extractor = $this->extractor(mkvextractSucceeds: true);

        $result = $extractor->extract(new TaskRunFile($this->dir . '/Film.mp4'), new SubtitleTrackCollection([$this->vobSub($idx)]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['.Film_track3_[und].idx', '.Film_track3_[und].sub', '.Film_track3_[und].remux.mkv'], $this->recorded);
        self::assertSame(['.Film_track3_[und].remux.mkv'], $this->released);

        $extractor->release(new SubtitleTrackCollection([$this->vobSub($idx)]));
        self::assertSame(['.Film_track3_[und].remux.mkv', '.Film_track3_[und].idx', '.Film_track3_[und].sub'], $this->released);
    }

    /** Both reads of a VobSub track of an MP4 go through the reader, whose log lines say which tool reads and why. */
    public function testAVobSubTrackOfAnMp4IsReadThroughTheReader(): void
    {
        $result = $this->extractor(mkvextractSucceeds: true)->extract(new TaskRunFile($this->dir . '/Film.mp4'), new SubtitleTrackCollection([$this->vobSub($this->dir . '/.Film_track3_[und].idx')]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $lines = implode("\n", array_map(static fn(array $entry): string => is_string($entry['message']) ? $entry['message'] : '', $this->logger->entries));
        self::assertStringContainsString('Film.mp4 with ffmpeg over the whole file, because FFmpeg writes no VobSub file.', $lines);
        self::assertStringContainsString('remux.mkv with mkvextract over the whole file, because', $lines);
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

    /** An output temp provider that notes each file recorded as the run's and each record released. */
    private function temps(): OutputTempPathProvider
    {
        $temps = self::createStub(OutputTempPathProvider::class);
        $temps->method('recordWritten')->willReturnCallback(function (string $path, string $source): void {
            $this->recorded[] = basename($path);
        });
        $temps->method('release')->willReturnCallback(function (string $path): void {
            $this->released[] = basename($path);
        });

        return $temps;
    }

    private function extractor(bool $mkvextractSucceeds, ?string $ffmpegFailure = null): PictureSubtitleExtractor
    {
        $logger = $this->logger = new SpyLogger();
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
            EmbeddedSubtitleReaderFactory::with($runner, $logger),
            new TaskRunFileFactory(),
            self::createStub(SubtitleHelper::class),
            new ResultHandler($logger),
            $this->temps(),
            new OutputRoom(fn(string $folder): float => $this->free),
        );
    }
}
