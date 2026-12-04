<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoDocument;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoProblem;
use App\Nfo\Reading\NfoRoot;
use App\Nfo\Reading\NfoState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The forms an NFO file takes, what each limit refuses, and what is told apart from an NFO file. */
final class NfoParserTest extends TestCase
{
    private const string EPISODE = '<episodedetails><title>Café</title><season>1</season><episode>2</episode></episodedetails>';

    /** @return iterable<string, array{0: string}> */
    public static function readableForms(): iterable
    {
        yield 'no declaration' => [self::EPISODE];
        yield 'a byte order mark' => ["\xEF\xBB\xBF" . self::EPISODE];
        yield 'a declaration' => ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . self::EPISODE];
        yield 'a comment before the declaration' => ['<!-- a <tag> -->' . "\n" . '<?xml version="1.0"?>' . self::EPISODE];
        yield 'a comment after the root' => [self::EPISODE . "\n<!-- written by a tool -->\n"];
        yield 'a comment inside the root' => [str_replace('<season>', '<!-- & <x> --><season>', self::EPISODE)];
        yield 'an address after the root' => [self::EPISODE . "\nhttps://www.thetvdb.com/?tab=series&id=5"];
        yield 'ISO-8859-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?>' . mb_convert_encoding(self::EPISODE, 'ISO-8859-1', 'UTF-8')];
        yield 'Windows-1252' => ["<?xml version='1.0' encoding='windows-1252'?>" . mb_convert_encoding(self::EPISODE, 'Windows-1252', 'UTF-8')];
        yield 'a second byte order mark' => ["\xEF\xBB\xBF\xEF\xBB\xBF" . self::EPISODE];
        yield 'no declaration and Windows-1252' => [mb_convert_encoding(self::EPISODE, 'Windows-1252', 'UTF-8')];
        yield 'Cyrillic declared as KOI8-R' => ['<?xml version="1.0" encoding="KOI8-R"?>' . str_replace('é', '&#233;', self::EPISODE)];
        yield 'UTF-16 with white space before the root' => ["\xFF\xFE" . mb_convert_encoding("\r\n" . self::EPISODE, 'UTF-16LE', 'UTF-8')];
        yield 'null bytes after the root' => [self::EPISODE . "\0\0\0"];
        yield 'a control character' => [str_replace('Café', "Ca\x1Bf\x0Bé", self::EPISODE)];
        yield 'what XML forbids' => [str_replace('Café', "Ca\u{FFFE}f\u{FFFF}é", self::EPISODE)];
        yield 'what is not seen' => [str_replace('Café', "\u{202E}Ca\u{85}f\u{7F}é\u{2069}", self::EPISODE)];
        yield 'white space of Unicode around a value' => [str_replace('Café', "\u{A0}Café\u{3000}", self::EPISODE)];
        yield 'UTF-16LE' => ["\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="utf-16"?>' . self::EPISODE, 'UTF-16LE', 'UTF-8')];
        yield 'UTF-16BE' => ["\xFE\xFF" . mb_convert_encoding(self::EPISODE, 'UTF-16BE', 'UTF-8')];
        yield 'UTF-8 declared as UTF-16' => ['<?xml version="1.0" encoding="utf-16"?>' . self::EPISODE];
        yield 'carriage returns' => [str_replace('><', ">\r\n<", self::EPISODE)];
        yield 'CDATA' => [str_replace('Café', '<![CDATA[Caf]]>é', self::EPISODE)];
        yield 'a character reference' => [str_replace('é', '&#233;', self::EPISODE)];
        yield 'a hexadecimal reference' => [str_replace('é', '&#xE9;', self::EPISODE)];
        yield 'attributes on the root' => [str_replace('<episodedetails>', "<episodedetails xmlns:x=\"y\" a='b>c'>", self::EPISODE)];
        yield 'leading zeros' => [str_replace(['>1<', '>2<'], ['>01<', '> 002 <'], self::EPISODE)];
        yield 'an unknown nested tag' => [str_replace('<season>', '<x><title>Other</title></x><season>', self::EPISODE)];
    }

    #[DataProvider('readableForms')]
    public function testAFormIsRead(string $bytes): void
    {
        $block = self::only($bytes);

        self::assertSame(['Café', 1, 2], [$block->title, $block->seasonNumber, $block->episodeNumber]);
    }

    public function testSeveralEpisodesAreReadInAnyOrder(): void
    {
        $declaration = '<?xml version="1.0" encoding="UTF-8"?>';
        $document = NfoParser::parse(
            $declaration . '<episodedetails><episode>3</episode></episodedetails>'
            . $declaration . '<episodedetails><episode>2</episode></episodedetails>' . "\n" . 'https://example.com/',
        );

        self::assertSame([3, 2], array_column($document->blocks, 'episodeNumber'));
    }

    /** @return iterable<string, array{0: string, 1: NfoProblem, 2?: int}> */
    public static function unreadable(): iterable
    {
        yield 'no bytes' => ['', NfoProblem::Empty];
        yield 'white space' => [" \r\n\t", NfoProblem::Empty];
        yield 'a byte order mark alone' => ["\xEF\xBB\xBF", NfoProblem::Empty];
        yield 'a root not closed' => ["<movie>\n<title>A</title>", NfoProblem::Unfinished, 2];
        yield 'a tag cut off' => ['<movie><title>A</tit', NfoProblem::Unfinished];
        yield 'a comment cut off' => ['<movie><!-- A</movie>', NfoProblem::Unfinished];
        yield 'a CDATA section cut off' => ['<movie><title><![CDATA[A</title></movie>', NfoProblem::Unfinished];
        yield 'a reference to no character' => ["<movie>\n\n<title>&#0;</title></movie>", NfoProblem::Entity, 3];
        yield 'a reference to no character in an attribute' => ['<movie><uniqueid type="&#x0;">1</uniqueid></movie>', NfoProblem::Entity];
        yield 'a reference to what XML forbids' => ['<movie><title>&#xFFFE;</title></movie>', NfoProblem::Entity];
        yield 'a reference to a vertical tab' => ['<movie><title>&#xB;</title></movie>', NfoProblem::Entity];
        yield 'a reference to a surrogate' => ['<movie><title>&#xD800;</title></movie>', NfoProblem::Entity];
        yield 'a reference past Unicode' => ['<movie><title>&#x110000;</title></movie>', NfoProblem::Entity];
        yield 'a reference to a control character' => ['<movie><title>&#27;</title></movie>', NfoProblem::Entity];
        yield 'a declaration of UTF-8 that does not hold' => ["<?xml version=\"1.0\" encoding=\"UTF-8\"?><movie><title>Caf\xE9</title></movie>", NfoProblem::Encoding];
        yield 'a byte order mark that does not hold' => ["\xEF\xBB\xBF<movie><title>Caf\xE9</title></movie>", NfoProblem::Encoding];
        yield 'a less-than sign in an attribute' => ['<movie a="<"></movie>', NfoProblem::Markup];
        yield 'zeros' => ["\0\0\0\0", NfoProblem::Empty];
        yield 'an encoding that is not supported' => ['<?xml version="1.0" encoding="UTF-7"?><movie/>', NfoProblem::Encoding];
        yield 'UTF-16 of odd length' => ["\xFF\xFE<\x00m\x00o", NfoProblem::Encoding];
        yield 'tags that cross' => ['<movie><title><plot></title></plot></movie>', NfoProblem::Nesting];
        yield 'a closing tag alone' => ['<movie></movie></movie>', NfoProblem::Nesting];
        yield 'an attribute without quotes' => ['<movie><uniqueid type=imdb>1</uniqueid></movie>', NfoProblem::Markup];
        yield 'an attribute twice' => ['<movie a="1" a="2"></movie>', NfoProblem::Markup];
        yield 'a tag without a name' => ['<movie>< title>A</title></movie>', NfoProblem::Markup];
        yield 'two movies' => ['<movie/><movie/>', NfoProblem::SeveralBlocks];
        yield 'two shows' => ['<tvshow></tvshow><tvshow></tvshow>', NfoProblem::SeveralBlocks];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableFileNamesItsProblem(string $bytes, NfoProblem $problem, ?int $line = null): void
    {
        $document = NfoParser::parse($bytes);

        self::assertSame([NfoState::Unreadable, $problem], [$document->state, $document->problem]);
        self::assertSame([], $document->blocks);
        if ($line !== null) {
            self::assertSame($line, $document->problemLine);
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function documentTypes(): iterable
    {
        yield 'an entity of its own' => ['<!DOCTYPE movie [<!ENTITY x "y">]><movie><title>&x;</title></movie>'];
        yield 'an entity from a file' => ['<!DOCTYPE movie [<!ENTITY x SYSTEM "file:///etc/passwd">]><movie><title>&x;</title></movie>'];
        yield 'an entity from an address' => ['<!DOCTYPE movie SYSTEM "http://127.0.0.1:9/x.dtd"><movie/>'];
        yield 'a parameter entity' => ['<!DOCTYPE movie [<!ENTITY % x SYSTEM "http://127.0.0.1:9/"> %x;]><movie/>'];
        yield 'entities that grow' => [
            '<!DOCTYPE movie [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]><movie><title>&b;</title></movie>',
        ];
        yield 'one with nothing in it' => ['<!DOCTYPE movie><movie/>'];
        yield 'one after the root' => ['<movie/><!DOCTYPE movie>'];
        yield 'one inside the root' => ['<movie><!ENTITY x "y"></movie>'];
        yield 'one in small letters' => ['<!doctype movie><movie/>'];
    }

    #[DataProvider('documentTypes')]
    public function testADocumentTypeDeclarationIsNeverRead(string $bytes): void
    {
        $document = NfoParser::parse($bytes);

        self::assertSame([NfoState::Unreadable, NfoProblem::Doctype, []], [$document->state, $document->problem, $document->blocks]);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function wrongRoots(): iterable
    {
        yield 'a music video' => ['<musicvideo><title>A</title></musicvideo>', 'musicvideo'];
        yield 'a web page' => ['<html><body></body></html>', 'html'];
        yield 'a wrapper' => ['<episodes>' . self::EPISODE . '</episodes>', 'episodes'];
        yield 'capitals' => ['<Movie></Movie>', 'Movie'];
        yield 'a movie beside an episode' => [self::EPISODE . '<movie/>', 'movie'];
        yield 'a wrong root before broken text' => ['<rss version="2.0">&&&', 'rss'];
    }

    #[DataProvider('wrongRoots')]
    public function testAnotherRootIsNotRead(string $bytes, string $root): void
    {
        $document = NfoParser::parse($bytes);

        self::assertSame([NfoState::WrongRoot, $root, []], [$document->state, $document->rootName, $document->blocks]);
    }

    /** @return iterable<string, array{0: string}> */
    public static function filesThatAreNoNfo(): iterable
    {
        yield 'text art' => ["\xDB\xDB\xB2\xB1 Some.Release-GROUP \xB1\xB2\xDB\xDB\r\n<3 the crew"];
        yield 'text art that starts with a bracket' => ["<<<<>>>>\n  RELEASE"];
        yield 'text art that names a page' => ["Release notes\nhttps://www.imdb.com/title/tt0111161/\n"];
        yield 'plain text' => ['title: A movie'];
        yield 'JSON' => ['{"title": "A"}'];
        yield 'an address of another site' => ['https://example.com/title/tt0111161/'];
        yield 'a comment alone' => ['<!-- nothing else -->'];
        yield 'addresses of a movie and of a show' => ["https://www.themoviedb.org/movie/348\nhttps://www.themoviedb.org/tv/1396"];
        yield 'an address of too many characters' => ['https://www.imdb.com/title/tt0111161/' . str_repeat('a', 500)];
        yield 'more addresses than are read' => [str_repeat("https://www.imdb.com/title/tt0111161\n", 21)];
        yield 'UTF-16 without a mark' => [mb_convert_encoding(self::EPISODE, 'UTF-16LE', 'UTF-8')];
    }

    #[DataProvider('filesThatAreNoNfo')]
    public function testAFileThatIsNoNfoIsToldApart(string $bytes): void
    {
        $document = NfoParser::parse($bytes);

        self::assertSame([NfoState::NotNfo, null, []], [$document->state, $document->problem, $document->blocks]);
    }

    /** @return iterable<string, array{0: string, 1: NfoRoot|null, 2: list<int|string|null>}> */
    public static function addressFiles(): iterable
    {
        yield 'a movie' => [
            "\xEF\xBB\xBFhttps://www.themoviedb.org/movie/348-alien\r\nhttps://www.imdb.com/title/tt0078748\r\n",
            NfoRoot::Movie, ['tt0078748', 348, null],
        ];
        yield 'a show' => ['https://www.themoviedb.org/tv/1396', NfoRoot::Show, [null, 1396, null]];
        yield 'IMDb alone says neither' => ['http://m.imdb.com/de/title/TT78748/?ref=x', null, ['tt0078748', null, null]];
        yield 'TheTVDB either way round' => ["https://thetvdb.com/?id=81189&tab=series\nhttps://thetvdb.com/?tab=series&id=81189", NfoRoot::Show, [null, null, 81189]];
        yield 'TheTVDB by its number' => ['https://thetvdb.com/dereferrer/series/81189', NfoRoot::Show, [null, null, 81189]];
        yield 'UTF-16' => ["\xFF\xFE" . mb_convert_encoding('https://www.imdb.com/title/tt0078748', 'UTF-16LE', 'UTF-8'), null, ['tt0078748', null, null]];
        yield 'two that differ' => ["https://www.themoviedb.org/movie/348\nhttps://www.themoviedb.org/movie/349\nhttps://www.imdb.com/title/tt0078748", NfoRoot::Movie, ['tt0078748', null, null]];
    }

    /** @param list<int|string|null> $ids */
    #[DataProvider('addressFiles')]
    public function testAFileOfAddressesGivesTheirIds(string $bytes, ?NfoRoot $root, array $ids): void
    {
        $document = NfoParser::parse($bytes);

        self::assertSame([NfoState::Read, $root, []], [$document->state, $document->addressRoot, $document->blocks]);
        self::assertSame($ids, [$document->addressIds->imdb, $document->addressIds->tmdb, $document->addressIds->tvdb]);
    }

    public function testAnAddressThatSpeaksOfTheOtherRootIsNoId(): void
    {
        $addresses = "\nhttps://www.themoviedb.org/tv/1396\nhttps://www.themoviedb.org/movie/348\n";

        self::assertSame(348, NfoParser::parse('<movie/>' . $addresses)->addressIds->tmdb);
        self::assertSame(1396, NfoParser::parse('<tvshow/>' . $addresses)->addressIds->tmdb);
        self::assertTrue(NfoParser::parse('<episodedetails/>' . $addresses)->addressIds->isEmpty());
        self::assertTrue(NfoParser::parse('<season/>' . $addresses)->addressIds->isEmpty());
    }

    public function testAMarkInFrontOfAnAddressIsPassedOver(): void
    {
        self::assertSame('tt0078748', NfoParser::parse("<movie/>\n\u{FEFF}https://www.imdb.com/title/tt0078748")->addressIds->imdb);
    }

    public function testOnlyTheFirstAddressesAreRead(): void
    {
        $many = str_repeat("\nhttps://example.com/", 20);

        self::assertNull(NfoParser::parse('<movie/>' . $many . "\nhttps://www.imdb.com/title/tt0078748")->addressIds->imdb);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function ampersands(): iterable
    {
        yield 'one alone' => ['Tom & Jerry', 'Tom & Jerry'];
        yield 'one that starts no entity' => ['A&B;C', 'A&B;C'];
        yield 'an entity of HTML' => ['A&nbsp;B', 'A&nbsp;B'];
        yield 'the five' => ['&amp;&lt;&gt;&quot;&apos;', '&<>"\''];
        yield 'one twice escaped' => ['&amp;lt;', '&lt;'];
        yield 'one without its end' => ['&amp Jerry', '&amp Jerry'];
        yield 'a reference without a number' => ['&#; &#x;', '&#; &#x;'];
        yield 'a reference of too many digits' => ['&#00000065;', '&#00000065;'];
        yield 'CDATA' => ['<![CDATA[Tom & Jerry &amp; <3 &#0;]]>', 'Tom & Jerry &amp; <3 &#0;'];
    }

    #[DataProvider('ampersands')]
    public function testAnAmpersandIsResolvedOnlyInTheFiveEntitiesAndReferences(string $written, string $title): void
    {
        self::assertSame($title, self::only('<movie><title>' . $written . '</title></movie>')->title);
    }

    public function testAnAmpersandInATagThatIsNotKeptRefusesNothing(): void
    {
        self::assertSame('A', self::only('<movie><thumb a="1&b=2">http://x/?a=1&b=2</thumb><title>A</title></movie>')->title);
    }

    public function testWindowsTextDeclaredAsLatinOneIsReadAsItWasWritten(): void
    {
        $bytes = "<?xml version=\"1.0\" encoding=\"iso-8859-1\"?><movie><title>It\x92s</title></movie>";

        self::assertSame('It’s', self::only($bytes)->title);
    }

    public function testADeclarationIsLookedForOnlyAtTheStart(): void
    {
        $bytes = str_repeat(' ', 256) . "<?xml version=\"1.0\" encoding=\"windows-1251\"?><movie><title>\xD2</title></movie>";

        self::assertSame('Ò', self::only($bytes)->title);
    }

    public function testAWrongRootsNameIsCutShort(): void
    {
        self::assertSame(str_repeat('y', NfoLimits::NAME), NfoParser::parse('<' . str_repeat('y', 500) . '/>')->rootName);
    }

    /** The names are a stranger's text, as the values are. */
    public function testATagsNameIsKeptWithoutWhatIsNotSeen(): void
    {
        self::assertSame('ab', NfoParser::parse("<a\u{202E}\u{2066}b/>")->rootName);
        self::assertSame(['ab' => 2], NfoParser::parse("<movie><a\u{202E}b/><a\u{200B}b/></movie>")->skippedTags);
        self::assertSame([], NfoParser::parse("<movie><\u{3164}/></movie>")->skippedTags);
    }

    /** @return iterable<string, array{0: string, 1: string|null}> */
    public static function titlesThatHide(): iterable
    {
        yield 'a line separator' => ["A\u{2028}B \u{2029} C", 'A B C'];
        yield 'nothing that shows' => ["\u{200B}\u{FEFF}\u{3164}", null];
        yield 'a character that takes no room' => ["A\u{200B}B\u{AD}C", 'ABC'];
        yield 'a mark that turns the direction' => ["A\u{200F}B\u{61C}C", 'ABC'];
        yield 'joiners an emoji needs' => ["\u{1F468}\u{200D}\u{1F469}", "\u{1F468}\u{200D}\u{1F469}"];
    }

    #[DataProvider('titlesThatHide')]
    public function testATitleIsOneLineOfWhatIsSeen(string $written, ?string $read): void
    {
        self::assertSame($read, NfoParser::parse('<movie><title>' . $written . '</title></movie>')->blocks[0]->title);
    }

    public function testALineSeparatorInAPlotIsALineBreak(): void
    {
        self::assertSame("A\nB\nC", NfoParser::parse("<movie><plot>A\u{2028}B\u{2029}C</plot></movie>")->blocks[0]->plot);
    }

    public function testAnAddressInsideTheXmlIsNoId(): void
    {
        $document = NfoParser::parse('<movie><trailer>https://www.imdb.com/title/tt0078748</trailer></movie>');

        self::assertTrue($document->addressIds->isEmpty());
    }

    public function testTextBesideAnAddressIsPassedOver(): void
    {
        $document = NfoParser::parse("<movie/>\nsome words\nhttps://www.imdb.com/title/tt0078748\n");

        self::assertSame('tt0078748', $document->addressIds->imdb);
    }

    public function testAnUnknownTagIsCountedAndKodisOwnIsNot(): void
    {
        $document = NfoParser::parse('<movie><mood>A</mood><mood>B</mood><thumb>C</thumb><fileinfo><video/></fileinfo><theme/></movie>');

        self::assertSame(['mood' => 2, 'theme' => 1], $document->skippedTags);
    }

    public function testTheDistinctSkippedTagsAreBounded(): void
    {
        $tags = '';
        for ($i = 0; $i < NfoLimits::SKIPPED_NAMES + 10; $i++) {
            $tags .= '<x' . $i . '/>';
        }
        $tags .= '<x0/><' . str_repeat('y', 500) . '/>';
        $counts = NfoParser::parse('<movie>' . $tags . '</movie>')->skippedTags;

        self::assertCount(NfoLimits::SKIPPED_NAMES, $counts);
        self::assertSame(2, $counts['x0']);
    }

    public function testASkippedTagsNameIsCutShort(): void
    {
        $counts = NfoParser::parse('<movie><' . str_repeat('y', 500) . '/></movie>')->skippedTags;

        self::assertSame([str_repeat('y', NfoLimits::NAME) => 1], $counts);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: NfoProblem}> one at the limit, one past it */
    public static function limits(): iterable
    {
        $nested = static fn(int $depth): string
            => '<movie>' . str_repeat('<x>', $depth - 1) . str_repeat('</x>', $depth - 1) . '</movie>';
        yield 'depth' => [$nested(NfoLimits::DEPTH), $nested(NfoLimits::DEPTH + 1), NfoProblem::TooDeep];

        $many = static fn(int $tags): string => '<movie>' . str_repeat('<x/>', $tags - 1) . '</movie>';
        yield 'tags' => [$many(NfoLimits::ELEMENTS), $many(NfoLimits::ELEMENTS + 1), NfoProblem::TooManyElements];

        $blocks = static fn(int $count): string => str_repeat('<episodedetails/>', $count);
        yield 'blocks' => [$blocks(NfoLimits::BLOCKS), $blocks(NfoLimits::BLOCKS + 1), NfoProblem::TooManyBlocks];

        $attributes = static fn(int $count): string
            => '<movie ' . implode(' ', array_map(static fn(int $i): string => 'a' . $i . '=""', range(1, $count))) . '/>';
        yield 'attributes' => [$attributes(NfoLimits::ATTRIBUTES), $attributes(NfoLimits::ATTRIBUTES + 1), NfoProblem::TooManyAttributes];
    }

    #[DataProvider('limits')]
    public function testALimitRefusesTheFirstFilePastIt(string $within, string $past, NfoProblem $problem): void
    {
        self::assertSame(NfoState::Read, NfoParser::parse($within)->state);

        $document = NfoParser::parse($past);
        self::assertSame([NfoState::Unreadable, $problem], [$document->state, $document->problem]);
    }

    public function testAFilePastTheSizeLimitIsNotRead(): void
    {
        $within = '<movie>' . str_repeat(' ', NfoLimits::FILE_BYTES - 15) . '</movie>';

        self::assertSame(NfoLimits::FILE_BYTES, strlen($within));
        self::assertSame(NfoState::Read, NfoParser::parse($within)->state);
        self::assertSame(NfoState::TooLarge, NfoParser::parse($within . ' ')->state);
    }

    public function testEveryProblemHasASentence(): void
    {
        foreach (NfoProblem::cases() as $problem) {
            self::assertStringEndsWith('.', $problem->sentence());
        }
    }

    public function testEveryRootIsRead(): void
    {
        foreach (NfoRoot::cases() as $root) {
            self::assertSame($root, self::only('<' . $root->value . '/>')->root);
        }
        self::assertSame(['movie', 'tvshow', 'season', 'episodedetails', 'album', 'artist'], array_column(NfoRoot::cases(), 'value'));
    }

    private static function only(string $bytes): NfoBlock
    {
        $document = NfoParser::parse($bytes);
        self::assertSame([NfoState::Read, 1], [$document->state, count($document->blocks)], self::describe($document));

        return $document->blocks[0];
    }

    private static function describe(NfoDocument $document): string
    {
        return ($document->problem->name ?? 'no problem') . ' on line ' . ($document->problemLine ?? 0);
    }
}
