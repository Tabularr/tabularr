<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * The text rules split in two: Repair Text Errors repairs only what no correct subtitle holds,
 * and Restyle Punctuation and Capitals rewrites into one style.
 *
 * Every cue here is written for the test. Each correct cue shows a habit of subtitles from a
 * disc or a streaming service that the SAFE-FIX-PRESETS corpus run found the old rules
 * rewriting, and the friendly presets must leave it as it is. The restyle cases hold the
 * rules that were written wrong to the text a restyle should give, because the restyle still
 * runs on OCR and fan subtitles.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixRuleTierTest extends TestCase
{
    private ?FixPreview $preview = null;

    /**
     * Correct subtitle text, each as cues, that Safe Text Normalization and Standard Fix keep.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function correctText(): iterable
    {
        yield 'curly quotation marks and apostrophes' => ['film.en.srt', ['“I’m here,” she said.']];
        yield 'a quotation over two cues' => ['film.en.srt', ['He read, "Dear John,', 'I write to you today."']];
        yield 'a sentence that continues after a dialogue dash' => ['film.en.srt', ['We were talking about how they', "- aren't really words.\n- Okay."]];
        yield 'a sound description in small letters' => ['film.en.srt', ['Good night.', '[chuckling] See you.']];
        yield 'a word that continues after an ellipsis' => ['film.en.srt', ['Okay.', '...is that true?']];
        yield 'an elided word' => ['film.en.srt', ['Come in.', "'ere, have a drink."]];
        yield 'dialogue dashes with no space' => ['film.en.srt', ["-Yeah.\n-And grammar."]];
        yield 'an interruption that runs into the next word' => ['film.en.srt', ["I'm gonna--I'm gonna make art.", 'I mean, you, who--?']];
        yield 'a short lyric between notes' => ['film.en.srt', ['♪ Erh ♪', '♪ ♪']];
        yield 'one lyric over two rows, each between notes' => ['film.en.srt', ["<i>♪ And many more ♪\n♪ And many more ♪</i>"]];
        yield 'a dash inside a sentence' => ['film.en.srt', ["Tell me, how did you know\nthe rest of it - the 23rd Psalm?"]];
        yield 'a single speaker dash' => ['film.en.srt', ['- Wow.']];
        yield 'a second speaker in italics' => ['film.en.srt', ["- I'm so happy.\n<i>- Yeah?</i>"]];
        yield 'a capital L' => ['film.en.srt', ['We moved to L.A. last year.', 'His name is L.']];
        yield 'an i that is not a word' => ['film.en.srt', ["Aloha from Hawai'i.", 'Nicole, i--', 'That is, i.e., done.']];
        yield 'a space before an opening ellipsis' => ['film.en.srt', ['[Andrea] ...it was just wild!']];
        yield 'French spacing before a question mark' => ['film.fr.srt', ["Qu'est-ce que c'est\u{00A0}?"]];
        yield 'a Greek word that starts with Xi' => ['film.el.srt', ['Ξέρω τι έκανες.']];
        yield 'full-width brackets in Japanese' => ['film.ja.srt', ['（笑）そうだね。']];
        yield 'asterisks around a song' => ['film.en.srt', ["* I'm putting your patience\nto the test *"]];
        yield 'a speaker color' => ['film.en.srt', ['<font color="#ffff00">Over here!</font>']];
        yield 'three rows' => ['film.en.srt', ["[Megan]\nThis is the first row\nand this the second."]];
        yield 'a smiley in a text message' => ['film.en.srt', ['See you there :)']];
        yield "a Dutch 's apart from the word before it" => ['film.nl.srt', ["Hij komt dan 's avonds."]];
        yield 'an italic closing tag with no opening tag' => ['film.en.srt', ["So during the investigation,</i>"]];
        yield 'a cue in italics with a stray closing tag' => ['film.es.srt', ['<i>[operadora] </i><span style="style2">Deje su mensaje.</i>']];
        yield 'words an OCR repair looks for that are right' => ['film.en.srt', ["A li'l help. Formula 1! I can't, I won't.", 'Iam Tongi sang at McOwen Hall.', 'Hell! Well! Arthritis. [ON TV: LIVE]']];
        yield 'italic words side by side' => ['film.en.srt', ['No, <i>non</i>, <i>nem</i>, <i>nein</i>. I hate that word.']];
    }

    /** @param list<string> $cues */
    #[DataProvider('correctText')]
    public function testSafeTextNormalizationKeepsCorrectText(string $name, array $cues): void
    {
        self::assertSame($cues, $this->fixedCues($name, $cues, FixBuiltInPresets::SAFE_TEXT));
    }

    /** @param list<string> $cues */
    #[DataProvider('correctText')]
    public function testStandardFixKeepsCorrectText(string $name, array $cues): void
    {
        self::assertSame($cues, $this->fixedCues($name, $cues, FixBuiltInPresets::STANDARD));
    }

    /**
     * Mistakes no correct subtitle holds, which Repair Text Errors repairs in every preset.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function textErrors(): iterable
    {
        yield 'an HTML escape code' => ['film.en.srt', 'Tom &amp; Jerry', 'Tom & Jerry'];
        yield 'an apostrophe escape code keeps the space after it' => ['film.en.srt', 'The boys&#39; car', "The boys' car"];
        yield 'a line break escape code' => ['film.en.srt', 'First row\NSecond row', "First row\nSecond row"];
        yield 'an ellipsis a wrong encoding broke, and an apostrophe written twice' => ['film.en.srt', "-Well, I didn't.\n-â¦that''s-- Oh, okay.", "-Well, I didn't.\n-…that's-- Oh, okay."];
        yield 'a music note a wrong encoding broke' => ['film.en.srt', 'â™ª Sing along â™ª', '♪ Sing along ♪'];
        yield 'I misread as a small L before a contraction' => ['film.en.srt', "Wait, l'm coming.", "Wait, I'm coming."];
        yield 'I misread as a pipe before a contraction' => ['film.en.srt', "|'m here.", "I'm here."];
        yield 'I misread as a pipe before a word' => ['film.en.srt', 'And | think so.', 'And I think so.'];
        yield 'I misread as a small L before a word' => ['film.en.srt', 'l have it.', 'I have it.'];
        yield 'a contraction OCR read without its apostrophe' => ['film.en.srt', 'Dont go. Itis late.', "Don't go. It is late."];
        yield 'an exclamation mark OCR read as a small L' => ['film.en.srt', 'Love youl!', 'Love you!!'];
        yield 'an empty italic tag' => ['film.en.srt', "-[Abbie] <i>What?</i>\n<i></i>-[Sam] <i>Nothing.</i>", "-[Abbie] <i>What?</i>\n-[Sam] <i>Nothing.</i>"];
        yield 'an italic tag never closed' => ['film.en.srt', '<i>Over here!', '<i>Over here!</i>'];
        yield "a possessive OCR split from its name" => ['film.en.srt', "We saw sarah 's fate.", "We saw sarah's fate."];
        yield 'an italic span inside an italic span' => ['film.en.srt', '<i>He said <i>never</i> again.</i>', '<i>He said never again.</i>'];
        yield 'an italic tag written twice' => ['film.en.srt', '<i><i>Over here!</i>', '<i>Over here!</i>'];
        yield 'an italic tag around a space between two words' => ['film.en.srt', 'Maybe the galaxy is<i> </i>colonized.', 'Maybe the galaxy is colonized.'];
        yield 'an italic tag around a space at the end' => ['film.en.srt', 'It could not be contained.<i> </i>', 'It could not be contained.'];
        yield 'a closing tag written twice with a space between' => ['film.en.srt', '<i>We ran</i> </i>home.', '<i>We ran</i> home.'];
    }

    #[DataProvider('textErrors')]
    public function testRepairTextErrorsRepairsAMistake(string $name, string $cue, string $expected): void
    {
        self::assertSame([$expected], $this->fixedCues($name, [$cue], FixBuiltInPresets::SAFE_TEXT));
    }

    /**
     * Rules that were written wrong, held to the text a restyle gives.
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function restyles(): iterable
    {
        yield 'the words of a short lyric stay' => [['♪ Erh ♪'], ['♪ Erh ♪']];
        yield 'two rows of one lyric become one lyric' => [["♪ And many more ♪\n♪ And many more ♪"], ["♪ And many more\nAnd many more ♪"]];
        yield 'a second speaker after a tag keeps both dashes' => [["- I'm so happy.\n<i>- Yeah?</i>"], ["- I'm so happy.\n<i>- Yeah?</i>"]];
        yield 'an interruption before a question mark gets no space' => [['I mean, you, who--?'], ['I mean, you, who--?']];
        yield 'an interruption into a word gets a space' => [["I'm gonna--I'm gonna go."], ["I'm gonna-- I'm gonna go."]];
        yield 'a dash inside a sentence gets no period and no capital' => [['the rest of it - the 23rd Psalm?'], ['the rest of it - the 23rd Psalm?']];
        yield 'two speakers on one row get a period' => [['- Yes - no way'], ['- Yes. - No way']];
        yield 'a sound description keeps its small letters' => [['Good night.', '[chuckling] See you.'], ['Good night.', '[chuckling] See you.']];
        yield 'a word after an ellipsis keeps its small letter' => [['Okay.', '...is that true?'], ['Okay.', '...is that true?']];
        yield 'a sentence after a sentence gets a capital' => [['Okay.', 'see you.'], ['Okay.', 'See you.']];
        yield 'a dash that continues the sentence keeps its small letter' => [['We were talking about how they', "- aren't words.\n- okay."], ['We were talking about how they', "- aren't words.\n- Okay."]];
        yield 'a quotation over two cues stays open' => [['He read, "Dear John,', 'I write to you."'], ['He read, "Dear John,', 'I write to you."']];
        yield 'a quotation mark that pairs with nothing is closed' => [['"Hello there.'], ['"Hello there."']];
        yield 'the space before an opening ellipsis stays' => [['[Andrea] ...it was wild!'], ['[Andrea] ...it was wild!']];
        yield 'a space before punctuation goes' => [['Wait !'], ['Wait!']];
        yield 'an italic closing tag with no opening tag gets one' => [['So during the investigation,</i>'], ['<i>So during the investigation,</i>']];
        yield 'a cue in italics with a stray closing tag gets no second opening tag' => [['<i>[operadora] </i>Deje su mensaje.</i>'], ['<i>[operadora]</i> Deje su mensaje.</i>']];
        yield 'curly quotation marks become straight' => [['“Fine,” she said.'], ['"Fine," she said.']];
    }

    /**
     * @param list<string> $cues
     * @param list<string> $expected
     */
    #[DataProvider('restyles')]
    public function testRestyleGivesTheIntendedText(array $cues, array $expected): void
    {
        self::assertSame($expected, $this->fixedCues('film.en.srt', $cues, [...FixBuiltInPresets::STANDARD, 'restyle_text' => true]));
    }

    public function testRestyleKeepsAGreekWordThatStartsWithXi(): void
    {
        self::assertSame(['Ξέρω τι έκανες.'], $this->fixedCues('film.el.srt', ['Ξέρω τι έκανες.'], [...FixBuiltInPresets::STANDARD, 'restyle_text' => true]));
    }

    /** A Greek article before an ellipsis is one Omicron and one symbol, which no run of broken Greek is. */
    public function testRestyleKeepsAGreekWordBeforeAnEllipsis(): void
    {
        self::assertSame(['Ο… τι;'], $this->fixedCues('film.el.srt', ['Ο… τι;'], [...FixBuiltInPresets::STANDARD, 'restyle_text' => true]));
    }

    public function testRestyleKeepsFullWidthBracketsInJapanese(): void
    {
        self::assertSame(['（笑）そうだね。'], $this->fixedCues('film.ja.srt', ['（笑）そうだね。'], [...FixBuiltInPresets::STANDARD, 'restyle_text' => true]));
    }

    public function testTheRestyleIsTheReasonTheCueNames(): void
    {
        $data = $this->preview()->fromText(self::srt(['“Fine,” she said.']), 'film.en.srt', [...FixBuiltInPresets::STANDARD, 'restyle_text' => true])->getValue();
        $reasons = [];
        foreach ($data['groups'] as $group) {
            foreach ($group->reasons as $reason) {
                $reasons[] = $reason->value;
            }
        }

        self::assertSame(['restyle_text'], $reasons);
    }

    /**
     * The text of each cue the preview's After holds, with its tags.
     *
     * @param list<string> $cues
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function fixedCues(string $name, array $cues, array $options): array
    {
        $result = $this->preview()->fromText(self::srt($cues), $name, $options);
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
            $text .= ($i + 1) . "\n" . sprintf('00:00:%02d,000 --> 00:00:%02d,000', $start, $start + 3) . "\n" . $cue . "\n\n";
        }

        return $text;
    }

    private function preview(): FixPreview
    {
        if ($this->preview === null) {
            $config = self::createStub(Config::class);
            $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
            $config->method('runOptions')->willReturn(new RunOptions([]));
            $this->preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        }

        return $this->preview;
    }
}
