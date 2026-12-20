<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Utils\ResultHandler;
use App\Web\Presenters\Diff\SubtitleCompareDiff;
use App\Web\Services\Files\SubtitleOutputCompareReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\ReadsSubtitleTracks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The compare of a subtitle track a run wrote and the track it was made from reads each out of
 * the one video in its own format, and diffs their cues.
 */
final class SubtitleOutputCompareReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReadsSubtitleTracks;

    /** @param array<string, list<array{string, string}>>|list<array{string, string}> $tracks */
    private function reader(array $tracks, string $start = '0.000000'): SubtitleOutputCompareReader
    {
        return new SubtitleOutputCompareReader($this->trackText($tracks, $this->createTemporaryDirectory('compare'), $start), CueListLoaderFactory::real(), self::createStub(ResultHandler::class));
    }

    public function testEachTrackIsReadInItsOwnFormatAndTheirCuesAreDiffed(): void
    {
        $ass = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,{\\i1}Hello{\\i0}\nDialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,There\n";
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nHello\n\n2\n00:00:03,000 --> 00:00:04,000\nThere\n";
        $reader = $this->reader([['S_TEXT/UTF8', ''], ['S_TEXT/UTF8', ''], ['S_TEXT/ASS', $ass], ['S_TEXT/UTF8', $srt]]);

        $diff = $reader->compare('/media/Movie.mkv', 2, 'ass', 3);

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        self::assertSame(['3', '4'], array_map(static fn(array $argv): string => explode(':', $argv[3])[0], $this->trackCommands), 'Each track is taken out by its own number.');
        self::assertSame([2, 2], [$diff->getValue()->beforeCount, $diff->getValue()->afterCount]);
    }

    /** A rewritten track reads its text before out of the video the run read, and itself in its own format. */
    public function testARewrittenTrackReadsItsTextBeforeOutOfTheVideoTheRunRead(): void
    {
        $ass = "[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n";
        $reader = $this->reader(['/media/Movie.mkv' => [['S_TEXT/UTF8', ''], ['S_TEXT/ASS', $ass]], '/media/.tmp/Movie.mkv' => [['S_TEXT/UTF8', ''], ['S_TEXT/ASS', $ass]]]);

        $diff = $reader->compare('/media/.tmp/Movie.mkv', 1, 'ass', 1, 'ass', '/media/Movie.mkv');

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        self::assertSame(['/media/Movie.mkv', '/media/.tmp/Movie.mkv'], array_column($this->trackCommands, 2));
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
        $reader = $this->reader([['S_TEXT/UTF8', ''], ['S_TEXT/ASS', $ass], ['S_TEXT/UTF8', $srt]], '599.979000');

        $diff = $reader->compare('/media/.tmp/Movie.mkv', 1, 'ass', 2);

        self::assertTrue($diff->isSuccess(), $diff->getMessage());
        self::assertSame([0, 1], [$diff->getValue()->count(SubtitleCompareDiff::RETIMED), $diff->getValue()->sameCount], 'The two tracks hold the cue at the same time.');
        self::assertSame(2521, $diff->getValue()->rows[0]->startMs);
    }

    public function testATrackInAFormatWithoutCuesIsNotCompared(): void
    {
        $reader = $this->reader([]);

        self::assertTrue($reader->compare('/media/Movie.mkv', 2, 'sup', 3)->isFailure());
    }
}
