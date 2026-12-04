<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Utils;

use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class RemuxProcessorResolverTest extends TestCase
{
    /** @var MkvMergeProcessor&MockObject */
    private MkvMergeProcessor $mkvMerge;

    /** @var FfmpegProcessor&MockObject */
    private FfmpegProcessor $ffmpeg;


    private RemuxProcessorResolver $resolver;

    protected function setUp(): void
    {
        $this->mkvMerge = $this->createMock(MkvMergeProcessor::class);
        $this->ffmpeg = $this->createMock(FfmpegProcessor::class);
        $this->resolver = new RemuxProcessorResolver($this->mkvMerge, $this->ffmpeg);
    }

    // resolvePrimaryProcessor

    public function testResolvePrimaryReturnsMkvMergeForMkv(): void
    {
        $item = $this->createTaskRunFile('mkv');
        $result = $this->resolver->resolvePrimaryProcessor($item);
        $this->assertSame($this->mkvMerge, $result);
    }

    public function testResolvePrimaryReturnsFfmpegForMp4(): void
    {
        $item = $this->createTaskRunFile('mp4');
        $result = $this->resolver->resolvePrimaryProcessor($item);
        $this->assertSame($this->ffmpeg, $result);
    }

    public function testResolvePrimaryReturnsFfmpegForMov(): void
    {
        $item = $this->createTaskRunFile('mov');
        $result = $this->resolver->resolvePrimaryProcessor($item);
        $this->assertSame($this->ffmpeg, $result);
    }

    public function testResolvePrimaryIsCaseInsensitive(): void
    {
        $item = $this->createTaskRunFile('MKV');
        $result = $this->resolver->resolvePrimaryProcessor($item);
        $this->assertSame($this->mkvMerge, $result);
    }

    // resolveProcessorChain

    public function testResolveChainForMkvPutsMkvMergeFirst(): void
    {
        $item = $this->createTaskRunFile('mkv');
        $chain = $this->resolver->resolveProcessorChain($item);

        $this->assertCount(2, $chain);
        $this->assertSame($this->mkvMerge, $chain[0]['processor']);
        $this->assertSame('mkvmerge', $chain[0]['name']);
        $this->assertSame($this->ffmpeg, $chain[1]['processor']);
        $this->assertSame('ffmpeg', $chain[1]['name']);
    }

    /** mkvmerge writes only Matroska, so an MP4 never falls back to it. */
    public function testResolveChainForNonMkvHasFfmpegAlone(): void
    {
        $item = $this->createTaskRunFile('mp4');
        $chain = $this->resolver->resolveProcessorChain($item);

        $this->assertCount(1, $chain);
        $this->assertSame($this->ffmpeg, $chain[0]['processor']);
        $this->assertSame('ffmpeg', $chain[0]['name']);
    }

    /** A conversion left on the FFmpeg singleton by an earlier task never reaches a remux. */
    public function testResolvePrimaryResetsFfmpegToKeepTheContainer(): void
    {
        $this->ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);

        $this->resolver->resolvePrimaryProcessor($this->createTaskRunFile('mp4'));
    }

    public function testResolveChainResetsFfmpegToKeepTheContainer(): void
    {
        $this->ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpeg->expects($this->once())->method('setForcedOutputContainer')->with(null);

        $this->resolver->resolveProcessorChain($this->createTaskRunFile('mkv'));
    }

    // resolveTempFile

    public function testResolveTempFileUsesFfmpegTempFileForFfmpegProcessor(): void
    {
        $this->ffmpeg->expects($this->once())->method('getTempFile')->willReturn('/tmp/ffmpeg_out.mp4');

        $this->assertSame('/tmp/ffmpeg_out.mp4', $this->resolver->resolveTempFile($this->ffmpeg));
    }

    /**
     *  ASKED, not recomputed. This half used to rebuild the path from the source name,
     * which worked only because the name was a pure function of it; an output temp now
     * carries a random suffix, so the processor that claimed it is the only thing that
     * knows where it is.
     */
    public function testResolveTempFileAsksTheMkvMergeProcessorForThePathItClaimed(): void
    {
        $this->mkvMerge->expects($this->once())->method('getTempFile')->willReturn('/tmp/mkv_out.mkv');

        $this->assertSame('/tmp/mkv_out.mkv', $this->resolver->resolveTempFile($this->mkvMerge));
    }

    // cleanupAll

    public function testCleanupAllCallsCleanupOnBothProcessors(): void
    {
        $this->mkvMerge->expects($this->once())->method('cleanup');
        $this->ffmpeg->expects($this->once())->method('cleanup');

        $this->resolver->cleanupAll();
    }

    // Helpers

    /**
     * @return TaskRunFile&MockObject
     */
    private function createTaskRunFile(string $extension): TaskRunFile
    {
        /** @var TaskRunFile&MockObject $item */
        $item = self::createStub(TaskRunFile::class);
        $item->method('getExtension')->willReturn($extension);
        $item->method('getRealPath')->willReturn('/media/video.' . $extension);
        return $item;
    }
}
