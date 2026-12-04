<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\VisibleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers {@see VisibleText::clean()}. StyleIconTest covers the one character check. */
final class VisibleTextTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function texts(): array
    {
        return [
            'plain text stays' => ['4K Movies (2026)', '4K Movies (2026)'],
            'other scripts stay' => ['Étoile 日本語 עברית', 'Étoile 日本語 עברית'],
            'the ends are trimmed' => ["  a \t", 'a'],
            'a line break is a space' => ["a\r\n\u{2028}b", 'a b'],
            'a space that shows stays' => ["a  b\u{00A0}\u{3000}c", "a  b\u{00A0}\u{3000}c"],
            'wide spaces at the ends go' => ["\u{3000}\u{00A0}a\u{2003}", 'a'],
            'a flag keeps its tags' => ["\u{1F3F4}\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F} FC", "\u{1F3F4}\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F} FC"],
            'a tag alone goes' => ["a\u{E0067}b", 'ab'],
            'a sign that shows stays' => ["\u{0600}12", "\u{0600}12"],
            'a control character goes' => ["a\u{0000}\u{0007}\u{001B}b", 'ab'],
            'a reversing character goes' => ["photo\u{202E}gpj.exe", 'photogpj.exe'],
            'the isolates and marks go' => ["\u{2066}a\u{2069}\u{200E}\u{200F}\u{061C}", 'a'],
            'an invisible character goes' => ["a\u{200B}\u{2060}\u{FEFF}\u{00AD}b", 'ab'],
            'a blank letter goes' => ["\u{3164}a\u{115F}\u{2800}", 'a'],
            'an emoji keeps its joiners' => ["Family 👨\u{200D}👩\u{200D}👧", "Family 👨\u{200D}👩\u{200D}👧"],
            'a word keeps its non-joiner' => ["می\u{200C}خواهم", "می\u{200C}خواهم"],
            'a joiner with nothing to join goes' => ["\u{200D}a\u{200C} b\u{200D}", 'a b'],
            'a run of joiners is one' => ["a\u{200D}\u{200D}\u{200C}b", "a\u{200D}b"],
            // Malayalam writes a chillu as a consonant, a virama, and a joiner, and a word may end in one.
            'a chillu at the end of a word keeps its joiner' => ["മഞ്ഞുമ്മല്\u{200D} BOYS", "മഞ്ഞുമ്മല്\u{200D} BOYS"],
            'a chillu at the end of the text keeps its joiner' => ["സേവ്യര്\u{200D}", "സേവ്യര്\u{200D}"],
            // Telugu and Devanagari end a word in a visible virama with a non-joiner.
            'a virama at the end of a word keeps its non-joiner' => ["గేమ్\u{200C} ఛేంజర్\u{200C}", "గేమ్\u{200C} ఛేంజర్\u{200C}"],
            'a run of joiners after a virama is one' => ["क्\u{200C}\u{200D} a", "क्\u{200C} a"],
            'a joiner after a space stays gone beside a virama' => ["क् \u{200D}a", 'क् a'],
            'nothing visible is nothing' => ["\u{200B}\u{202E}\u{200D}", ''],
            'text that is not UTF-8 is nothing' => ["a\xFF", ''],
        ];
    }

    #[DataProvider('texts')]
    public function testHiddenCharactersGo(string $text, string $shown): void
    {
        self::assertSame($shown, VisibleText::clean($text));
        self::assertSame($shown, VisibleText::clean($shown));
        self::assertSame($shown !== preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', mb_scrub($text) === $text ? $text : ''), VisibleText::hidesCharacters($text));
    }

    /**
     * A cleaned text is saved, exported, and cleaned again by the import, so a second cleaning that
     * changed it would make the imported preset differ from the exported one.
     */
    public function testCleaningACleanedTextChangesNothing(): void
    {
        $characters = [
            'a', 'B', '7', '.', 'é', '日', 'ع', 'क', "\u{094D}", '👨', '👧', "\u{1F3F4}",
            ' ', ' ', "\t", "\n", "\r", "\u{0085}", "\u{00A0}", "\u{2003}", "\u{3000}", "\u{2028}", "\u{2029}",
            "\u{200C}", "\u{200D}", "\u{200C}", "\u{200D}",
            "\u{200B}", "\u{2060}", "\u{FEFF}", "\u{00AD}", "\u{202E}", "\u{2066}", "\u{200E}", "\u{061C}", "\u{180E}", "\u{0000}", "\u{001F}",
            "\u{3164}", "\u{115F}", "\u{1160}", "\u{FFA0}", "\u{2800}",
            "\u{0301}", "\u{0308}", "\u{20DD}", "\u{FE0F}",
            "\u{E0067}", "\u{E007F}", "\u{E0001}", "\u{0600}", "\u{06DD}",
        ];
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20261127));
        $last = count($characters) - 1;
        $changedAgain = [];
        for ($run = 0; $run < 200_000; $run++) {
            $text = '';
            for ($length = $random->getInt(1, 12); $length > 0; $length--) {
                $text .= $characters[$random->getInt(0, $last)];
            }
            $once = VisibleText::clean($text);
            $marked = VisibleText::withoutStackedMarks($once);
            if (VisibleText::clean($once) !== $once || VisibleText::withoutStackedMarks(VisibleText::clean($marked)) !== $marked) {
                $changedAgain[] = json_encode($text);
            }
        }

        self::assertSame([], array_slice($changedAgain, 0, 5), count($changedAgain) . ' of 200,000 texts change when they are cleaned a second time.');
    }

    /**
     * A joiner after a virama stays, but a virama that is cut as the fourth mark on a character leaves its joiner
     * after marks that shape nothing, so the joiner goes with it, and the next cleaning finds nothing to take.
     * Where the third mark that stays is a virama, or a letter follows the joiner, the joiner stays.
     */
    public function testCuttingStackedMarksLeavesNoJoinerThatTheNextCleaningTakes(): void
    {
        $cases = [
            "\u{FE0F}\u{0301}\u{0327}\u{094D}\u{200D}"          => "\u{FE0F}\u{0301}\u{0327}",
            "क\u{0301}\u{0308}\u{0327}\u{0D4D}\u{200C} b"       => "क\u{0301}\u{0308}\u{0327} b",
            "क\u{0301}\u{0308}\u{094D}\u{0301}\u{094D}\u{200D}" => "क\u{0301}\u{0308}\u{094D}\u{200D}",
            "क\u{0301}\u{0308}\u{0327}\u{094D}\u{200D}ष"        => "क\u{0301}\u{0308}\u{0327}\u{200D}ष",
        ];
        foreach ($cases as $text => $expected) {
            $marked = VisibleText::withoutStackedMarks(VisibleText::clean($text));
            self::assertSame([$expected, $expected], [$marked, VisibleText::withoutStackedMarks(VisibleText::clean($marked))], json_encode($text) ?: '');
        }
    }

    public function testTextThatIsNotUtf8ShowsAMarkForEachByte(): void
    {
        self::assertSame("Am\u{FFFD}lie é 日", VisibleText::validUtf8("Am\xE9lie é 日"));
        self::assertSame("cut \u{FFFD}\u{FFFD}.mkv", VisibleText::validUtf8("cut \xE3\x81.mkv"));
        self::assertSame('Amélie', VisibleText::validUtf8('Amélie'));
    }
}
