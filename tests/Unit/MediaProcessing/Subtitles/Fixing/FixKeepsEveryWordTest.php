<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * A repair under Repair Text Errors and a restyle under Restyle Punctuation and Capitals never
 * leave fewer words on screen than a cue had, judged by the text a player shows, which hides an
 * ASS override block and a tag.
 *
 * The first cue is cue 72 of a streaming subtitle, whose speaker label was typed with a brace for
 * its opening bracket. The fix closed the brace at the end of the cue, which turned the label and
 * every word after it into one override block a player hides, and left the row with its dash.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixKeepsEveryWordTest extends TestCase
{
    /** Cue 72 as the subtitle holds it. */
    private const string CUE_72 = "- As much of a running start as you can.\n- {Heyman] ISpeed. Hit him like ISpeed.";

    /** Each cue of the cases a symbol repair or a restyle could take words from. */
    private const array CASES = [
        self::CUE_72,
        '{sighs) I can\'t do this anymore.',
        'I told you { we should leave now.',
        'Hello {there',
        '{\\an8 Where are you going tonight?',
        'Go {\\i1now please',
        'Heyman} Speed. Hit him like Speed.',
        '[Heyman} Speed. Hit him like Speed.',
        'Hello }{ world',
        "{Heyman] Speed.\n{Laura] Hi.",
        "- Who is it?\n- {",
        'Where are you {going tonight}?',
        '<i>Where are you going tonight?',
        'Where are you going tonight?</i>',
        '<i Where are you going tonight?',
        'Where are you going tonight?</i',
        'Wait <i>for me',
        '<b>Hello there',
        'Hello <font color="red">there',
        '&lt;i&gt;Hello there&lt;/i&gt;',
        '[Heyman Speed. Hit him like Speed.',
        '(sighs I can\'t do this.',
        '"Where are you going tonight?',
        'Where are you going tonight?"',
        '♪ La la la, sing with me',
        "No!\nNo!\nNo!",
        "- Where?\n- [",
    ];

    /** The subtitle fixtures of the tests that hold real dialogue in SubRip. */
    private const array FIXTURE_GLOBS = [
        'tests/Fixtures/SubFixer/input/*.srt',
        'tests/Fixtures/SpeechSync/*.srt',
        'tests/Fixtures/LanguageDetection/*.srt',
    ];

    private ?FixPreview $preview = null;

    public function testCue72KeepsItsSpeakerLabelAndWordsWithSubtitleCleaningOff(): void
    {
        self::assertSame(
            ["- As much of a running start as you can.\n- [Heyman] ISpeed. Hit him like ISpeed."],
            $this->fixedCues([self::CUE_72], [...FixBuiltInPresets::STANDARD, 'clean_first' => false]),
        );
    }

    /** Subtitle Cleaning keeps a speaker label in brackets, so the label and the words stay. */
    public function testCue72KeepsItsSpeakerLabelAndWordsWithSubtitleCleaningOn(): void
    {
        self::assertSame(
            ["- As much of a running start as you can.\n- [Heyman] ISpeed. Hit him like ISpeed."],
            $this->fixedCues([self::CUE_72], [...FixBuiltInPresets::STANDARD, 'clean_first' => true]),
        );
    }

    /**
     * Each brace that opens or closes no override block, and the cue Repair Text Errors makes of it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function strayBraces(): iterable
    {
        yield 'a brace a bracket closes becomes the bracket' => ['{Heyman] Speed.', '[Heyman] Speed.'];
        yield 'a brace a parenthesis closes becomes the parenthesis' => ['{sighs) I can\'t.', '(sighs) I can\'t.'];
        yield 'a brace on each row a bracket closes' => ["{Heyman] Speed.\n{Laura] Hi.", "[Heyman] Speed.\n[Laura] Hi."];
        yield 'a brace in the middle of a cue goes' => ['I told you { we should leave now.', 'I told you we should leave now.'];
        yield 'a brace before a word goes' => ['Hello {there', 'Hello there'];
        yield 'a closing brace nothing opened goes' => ['Heyman} Speed.', 'Heyman Speed.'];
        yield 'a closing brace after a bracket becomes the bracket' => ['[Heyman} Speed.', '[Heyman] Speed.'];
        yield 'an override tag nothing closes closes after its codes' => ['{\\an8 Where are you going?', '{\\an8}Where are you going?'];
        yield 'an italic switch nothing closes closes after its codes' => ['Go {\\i1now please', 'Go {\\i1}now please'];
        yield 'a row left holding only its dash goes' => ["- Who is it?\n- {", '- Who is it?'];
        yield 'a block the source closed stays' => ['Where are you {going tonight}?', 'Where are you {going tonight}?'];
        yield 'an override block stays' => ['{\\an8}Where are you going?', '{\\an8}Where are you going?'];
    }

    #[DataProvider('strayBraces')]
    public function testRepairTextErrorsRepairsAStrayBraceAndKeepsTheWords(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: false)));
    }

    /**
     * A brace repaired between two words, whose override block or tag a player draws with no
     * width, and the cue Repair Text Errors makes of it, which keeps the words apart.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function bracesBetweenWords(): iterable
    {
        yield 'an override tag closed right after a word keeps the space after its codes' => ['now{\\an8 go home', 'now{\\an8} go home'];
        yield 'an override tag closed right after a comma keeps the space after its codes' => ['Wait,{\\an8 there you are', 'Wait,{\\an8} there you are'];
        yield 'an override tag closed after a word and a space needs no second space' => ['Go {\\an8 now please', 'Go {\\an8}now please'];
        yield 'a closing brace before an override block between two words leaves a space' => ['Hello}{\\i1}world', 'Hello {\\i1}world'];
        yield 'a closing brace after a tag between two words leaves a space' => ['Hello<i>}world</i>', 'Hello<i> world</i>'];
        yield 'an opening brace before a tag between two words leaves a space' => ['Hello{<i>world</i>', 'Hello <i>world</i>'];
        yield 'an opening right-to-left brace between two words leaves a space' => ['שלום}{\\i1}עולם', 'שלום {\\i1}עולם'];
        yield 'an empty pair of brackets between two words leaves a space' => ['Hello[ ]there', 'Hello there'];
        yield 'an empty pair of right-to-left parentheses between two words leaves a space' => ['שלום( )עולם', 'שלום עולם'];
        yield 'a brace that closes an empty parenthesis between two words leaves a space' => ['Hello( }there', 'Hello there'];
    }

    #[DataProvider('bracesBetweenWords')]
    public function testRepairTextErrorsKeepsTwoWordsApartAroundARepairedBrace(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: false)));
    }

    public function testRestyleKeepsEveryRowOfARepeatedLine(): void
    {
        self::assertSame(['No! No! No!'], $this->fixedCues(["No!\nNo!\nNo!"], self::textOptions(restyle: true)));
    }

    /**
     * Every subtitle the sweep reads: each fixture, and the cases in one subtitle.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function subtitles(): iterable
    {
        $root = dirname(__DIR__, 5);
        $cases = self::srt(self::CASES);
        foreach ([false, true] as $restyle) {
            $label = $restyle ? 'with the restyle' : 'repairs only';
            yield 'the cases, ' . $label => ['cases.en.srt', $cases, $restyle];
            foreach (self::FIXTURE_GLOBS as $glob) {
                foreach (glob($root . '/' . $glob) ?: [] as $path) {
                    yield basename($path) . ', ' . $label => [basename($path), (string) file_get_contents($path), $restyle];
                }
            }
        }
    }

    #[DataProvider('subtitles')]
    public function testNoRepairOrRestyleLeavesFewerWordsOnScreen(string $name, string $text, bool $restyle): void
    {
        $result = $this->preview()->fromText($text, $name, self::textOptions($restyle));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();

        $lost = [];
        foreach ($data['groups'] as $group) {
            $before = implode("\n", array_map(static fn(int $at): string => $data['before']->cues[$at]->markup, $group->before));
            $after = implode("\n", array_map(static fn(int $at): string => $data['after']->cues[$at]->markup, $group->after));
            if (self::wordsOnScreen($after) < self::wordsOnScreen($before) || self::dashRows($after) > self::dashRows($before)) {
                $lost[] = $before . ' => ' . $after;
            }
        }

        self::assertSame([], $lost);
    }

    /**
     * The task defaults with only the two text options deciding the text, and every option that
     * removes text, cleans, merges, or splits off.
     *
     * @return array<string, mixed>
     */
    private static function textOptions(bool $restyle): array
    {
        return [
            ...FixBuiltInPresets::STANDARD,
            'clean_first'    => false,
            'normalize_text' => true,
            'restyle_text'   => $restyle,
            'repair_timing'  => false,
        ];
    }

    /**
     * The words a player shows of a cue's markup. An escape code reads as its character, an
     * override block or a tag shows nothing and takes no width, so two words it stands between
     * read as one, and the codes of an override tag that nothing closes are no words.
     */
    private static function wordsOnScreen(string $markup): int
    {
        $text = html_entity_decode($markup, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace(['/\{[^}]*\}|<[^>]*>/u', '/\\\\[a-z]+[^\s\\\\{}]*/iu'], ['', ' '], $text);

        return (int) preg_match_all('/[\p{L}\p{N}]+/u', $text);
    }

    /** How many rows of a cue's markup hold only a dialogue dash. */
    private static function dashRows(string $markup): int
    {
        return (int) preg_match_all('/^\h*-\h*$/m', $markup);
    }

    /**
     * The text of each cue after the fix.
     *
     * @param list<string> $cues
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function fixedCues(array $cues, array $options): array
    {
        $result = $this->preview()->fromText(self::srt($cues), 'show.en.sdh.srt', $options);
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
