<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Mp4DolbyVisionFactory;

/** The titles are placed by the streams that are left once the chapter text is out. */
final class Mp4StreamCopyTest extends TestCase
{
    public function testTheTitlesArePlacedAfterTheChaptersAreOut(): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', 'a.mp4', '-map', '0', 'out.mp4');
        $withoutChapters = $command->with('-map', '-0:1?');
        $chapters = $this->createMock(Mp4ChapterStreams::class);
        $chapters->expects(self::once())->method('prepare')->with($command, 'a.mp4', 'mp4')->willReturn(Result::successWithObject($withoutChapters));
        $titles = $this->createMock(Mp4TrackTitles::class);
        $titles->expects(self::once())->method('prepare')->with($withoutChapters, 'a.mp4', 'mp4', [2 => 'Signs'])->willReturn(Result::successWithObject($withoutChapters));

        self::assertSame($withoutChapters, (new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages(), Mp4DolbyVisionFactory::reading(), Mp4DolbyVisionFactory::finisher()))->prepare($command, 'a.mp4', 'mp4', [2 => 'Signs'])->getValue());
    }

    public function testAChapterReadThatFailsStopsTheCopy(): void
    {
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturn(Result::commandFailure('No chapters'));
        $chapters->method('exclusions')->willReturn(Result::commandFailure('No chapters'));
        $titles = $this->createMock(Mp4TrackTitles::class);
        $titles->expects(self::never())->method('prepare');
        $copy = new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages(), Mp4DolbyVisionFactory::reading(), Mp4DolbyVisionFactory::finisher());
        $command = CommandLine::create('ffmpeg')->with('-i', 'a.mp4', 'out.mp4');

        self::assertTrue($copy->prepare($command, 'a.mp4', 'mp4')->isFailure());
        self::assertTrue($copy->prepareSplit($command, 'a.mp4', 'mp4')->isFailure());
    }

    public function testASplitLeavesTheChapterTextOutBeforeItsOutput(): void
    {
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('exclusions')->willReturn(Result::successWithArray(['-map', '-0:4?']));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));

        $prepared = (new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages(), Mp4DolbyVisionFactory::reading(), Mp4DolbyVisionFactory::finisher()))->prepareSplit(CommandLine::create('ffmpeg')->with('-i', 'a.mp4', '-map', '0', 'part_%03d.mp4'), 'a.mp4', 'mp4');

        self::assertTrue($prepared->isSuccess());
        self::assertSame(['ffmpeg', '-i', 'a.mp4', '-map', '0', '-map', '-0:4?', 'part_%03d.mp4'], $prepared->getValue()->argv());
    }

    /** The languages are set last, after the titles, on a copy and on each part of a split. */
    public function testTheLanguagesAreSetLastOnACopyAndOnASplit(): void
    {
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $chapters->method('exclusions')->willReturn(Result::successWithArray([]));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command->with('titled')));
        $languages = $this->createMock(Mp4TrackLanguages::class);
        $languages->expects(self::exactly(2))->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command->with('spoken')));
        $copy = new Mp4StreamCopy($chapters, $titles, $languages, Mp4DolbyVisionFactory::reading(), Mp4DolbyVisionFactory::finisher());

        self::assertSame(['ffmpeg', 'titled', 'spoken'], $copy->prepare(CommandLine::create('ffmpeg'), 'a.mkv', 'mp4')->getValue()->argv());
        self::assertSame(['ffmpeg', 'out', 'titled', 'spoken'], $copy->prepareSplit(CommandLine::create('ffmpeg')->with('out'), 'a.mkv', 'mkv')->getValue()->argv());
    }

    /**
     * A part of a split MOV keeps its languages as every other copy does, so a part that would lose
     * one QuickTime's table lacks refuses with the reason rather than lose it.
     */
    public function testASplitAsksTheLanguagesOfItsPartsAsEveryCopyDoes(): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', 'a.mov', '-map', '0', 'part_%03d.mov');
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('exclusions')->willReturn(Result::successWithArray([]));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $languages = $this->createMock(Mp4TrackLanguages::class);
        $languages->expects(self::once())->method('prepare')->with($command, 'a.mov', 'mov')
            ->willReturn(Result::invalidArgumentFailure(MovLanguageRefusal::sentence('the language code "fil"'), LogLevel::Info, MovLanguageRefusal::NotHeld));

        $prepared = (new Mp4StreamCopy($chapters, $titles, $languages, Mp4DolbyVisionFactory::reading(), Mp4DolbyVisionFactory::finisher()))->prepareSplit($command, 'a.mov', 'mov');

        self::assertTrue($prepared->isFailure());
        self::assertSame(MovLanguageRefusal::NotHeld, $prepared->getFailureReason());
    }

    private static function unchangedLanguages(): Mp4TrackLanguages
    {
        $languages = self::createStub(Mp4TrackLanguages::class);
        $languages->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));

        return $languages;
    }

    /**
     * FFmpeg writes the Dolby Vision record into an MP4 or an M4V only when told to, so a copy and
     * each part of a split of a Dolby Vision file say so, and a copy into another container and a
     * command that says so itself come back as they were.
     */
    public function testTheDolbyVisionRecordIsKeptInACopyAndInEachPartOfASplit(): void
    {
        $unchanged = static fn(CommandLine $command): Result => Result::successWithObject($command);
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturnCallback($unchanged);
        $chapters->method('exclusions')->willReturn(Result::successWithArray([]));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback($unchanged);
        $copy = new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages(), Mp4DolbyVisionFactory::reading(Mp4DolbyVisionFactory::DOLBY_VISION_STREAMS), Mp4DolbyVisionFactory::finisher());
        $command = CommandLine::create('ffmpeg')->with('-i', 'a.mkv', '-map', '0', 'out');
        $kept = ['ffmpeg', '-i', 'a.mkv', '-strict', 'unofficial', '-map', '0', 'out'];

        foreach (['mp4', 'M4V'] as $container) {
            self::assertSame($kept, $copy->prepare($command, 'a.mkv', $container)->getValue()->argv());
            self::assertSame($kept, $copy->prepareSplit($command, 'a.mkv', $container)->getValue()->argv());
            // The segment muxer hands the muxer of each part only the options named for it.
            self::assertSame(
                ['ffmpeg', '-i', 'a.mp4', '-segment_format_options', 'strict=unofficial', '-f', 'segment', 'part_%03d'],
                $copy->prepareSplit(CommandLine::create('ffmpeg')->with('-i', 'a.mp4', '-f', 'segment', 'part_%03d'), 'a.mp4', $container)->getValue()->argv(),
            );
        }
        self::assertSame($command->argv(), $copy->prepare($command, 'a.mkv', 'mkv')->getValue()->argv());
        self::assertSame($kept, $copy->prepare($copy->prepare($command, 'a.mkv', 'mp4')->getValue(), 'a.mkv', 'mp4')->getValue()->argv());

        $plain = new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages(), Mp4DolbyVisionFactory::reading([['index' => 0, 'codec_type' => 'video']]), Mp4DolbyVisionFactory::finisher());
        self::assertSame($command->argv(), $plain->prepare($command, 'a.mkv', 'mp4')->getValue()->argv());
    }

    /**
     * A later part of a split starts at another timecode than the one the video carries, so a MOV with a
     * timecode is split by the MOV writer, while a copy of the whole file is written by the MP4 one.
     */
    public function testAMovWithATimecodeIsWrittenAsAnMp4WholeAndNotInParts(): void
    {
        $timecode = ['tags' => ['timecode' => '01:00:00:00']];
        $streams = [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc', 'codec_tag_string' => 'hvc1', 'side_data_list' => [['side_data_type' => 'DOVI configuration record', 'dv_profile' => 8]]] + $timecode,
            ['index' => 1, 'codec_type' => 'data', 'codec_tag_string' => 'tmcd'] + $timecode,
        ];
        $unchanged = static fn(CommandLine $command): Result => Result::successWithObject($command);
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturnCallback($unchanged);
        $chapters->method('exclusions')->willReturn(Result::successWithArray([]));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback($unchanged);
        $copy = new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages(), Mp4DolbyVisionFactory::reading($streams), Mp4DolbyVisionFactory::finisher());
        $command = CommandLine::create('ffmpeg')->with('-i', 'a.mov', '-map', '0', 'out');

        self::assertContains('mp4', $copy->prepare($command, 'a.mov', 'mov')->getValue()->argv());
        self::assertSame($command->argv(), $copy->prepareSplit($command, 'a.mov', 'mov')->getValue()->argv());
        self::assertSame($command->argv(), $copy->prepare($command, 'a.mov', 'mov', part: true)->getValue()->argv(), 'The second copy of a part is of a part too.');
    }
}
