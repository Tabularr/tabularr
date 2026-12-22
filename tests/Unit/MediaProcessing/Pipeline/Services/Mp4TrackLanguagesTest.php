<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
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
    public function testACopyThatNeedsNothingIsNotProbed(string $source, string $container): void
    {
        $probe = $this->createMock(FfprobeClient::class);
        $probe->expects(self::never())->method('streamData');
        $command = self::command('0');

        self::assertSame($command, (new Mp4TrackLanguages(new LanguageUtils(), $probe))->prepare($command, $source, $container)->getValue());
    }

    /**
     * A copy into a MOV sets each language by the code of QuickTime's own table, because FFmpeg's
     * MOV muxer writes any other code as no language. A MOV that another program wrote can hold
     * `deu`, which FFmpeg reads as it is, so a track the copy leaves as it is keeps German as `ger`.
     * A code the table already holds needs nothing.
     */
    public function testACopyIntoAMovSetsEachLanguageByTheCodeOfQuickTimesTable(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray([
            ['index' => 0, 'codec_type' => 'video', 'tags' => ['language' => 'und']],
            ['index' => 1, 'codec_type' => 'audio', 'tags' => ['language' => 'deu']],
            ['index' => 2, 'codec_type' => 'audio', 'tags' => ['language' => 'ger']],
            ['index' => 3, 'codec_type' => 'audio', 'tags' => ['language' => 'zho']],
            ['index' => 4, 'codec_type' => 'subtitle', 'tags' => ['language' => 'eng']],
        ]));
        $command = CommandLine::create('ffmpeg')->with('-i', '/media/a.mov', '-map', '0', 'out.mov');

        $prepared = (new Mp4TrackLanguages(new LanguageUtils(), $probe))->prepare($command, '/media/a.mov', 'mov');

        self::assertTrue($prepared->isSuccess());
        self::assertSame(
            ['ffmpeg', '-i', '/media/a.mov', '-metadata:s:1', 'language=ger', '-metadata:s:3', 'language=chi', '-map', '0', 'out.mov'],
            $prepared->getValue()->argv(),
        );
    }

    /**
     * A language QuickTime's table does not hold has no code a MOV keeps, and FFmpeg would write
     * the track with no language, so a copy into a MOV that keeps such a track refuses, naming the
     * language, with a reason the batch reads to skip the file. A track the copy leaves out, or
     * whose language the command sets itself, loses nothing.
     */
    #[TestWith(['fil', 'the language code "fil"'])]
    #[TestWith(['zul', 'the language Zulu'])]
    public function testACopyIntoAMovThatWouldLoseALanguageRefuses(string $code, string $named): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::successWithArray([
            ['index' => 0, 'codec_type' => 'video', 'tags' => ['language' => 'und']],
            ['index' => 1, 'codec_type' => 'audio', 'tags' => ['language' => 'eng']],
            ['index' => 2, 'codec_type' => 'audio', 'tags' => ['language' => $code]],
        ]));
        $languages = new Mp4TrackLanguages(new LanguageUtils(), $probe);
        $copy = static fn(string ...$arguments): Result => $languages->prepare(CommandLine::create('ffmpeg')->with('-i', '/media/a.mov', ...$arguments)->with('out.mov'), '/media/a.mov', 'mov');

        $refused = $copy('-map', '0');
        self::assertSame(
            [true, 'A MOV file cannot hold ' . $named . '. Convert this video to MKV first', \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld],
            [$refused->isFailure(), $refused->getMessage(), $refused->getFailureReason()],
        );
        self::assertTrue($copy('-map', '0', '-map', '-0:a:1')->isSuccess(), 'A copy that leaves the track out loses nothing.');
        self::assertTrue($copy('-map', '0', '-metadata:s:2', 'language=eng')->isSuccess(), 'A copy that sets the track\'s language loses nothing.');
        self::assertTrue($languages->prepare(CommandLine::create('ffmpeg')->with('-i', '/media/a.mov', '-map', '0', 'out.mkv'), '/media/a.mov', 'mkv')->isSuccess(), 'An MKV holds every language.');
    }

    /**
     * A writer that knows each track's language asks the same question of a MOV without a probe, and a
     * track with no language or `und`, or a copy into another container, loses nothing.
     */
    public function testTheLanguagesOfAMovAreAskedWithoutAProbe(): void
    {
        $probe = $this->createMock(FfprobeClient::class);
        $probe->expects($this->never())->method('streamData');
        $languages = new Mp4TrackLanguages(new LanguageUtils(), $probe);

        $refused = $languages->checkTheLanguages('MOV', ['und', 'eng', '', 'fil']);

        self::assertTrue($refused->isFailure());
        self::assertSame(MovLanguageRefusal::NotHeld, $refused->getFailureReason());
        self::assertSame('A MOV file cannot hold the language code "fil". Convert this video to MKV first', $refused->getMessage());
        self::assertSame(LogLevel::Info, $refused->getLogLevel());
        self::assertTrue($languages->checkTheLanguages('mov', ['und', 'eng', 'ger', ''])->isSuccess());
        self::assertTrue($languages->checkTheLanguages('mp4', ['fil'])->isSuccess());
        self::assertTrue($languages->checkTheLanguages('mkv', ['fil'])->isSuccess());
    }

    public function testAProbeThatFailsStopsTheCopy(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturn(Result::commandFailure('No tracks'));

        self::assertTrue((new Mp4TrackLanguages(new LanguageUtils(), $probe))->prepare(self::command('0'), '/media/a.mkv', 'mp4')->isFailure());
    }
}
