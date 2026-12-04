<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** A copy into an MP4 sets each language FFmpeg would write as none. */
final class Mp4TrackLanguagesTest extends TestCase
{
    private const array STREAMS = [
        ['index' => 0, 'codec_type' => 'video', 'tags' => ['language' => 'und']],
        ['index' => 1, 'codec_type' => 'audio', 'tags' => ['language' => 'eng']],
        ['index' => 2, 'codec_type' => 'audio', 'tags' => ['language' => 'ja']],
        ['index' => 3, 'codec_type' => 'audio', 'tags' => ['language' => 'xx']],
        ['index' => 4, 'codec_type' => 'audio'],
        ['index' => 5, 'codec_type' => 'subtitle', 'tags' => ['language' => 'pt-BR']],
    ];

    private function languages(): Mp4TrackLanguages
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray(self::STREAMS));

        return new Mp4TrackLanguages(new LanguageUtils(), $probe);
    }

    private static function command(string ...$maps): CommandLine
    {
        $command = CommandLine::create('ffmpeg')->with('-i', '/media/a.mkv');
        foreach ($maps as $map) {
            $command = $command->with('-map', $map);
        }

        return $command->with('out.mp4');
    }

    public function testEachLanguageOfAnotherFormIsSetOnItsOutputTrack(): void
    {
        $prepared = $this->languages()->prepare(self::command('0:v?', '0:a:1', '0:a:2', '0:s:0'), '/media/a.mkv', 'mp4');

        self::assertTrue($prepared->isSuccess());
        self::assertSame(
            ['ffmpeg', '-i', '/media/a.mkv', '-metadata:s:1', 'language=jpn', '-metadata:s:3', 'language=por', '-map', '0:v?', '-map', '0:a:1', '-map', '0:a:2', '-map', '0:s:0', 'out.mp4'],
            $prepared->getValue()->argv(),
        );
    }

    /** An MP4 already holds three letters, and no other container asks for them. */
    #[TestWith(['/media/a.mp4', 'mp4'])]
    #[TestWith(['/media/a.mov', 'mp4'])]
    #[TestWith(['/media/a.mkv', 'mkv'])]
    #[TestWith(['/media/a.mkv', 'mov'])]
    public function testACopyThatNeedsNothingIsNotProbed(string $source, string $container): void
    {
        $probe = $this->createMock(FfprobeClient::class);
        $probe->expects(self::never())->method('streamData');
        $command = self::command('0');

        self::assertSame($command, (new Mp4TrackLanguages(new LanguageUtils(), $probe))->prepare($command, $source, $container)->getValue());
    }

    public function testAProbeThatFailsStopsTheCopy(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::commandFailure('No tracks'));

        self::assertTrue((new Mp4TrackLanguages(new LanguageUtils(), $probe))->prepare(self::command('0'), '/media/a.mkv', 'mp4')->isFailure());
    }
}
