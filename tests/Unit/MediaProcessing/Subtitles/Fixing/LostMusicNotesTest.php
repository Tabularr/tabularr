<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\LostMusicNotes;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * Repair Text Errors writes the music notes that a code page without one turned into question
 * marks back as notes, and only in a subtitle that shows the signs of lost notes.
 *
 * The sung cues are the text of real subtitles of a singing contest, recorded from the New
 * Subtitles page's Text errors alert, where every note had become a question mark. The cues that
 * stay are what a question mark at the start of a line also is: a real question mark beside
 * another, a Spanish question that lost its opening mark, a French capital with an accent that a
 * code page lost, and a subtitle that writes notes or that lost its apostrophes as well.
 */
#[AllowMockObjectsWithoutExpectations]
final class LostMusicNotesTest extends TestCase
{
    /** Sung cues of one subtitle whose notes were lost, with the dialogue around them. */
    private const array SUNG = [
        'Where were you last night?',
        '?if it told that i love',
        "?if i'm falling over you",
        "?i'll give you",
        '?girl that i treat you right',
        '?Boys and things that come dime a dozen ?',
        "Lord, what you're doing to me? ?",
        "?Doesn't mean you're gonna die ? ?You've got to get up",
        '<i>?best thing i never</i>',
        'What?!',
        '?',
        '? ?',
    ];

    /** The same cues as Repair Text Errors leaves them. */
    private const array SUNG_REPAIRED = [
        'Where were you last night?',
        '♪if it told that I love',
        "♪if I'm falling over you",
        "♪I'll give you",
        '♪girl that I treat you right',
        '♪Boys and things that come dime a dozen ♪',
        "Lord, what you're doing to me? ♪",
        "♪Doesn't mean you're gonna die ♪ ♪You've got to get up",
        '<i>♪best thing I never</i>',
        'What?!',
        '?',
        '♪ ♪',
    ];

    private ?FixPreview $preview = null;

    public function testRepairTextErrorsWritesTheLostNotesOfASungSubtitleAsNotes(): void
    {
        self::assertSame(self::SUNG_REPAIRED, $this->fixedCues('show.en.srt', self::SUNG));
    }

    public function testTheLostNotesAreRepairedUnderRepairTextErrors(): void
    {
        $data = $this->preview()->fromText(self::srt(['?la la la', '?la la la la', '?la la la la la']), 'show.en.srt', FixBuiltInPresets::SAFE_TEXT)->getValue();
        $reasons = [];
        foreach ($data['groups'] as $group) {
            foreach ($group->reasons as $reason) {
                $reasons[] = $reason;
            }
        }

        self::assertSame([FixReason::TextNormalized, FixReason::TextNormalized, FixReason::TextNormalized], $reasons);
    }

    public function testRepairTextErrorsOffKeepsTheQuestionMarks(): void
    {
        $cues = ['?la la la', '?la la la la', '?la la la la la'];

        self::assertSame($cues, $this->fixedCues('show.en.srt', $cues, [...FixBuiltInPresets::SAFE_TEXT, 'normalize_text' => false]));
    }

    /**
     * Subtitles whose question marks at the start of a line stay, each with the reason.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function questionMarksThatStay(): iterable
    {
        yield 'two lines may be a typing slip' => ['show.en.srt', ['?la la la', 'Where were you?', '?la la la la']];
        yield 'a subtitle that writes notes lost none' => ['show.en.srt', ['♪ Sing along ♪', '?la la la', '?la la la la', '?la la la la la']];
        yield 'a subtitle with a pilcrow note lost none' => ['show.en.srt', ['¶ Sing along ¶', '?la la la', '?la la la la', '?la la la la la']];
        yield 'a subtitle that lost its apostrophes too' => ['show.en.srt', ["I don?t know.", '?Hello,? she said.', '?Come in,? he said.', '?Thanks.?']];
        yield 'a Spanish question that lost its opening mark' => ['show.es.srt', ['?Qué pasa?', '?Dónde estás?', '?Por qué no vienes?', 'No sé.']];
        yield 'a French capital that a code page lost' => ['show.fr.srt', ['?a va ?', '?l est parti.', '?a alors !', 'Oui.']];
        yield 'real question marks of an English subtitle' => ['show.en.srt', ['What?!', '??', '?', 'Where were you?', 'Who? Me?']];
    }

    /** @param list<string> $cues */
    #[DataProvider('questionMarksThatStay')]
    public function testQuestionMarksThatAreNoLostNotesStay(string $name, array $cues): void
    {
        $questionMarks = static fn(string $cue): int => substr_count($cue, '?');

        self::assertSame(array_map($questionMarks, $cues), array_map($questionMarks, $this->fixedCues($name, $cues)));
    }

    public function testASubtitleNeedsThreeLinesThatOpenWithAQuestionMarkBeforeAWord(): void
    {
        self::assertFalse(LostMusicNotes::foundIn("?la la
?la la la
?!
? ?"));
        self::assertTrue(LostMusicNotes::foundIn("?la la
?la la la
<i>? la la la la</i>"));
    }

    /**
     * A subtitle may write some lyrics between # signs and lose the notes of others, as one of
     * the contest's subtitles does. The clean that runs first turns the # lyric into a note, so the
     * signs are read from the cues before the clean.
     */
    public function testALyricBetweenHashSignsDoesNotHideTheLostNotesAfterTheClean(): void
    {
        $cues = ['#So put another dime in the jukebox, baby #', '?la la la', '?la la la la', "?Doesn't mean you're gonna die ?"];

        self::assertSame(
            ['♪So put another dime in the jukebox, baby ♪', '♪la la la', '♪la la la la', "♪Doesn't mean you're gonna die ♪"],
            $this->fixedCues('show.en.srt', $cues),
        );
    }

    /**
     * The text of each cue after Safe Text Normalization, or the options given.
     *
     * @param list<string> $cues
     * @param array<string, mixed>|null $options
     * @return list<string>
     */
    private function fixedCues(string $name, array $cues, ?array $options = null): array
    {
        $result = $this->preview()->fromText(self::srt($cues), $name, $options ?? FixBuiltInPresets::SAFE_TEXT);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn($cue): string => $cue->markup, array_values($result->getValue()['after']->cues));
    }

    /**
     * Cues four seconds apart, each shown for three seconds.
     *
     * @param list<string> $cues
     */
    private static function srt(array $cues): string
    {
        $text = '';
        foreach ($cues as $i => $cue) {
            $start = 1 + $i * 4;
            $text .= ($i + 1) . "\n" . sprintf('00:%02d:%02d,000 --> 00:%02d:%02d,000', intdiv($start, 60), $start % 60, intdiv($start + 3, 60), ($start + 3) % 60) . "\n" . $cue . "\n\n";
        }

        return $text;
    }

    private function preview(): FixPreview
    {
        if ($this->preview === null) {
            $config = self::createStub(Config::class);
            $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
            $this->preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        }

        return $this->preview;
    }
}
