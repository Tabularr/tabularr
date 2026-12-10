<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The spoken lines every count of a subtitle's lines shares: the timing comparison, the check
 * against the speech, May be forced, and Lines missing. A line counts only when it holds words
 * that are not a song, so a subtitle for the hearing impaired, which writes a note for the music
 * and a bracket for each sound, does not hold lines where nobody talks.
 */
final class DialogueCuesTest extends TestCase
{
    #[DataProvider('cueProvider')]
    public function testACueCountsAsASpokenLineOnlyWithWordsThatAreNotASong(string $text, bool $spoken): void
    {
        $cue = (new CueFactory(new CueAnalyzer()))->create(1, 1_000, 2_000, $text);

        self::assertSame($spoken, DialogueCues::textKey($cue) !== '', $text);
    }

    /** @return array<string, array{string, bool}> */
    public static function cueProvider(): array
    {
        return [
            'a spoken line' => ['Not now, buddy.', true],
            'a speaker label with words' => ["[female voice] The number you have dialed\nis not available.", true],
            'two speakers' => ["- Where is he?\n- Upstairs.", true],
            'a number said aloud' => ['42', true],
            'a sound in brackets' => ['[Dog whimpers]', false],
            'two sounds of two speakers' => ["- [Clang]\n- [Dog whimpers]", false],
            'a sound in parentheses on each line' => ["(thunder rumbling)\n(rain pattering)", false],
            'a lone music note' => ['♪', false],
            'two music notes' => ['♪♪', false],
            'a song line closed by a note' => ['♪ Under the sea ♪', false],
            'a song line that opens with a note and runs on' => ['♪ Under the sea, darling', false],
            'a song line that ends with a note' => ['it is better down where it is wetter ♪', false],
            'another note sign' => ['♫ la la la', false],
            'only punctuation' => ['...', false],
        ];
    }

    /** The lines are the spoken cues only, in the order they start. */
    public function testTheLinesAreTheSpokenCuesInTheOrderTheyStart(): void
    {
        $factory = new CueFactory(new CueAnalyzer());
        $list = new CueList([
            $factory->create(1, 5_000, 6_000, 'Second.'),
            $factory->create(2, 1_000, 2_000, '♪'),
            $factory->create(3, 3_000, 4_000, 'First.'),
        ]);

        self::assertSame([3_000, 5_000], array_column(DialogueCues::of($list), 'start'));
    }
}
