<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Editing\OneCueAtATime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The warnings and the video of the Edit step show what this class does, and
 * tests/js/subtitle-step-edit.test.js reads the same examples, so the two keep one set of rules.
 */
#[CoversClass(OneCueAtATime::class)]
final class OneCueAtATimeTest extends TestCase
{
    public function testTheContainersThatShowOneCueAtATime(): void
    {
        self::assertSame(
            ['mp4' => true, 'm4v' => true, 'MOV' => true, 'mkv' => false, 'srt' => false],
            array_combine($extensions = ['mp4', 'm4v', 'MOV', 'mkv', 'srt'], array_map(OneCueAtATime::isShownBy(...), $extensions)),
        );
    }

    public function testAnOverlappingCueEndsWhereTheNextOneStartsAndCuesThatStartTogetherBecomeOne(): void
    {
        $saved = OneCueAtATime::of([
            new EditedCue(1000, 6000, 'Long', 'a'),
            new EditedCue(3000, 4000, 'Inner', 'b'),
            new EditedCue(8000, 9000, 'One', 'c'),
            new EditedCue(8000, 11000, 'Two', 'd'),
            new EditedCue(10000, 12000, 'Next', 'e'),
            new EditedCue(11000, 13000, '', 'f'),
        ]);

        self::assertEquals([
            new EditedCue(1000, 3000, 'Long', 'a'),
            new EditedCue(3000, 4000, 'Inner', 'b'),
            new EditedCue(8000, 10000, "One\nTwo", 'c'),
            new EditedCue(10000, 12000, 'Next', 'e'),
        ], $saved->cues);
        self::assertSame([2, 1], [$saved->shortened, $saved->joined]);
    }

    public function testCuesThatMeetStayAsTheyAre(): void
    {
        $cues = [new EditedCue(0, 1000, 'One', 'a'), new EditedCue(1000, 2000, 'Two', 'b')];

        $saved = OneCueAtATime::of($cues);

        self::assertEquals($cues, $saved->cues);
        self::assertSame([0, 0], [$saved->shortened, $saved->joined]);
    }

    /** @return iterable<string, array{list<EditedCue>, list<EditedCue>}> */
    public static function examples(): iterable
    {
        /** @var list<array{name: string, cues: list<array{start: int, end: int, text: string}>, saved: list<array{start: int, end: int, text: string}>}> $examples */
        $examples = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/one-cue-at-a-time.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($examples as $example) {
            yield $example['name'] => [self::cues($example['cues']), self::cues($example['saved'])];
        }
    }

    /**
     * @param list<EditedCue> $cues
     * @param list<EditedCue> $saved
     */
    #[DataProvider('examples')]
    public function testTheBrowserReadsTheSameExamples(array $cues, array $saved): void
    {
        self::assertEquals($saved, OneCueAtATime::of($cues)->cues);
    }

    /**
     * @param list<array{start: int, end: int, text: string}> $cues
     * @return list<EditedCue>
     */
    private static function cues(array $cues): array
    {
        return array_map(static fn(array $cue): EditedCue => new EditedCue($cue['start'], $cue['end'], $cue['text'], ''), $cues);
    }
}
