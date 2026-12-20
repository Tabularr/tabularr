<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\Web\Presenters\Diff\SubtitleCompareDiff;
use App\Web\Services\Files\SubtitleOutputCompareReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\AnswersSourceProbes;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\ToolPaths;

/**
 * The compare of a subtitle track a run wrote and the track it was made from reads each out of
 * the one video in its own format, and diffs their cues.
 */
final class SubtitleOutputCompareReaderTest extends TestCase
{
    use AnswersSourceProbes;

    public function testEachTrackIsReadInItsOwnFormatAndTheirCuesAreDiffed(): void
    {
        $ass = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\i1}Hello{\\i0}\nDialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,There\n";
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nHello\n\n2\n00:00:03,000 --> 00:00:04,000\nThere\n";
        $asked = [];
        $texts = [$ass, $srt];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$asked): Result {
            $asked[] = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$texts): string {
            return (string) array_shift($texts);
        });
        $reader = new SubtitleOutputCompareReader(new SubtitleTrackText($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::sourceProbe()), CueListLoaderFactory::real(), self::createStub(ResultHandler::class));

        $diff = $reader->compare('/media/Movie.mkv', 2, 'ass', 3);

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        self::assertSame(['0:s:2', 'ass'], [$asked[0][array_search('-map', $asked[0], true) + 1], $asked[0][array_search('-f', $asked[0], true) + 1]]);
        self::assertSame(['0:s:3', 'srt'], [$asked[1][array_search('-map', $asked[1], true) + 1], $asked[1][array_search('-f', $asked[1], true) + 1]]);
        self::assertSame([2, 2], [$diff->getValue()->beforeCount, $diff->getValue()->afterCount]);
    }

    /** A rewritten track reads its text before out of the video the run read, and itself in its own format. */
    public function testARewrittenTrackReadsItsTextBeforeOutOfTheVideoTheRunRead(): void
    {
        $ass = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n";
        $asked = [];
        $texts = [$ass, $ass];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$asked): Result {
            $asked[] = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$texts): string {
            return (string) array_shift($texts);
        });
        $reader = new SubtitleOutputCompareReader(new SubtitleTrackText($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::sourceProbe()), CueListLoaderFactory::real(), self::createStub(ResultHandler::class));

        $diff = $reader->compare('/media/.tmp/Movie.mkv', 1, 'ass', 1, 'ass', '/media/Movie.mkv');

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        self::assertSame(['/media/Movie.mkv', '0:s:1', 'ass'], [$asked[0][array_search('-i', $asked[0], true) + 1], $asked[0][array_search('-map', $asked[0], true) + 1], $asked[0][array_search('-f', $asked[0], true) + 1]]);
        self::assertSame(['/media/.tmp/Movie.mkv', '0:s:1', 'ass'], [$asked[1][array_search('-i', $asked[1], true) + 1], $asked[1][array_search('-map', $asked[1], true) + 1], $asked[1][array_search('-f', $asked[1], true) + 1]]);
        self::assertSame([1, 1], [$diff->getValue()->beforeCount, $diff->getValue()->afterCount]);
    }

    /**
     * An ASS time holds hundredths of a second, so an ASS track read on the player's clock of a
     * copy whose clock starts at 599.979 seconds would say 2.52 where the SRT track made from it
     * says 2.521. Both are read on the copy's own clock and moved by the same whole milliseconds,
     * so the cues the two tracks hold at the same time compare as the same, on the player's clock.
     */
    public function testTwoTracksOfACopyWhoseClockStartsFarFromZeroCompareOnThePlayersClockToTheMillisecond(): void
    {
        $ass = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:10:02.50,0:10:05.00,Default,,0,0,0,,Hello\n";
        $srt = "1\n00:10:02,500 --> 00:10:05,000\nHello\n";
        $asked = [];
        $texts = [$ass, $srt];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$asked): Result {
            $asked[] = $command->argv();

            return Result::success();
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$texts): string {
            return (string) array_shift($texts);
        });
        $far = self::sourceProbe('{"format":{"start_time":"599.979000"},"streams":[{"codec_type":"video","codec_name":"h264"}]}');
        $reader = new SubtitleOutputCompareReader(new SubtitleTrackText($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), $far), CueListLoaderFactory::real(), self::createStub(ResultHandler::class));

        $diff = $reader->compare('/media/.tmp/Movie.mkv', 1, 'ass', 2);

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        self::assertNotContains('-start_at_zero', $asked[0]);
        self::assertNotContains('-start_at_zero', $asked[1]);
        self::assertSame([0, 1], [$diff->getValue()->count(SubtitleCompareDiff::RETIMED), $diff->getValue()->sameCount], 'The two tracks hold the cue at the same time.');
        self::assertSame(2521, $diff->getValue()->rows[0]->startMs);
    }

    public function testATrackInAFormatWithoutCuesIsNotCompared(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $reader = new SubtitleOutputCompareReader(new SubtitleTrackText($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::sourceProbe()), CueListLoaderFactory::real(), self::createStub(ResultHandler::class));

        self::assertTrue($reader->compare('/media/Movie.mkv', 2, 'sup', 3)->isFailure());
    }
}
