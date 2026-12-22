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

        self::assertSame($withoutChapters, (new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages()))->prepare($command, 'a.mp4', 'mp4', [2 => 'Signs'])->getValue());
    }

    public function testAChapterReadThatFailsStopsTheCopy(): void
    {
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturn(Result::commandFailure('No chapters'));
        $chapters->method('exclusions')->willReturn(Result::commandFailure('No chapters'));
        $titles = $this->createMock(Mp4TrackTitles::class);
        $titles->expects(self::never())->method('prepare');
        $copy = new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages());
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

        $prepared = (new Mp4StreamCopy($chapters, $titles, self::unchangedLanguages()))->prepareSplit(CommandLine::create('ffmpeg')->with('-i', 'a.mp4', '-map', '0', 'part_%03d.mp4'), 'a.mp4', 'mp4');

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
        $copy = new Mp4StreamCopy($chapters, $titles, $languages);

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

        $prepared = (new Mp4StreamCopy($chapters, $titles, $languages))->prepareSplit($command, 'a.mov', 'mov');

        self::assertTrue($prepared->isFailure());
        self::assertSame(MovLanguageRefusal::NotHeld, $prepared->getFailureReason());
    }

    private static function unchangedLanguages(): Mp4TrackLanguages
    {
        $languages = self::createStub(Mp4TrackLanguages::class);
        $languages->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));

        return $languages;
    }
}
