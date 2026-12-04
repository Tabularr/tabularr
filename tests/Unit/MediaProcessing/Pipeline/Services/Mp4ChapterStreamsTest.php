<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Verifies chapter detection, probe failures and preservation of unrelated data streams. */
final class Mp4ChapterStreamsTest extends TestCase
{
    /** @param list<array<string, mixed>> $streams */
    private function owner(array $streams): Mp4ChapterStreams
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray($streams));
        return new Mp4ChapterStreams($probe, new ResultHandler(new SpyLogger()));
    }

    /** @return iterable<string, array{string}> */
    public static function containers(): iterable
    {
        foreach (['mp4', 'M4V', 'mov'] as $container) {
            yield $container => [$container];
        }
    }

    #[DataProvider('containers')]
    public function testRebuildsOnlyChapterTextAfterExistingMaps(string $container): void
    {
        $owner = $this->owner([
            ['index' => 4, 'codec_type' => 'data', 'codec_name' => 'bin_data', 'codec_tag_string' => 'text'],
            ['index' => 5, 'codec_type' => 'data', 'codec_name' => 'unknown', 'codec_tag_string' => 'tmcd'],
            ['index' => 6, 'codec_type' => 'data', 'codec_name' => 'bin_data', 'codec_tag_string' => 'gpmd'],
            ['index' => 7, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'codec_tag_string' => 'tx3g'],
        ]);
        $command = CommandLine::create('ffmpeg')->with('-i', 'source', '-map', '0', '-map', '-0:2', '-c', 'copy', 'output');
        $prepared = $owner->prepare($command, 'source', $container);
        self::assertTrue($prepared->isSuccess());
        self::assertSame([
            'ffmpeg', '-i', 'source', '-map', '0', '-map', '-0:2', '-c', 'copy',
            '-map', '-0:4?', '-map_chapters', '0', 'output',
        ], $prepared->getValue()->argv());
    }

    public function testNoChaptersKeepsTheOriginalCommand(): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', 'source', '-map', '0', '-c', 'copy', 'output');
        $prepared = $this->owner([['index' => 0, 'codec_type' => 'video']])->prepare($command, 'source', 'mp4');
        self::assertTrue($prepared->isSuccess());
        self::assertSame($command, $prepared->getValue());
    }

    public function testMkvOutputNeverProbesOrChangesTheCommand(): void
    {
        $probe = $this->createMock(FfprobeClient::class);
        $probe->expects(self::never())->method('streamData');
        $owner = new Mp4ChapterStreams($probe, new ResultHandler(new SpyLogger()));
        $command = CommandLine::create('ffmpeg')->with('-map', '0', 'output.mkv');
        $prepared = $owner->prepare($command, 'source.mp4', 'mkv');
        self::assertTrue($prepared->isSuccess());
        self::assertSame($command, $prepared->getValue());
    }

    public function testAProbeFailureStopsCommandPreparation(): void
    {
        $probe = $this->createMock(FfprobeClient::class);
        $probe->expects(self::once())->method('streamData')->with('source', true)
            ->willReturn(Result::commandFailure('Probe failed'));
        $owner = new Mp4ChapterStreams($probe, new ResultHandler(new SpyLogger()));
        self::assertTrue($owner->copyArguments('source', 'mov')->isFailure());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidIndexes(): iterable
    {
        yield 'missing' => [null];
        yield 'negative' => [-1];
        yield 'invalid' => ['invalid'];
    }

    #[DataProvider('invalidIndexes')]
    public function testRefusesAChapterWithoutAStreamIndex(mixed $index): void
    {
        $result = $this->owner([['index' => $index, 'codec_type' => 'data', 'codec_name' => 'bin_data', 'codec_tag_string' => 'text']])
            ->copyArguments('source', 'mp4');
        self::assertTrue($result->isInvalidMetadataFailure());
    }

    public function testOtherTextAndDataStreamsKeepTheirArguments(): void
    {
        $owner = $this->owner([
            ['index' => 0, 'codec_type' => 'data', 'codec_name' => 'bin_data', 'codec_tag_string' => 'tmcd'],
            ['index' => 1, 'codec_type' => 'data', 'codec_name' => 'unknown', 'codec_tag_string' => 'text'],
            ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'bin_data', 'codec_tag_string' => 'text'],
        ]);
        $result = $owner->copyArguments('source', 'm4v');
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }
}
