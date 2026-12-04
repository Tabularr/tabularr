<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Facts;
use PresetSite\Http\WebRequest;
use PresetSite\Submissions\About;
use PresetSite\Submissions\BannedWords;
use PresetSite\Submissions\License;
use PresetSite\Submissions\SendRefusal;
use PresetSite\Text\TextRules;
use PresetSite\View\FactsView;
use Site\Http\Request;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds what the preset website takes as text, and what a person says about a preset they send.
 */
final class PresetTextTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, string|null}> */
    public static function texts(): iterable
    {
        yield 'plain text' => ['Outlines each release source in one calm color. Made for a table you read all day, 24/7.', null];
        yield 'accents' => ['Café façade, naïve Ünïcödé', null];
        yield 'Japanese with Latin' => ['HDR 映像 フィルター', null];
        yield 'Greek' => ['Φίλτρο ποιότητας', null];
        yield 'a letter with two marks' => ["e\u{0301}\u{0323}", null];
        yield 'an emoji of several' => ['Family 👨‍👩‍👧‍👦 night', null];
        yield 'a heart that joins' => ['❤️‍🔥', null];
        yield 'a file name' => ['movie.2020.1080p.mkv', null];
        yield 'a version' => ['Works with 0.1.0 and later...', null];
        yield 'a name with Vision.Enhanced' => ['Dolby.Vision', null];
        yield 'an email' => ['Write to me@here.org', 'has an address in it'];
        yield 'a link' => ['See https://here.org', 'has an address in it'];
        yield 'another scheme' => ['javascript://x', 'has an address in it'];
        yield 'www' => ['WWW.HERE', 'has an address in it'];
        yield 'a bare host' => ['visit Here.COM now', 'has an address in it'];
        yield 'a host with a path' => ['bit.ly/abc', 'has an address in it'];
        yield 'a host of one letter' => ['x.com', 'has an address in it'];
        yield 'a host of one letter with a path' => ['t.me/abc', 'has an address in it'];
        yield 'a host with an accent' => ['exämple.com', 'has an address in it'];
        yield 'a host in another alphabet' => ['пример.com', 'has an address in it'];
        yield 'a host with a low line' => ['my_site.com_', 'has an address in it'];
        yield 'a host before a hyphen' => ['here.com - now', 'has an address in it'];
        yield 'a host with a newer ending' => ['Here.AI', 'has an address in it'];
        yield 'a numbered host with a path' => ['203.0.113.7/x', 'has an address in it'];
        yield 'a numbered host with a port' => ['203.0.113.7:8080', 'has an address in it'];
        yield 'a version of four numbers' => ['0.1.0.12 and later', null];
        yield 'numbers of channels' => ['5.1 to 7.1, H.264, DTS-HD.MA, a.k.a. more', null];
        yield 'Coptic in a Latin word' => ["T\u{2C9F}p", 'has a word that mixes two alphabets'];
        yield 'Lisu in a Latin word' => ["\u{A4D3}olby", 'has a word that mixes two alphabets'];
        yield 'a right to left override' => ["abc\u{202E}def", 'has a character that cannot be seen'];
        yield 'a zero width space' => ["ab\u{200B}c", 'has a character that cannot be seen'];
        yield 'a joiner between letters' => ["ab\u{200D}c", 'has a character that cannot be seen'];
        yield 'a soft hyphen' => ["ab\u{00AD}c", 'has a character that cannot be seen'];
        yield 'a tag' => ["ab\u{E0041}", 'has a character that cannot be seen'];
        yield 'a line break' => ["ab\ncd", 'has a character that cannot be seen'];
        yield 'a blank letter' => ["ab\u{3164}", 'has a character that cannot be seen'];
        yield 'a private character' => ["ab\u{E000}", 'has a character that cannot be seen'];
        yield 'marks over marks' => ["a\u{0301}\u{0302}\u{0303}\u{0304}", 'has a letter under too many marks'];
        yield 'Cyrillic in a Latin word' => ["Pl\u{0435}x", 'has a word that mixes two alphabets'];
        yield 'Greek in a Latin word' => ["T\u{03BF}p", 'has a word that mixes two alphabets'];
        yield 'bold letters beside Cyrillic' => ["\u{1D40F}\u{1D425}\u{0435}x", 'has a word that mixes two alphabets'];
        yield 'a host with a full width dot' => ["here\u{FF0E}com", 'has an address in it'];
        yield 'a host with a one dot leader' => ["here\u{2024}com", 'has an address in it'];
        yield 'a host with an ideographic dot' => ["here\u{3002}com", 'has an address in it'];
        yield 'a host in full width letters' => ["\u{FF48}\u{FF45}\u{FF52}\u{FF45}.\u{FF43}\u{FF4F}\u{FF4D}", 'has an address in it'];
        yield 'a combining joiner' => ["of\u{034F}ficial", 'has a character that cannot be seen'];
        yield 'a variation selector' => ["of\u{FE00}ficial", 'has a character that cannot be seen'];
        yield 'a rare variation selector' => ["of\u{E0101}ficial", 'has a character that cannot be seen'];
        yield 'a picture selector after a letter' => ["of\u{FE0F}ficial", 'has a character that cannot be seen'];
        yield 'a picture selector after a digit' => ["108\u{FE0F}0p", 'has a character that cannot be seen'];
        yield 'two picture selectors' => ["\u{2764}\u{FE0F}\u{FE0F}", 'has a character that cannot be seen'];
        yield 'a keycap, an information sign, and an arrow' => ["1\u{FE0F}\u{20E3} \u{2139}\u{FE0F} \u{2194}\u{FE0F}", null];
        yield 'a length in micrometers' => ["10 \u{00B5}m", null];
        yield 'an ellipsis before a word' => ["Works\u{2026}to the end", null];
        yield 'not UTF-8' => ["a\xFF", 'has characters that cannot be read'];
    }

    #[DataProvider('texts')]
    public function testATextIsPlain(string $text, ?string $problem): void
    {
        self::assertSame($problem, TextRules::problem($text));
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function forms(): iterable
    {
        yield 'a good one' => [[], []];
        yield 'nothing' => [['name' => '', 'description' => '', 'category' => '', 'own' => ''], ['name' => 'The name is missing.', 'description' => 'The description is missing.', 'category' => 'Choose a category.', 'own' => 'Say that you made it, or that its license lets you send it.']];
        yield 'a name at its length' => [['name' => str_repeat('ä', 60)], []];
        yield 'a longer name' => [['name' => str_repeat('ä', 61)], ['name' => 'The name takes at most 60 characters.']];
        yield 'a description as long as a preset in Tabularr holds' => [['description' => str_repeat('ä', 400)], []];
        yield 'a longer description' => [['description' => str_repeat('a', 401)], ['description' => 'The description takes at most 400 characters.']];
        yield 'longer words' => [['words' => str_repeat('a', 121)], ['words' => 'The search words takes at most 120 characters.']];
        yield 'a link in the description' => [['description' => 'See https://here.org'], ['description' => 'The description has an address in it.']];
        yield 'a name of two alphabets' => [['name' => "Pl\u{0435}x Marks"], ['name' => 'The name has a word that mixes two alphabets.']];
        yield 'an official name' => [['name' => 'Official Plex Marks'], ['name' => 'The name cannot say “Official”, because it reads as from or approved by someone.']];
        yield 'the project in a name' => [['name' => 'TABULARR Colors'], ['name' => 'The name cannot say “Tabularr”, because it reads as from or approved by someone.']];
        yield 'a company alone' => [['name' => 'plex'], ['name' => 'The name is a company’s or a project’s alone. Say what the preset does.']];
        yield 'a company alone with signs' => [['name' => ' -Plex!!-'], ['name' => 'The name is a company’s or a project’s alone. Say what the preset does.']];
        yield 'a company alone in bold' => [['name' => "\u{1D40F}\u{1D425}\u{1D41E}\u{1D431}"], ['name' => 'The name is a company’s or a project’s alone. Say what the preset does.']];
        yield 'an official name in full width' => [['name' => "\u{FF2F}\u{FF46}\u{FF46}\u{FF49}\u{FF43}\u{FF49}\u{FF41}\u{FF4C} Marks"], ['name' => 'The name cannot say “Official”, because it reads as from or approved by someone.']];
        yield 'a word that is not taken, in bold' => [['description' => "A \u{1D41B}\u{1D41A}\u{1D41D}word."], ['description' => 'The description has a word this website does not take.']];
        yield 'a description without a letter' => [['description' => "\u{00A0}!"], ['description' => 'The description has no letter.']];
        foreach (['0ff1cial', "O\u{0301}fficial", "\u{1D0F}\u{A730}\u{A730}\u{026A}\u{1D04}\u{026A}\u{1D00}\u{029F}", 'Offıcial', 'OfficiaI', 'My_Official_Marks'] as $name) {
            yield "an official name as {$name}" => [['name' => $name], ['name' => 'The name cannot say “Official”, because it reads as from or approved by someone.']];
        }
        yield 'a claim with two spaces' => [['name' => 'Approved  by them'], ['name' => 'The name cannot say “Approved by”, because it reads as from or approved by someone.']];
        yield 'a company alone in small capitals' => [['name' => "\u{1D18}\u{029F}\u{1D07}x"], ['name' => 'The name is a company’s or a project’s alone. Say what the preset does.']];
        yield 'a word that is not taken, with digits' => [['description' => 'A b4dw0rd, a b@dw0rd.'], ['description' => 'The description has a word this website does not take.']];
        yield 'a name that is no claim' => [['name' => 'Officials and Unofficial Cuts'], []];
        yield 'a name in Cyrillic' => [['name' => 'Только ремуксы'], []];
        yield 'a name in Japanese' => [['name' => '映像フィルター'], []];
        yield 'what it is for' => [['name' => 'Plex Watch Marks'], []];
        yield 'no letter' => [['name' => '!!! 123'], ['name' => 'The name has no letter.']];
        yield 'another category' => [['category' => 'Other'], ['category' => 'Choose a category.']];
        yield 'a word that is not taken' => [['description' => 'This is a BADWORD.'], ['description' => 'The description has a word this website does not take.']];
        yield 'a word inside another' => [['description' => 'This is badwordless.'], []];
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $problems
     */
    #[DataProvider('forms')]
    public function testEachFieldSaysWhatIsWrong(array $fields, array $problems): void
    {
        self::assertSame($problems, self::about($fields)->problems(['Audio', 'Video'], ['badword']));
    }

    public function testAFormIsReadAsOneLineOfText(): void
    {
        $about = self::about(['name' => "  Quiet\r\n Quality ", 'license' => 'other', 'own' => 'yes']);

        self::assertSame('Quiet Quality', $about->name);
        self::assertSame(License::Zero, $about->license);
        self::assertFalse($about->isOwn);
        self::assertSame(License::By, self::about(['license' => 'CC-BY-4.0'])->license);
    }

    public function testTheOperatorsWordsAreOneForEachLine(): void
    {
        $tree = $this->createTemporaryDirectory('presets-words');
        self::assertSame([], BannedWords::load($tree));
        mkdir($tree . '/private');
        file_put_contents($tree . '/private/words.txt', "one\r\n\r\n  two words \n");
        self::assertSame(['one', 'two words'], BannedWords::load($tree));
    }

    public function testAPageSaysWhatThePreviewHoldsNothingFor(): void
    {
        $sentence = static fn(string ...$names): string => (new FactsView(Facts::fromArray(['empty' => $names]), 40))->emptyText();

        self::assertSame('', $sentence());
        self::assertSame('The preview’s library holds nothing for A, so nothing shows there.', $sentence('A'));
        self::assertSame('The preview’s library holds nothing for A and B, so nothing shows there.', $sentence('A', 'B'));
        self::assertSame('The preview’s library holds nothing for A, B, and C, so nothing shows there.', $sentence('A', 'B', 'C'));
        self::assertStringEndsWith('H, and 3 more, so nothing shows there.', $sentence('A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'));
        self::assertSame('It matches 3 of the 40 files of the preview’s library', (new FactsView(Facts::fromArray(['matches' => 3]), 40))->matchText());
        self::assertSame('', (new FactsView(Facts::fromArray(['matches' => null]), 40))->matchText());
        self::assertSame(562, (new FactsView(Facts::fromArray(['marks' => 9_000]), 40))->marksHeight());
        self::assertSame(2, (new FactsView(Facts::fromArray(['marks' => 'x']), 40))->marksHeight());
    }

    public function testEveryRefusalHasWords(): void
    {
        foreach (SendRefusal::cases() as $refusal) {
            self::assertMatchesRegularExpression('/^[A-Z].+\.$/', $refusal->sentence());
        }
    }

    /**
     * @param array<string, string> $fields The fields that differ from a form that is taken.
     */
    private static function about(array $fields): About
    {
        return About::fromRequest(new WebRequest(new Request('POST', '/submit/send'), $fields + ['name' => 'Quiet Quality', 'category' => 'Video', 'description' => 'Outlines each source.', 'words' => 'calm', 'license' => 'CC0-1.0', 'own' => '1']));
    }
}
