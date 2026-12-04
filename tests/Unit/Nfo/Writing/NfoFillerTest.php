<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Writing;

use App\Nfo\Reading\NfoRoot;
use App\Nfo\Writing\NfoField;
use App\Nfo\Writing\NfoFieldReader;
use App\Nfo\Writing\NfoFiller;
use App\Nfo\Writing\NfoFillRefusal;
use App\Nfo\Writing\NfoXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every byte of somebody else's file stays, and only the tags it lacks are added. */
final class NfoFillerTest extends TestCase
{
    /** @return array<string, NfoField> */
    private static function wanted(string $plot = 'A crew takes any job.'): array
    {
        return [
            'title'   => NfoField::text('title', 'Firefly', 'sonarr'),
            'plot'    => NfoField::text('plot', $plot, 'sonarr'),
            'genre'   => new NfoField('genre', [NfoXml::element('genre', 'Drama'), NfoXml::element('genre', 'Western')], 'sonarr'),
            'studio'  => NfoField::text('studio', 'FOX', 'tmdb'),
            'uniqueid:tvdb' => new NfoField('uniqueid:tvdb', [NfoXml::element('uniqueid', '78874', ['type' => 'tvdb'])], 'sonarr'),
            'actor'   => new NfoField('actor', [NfoXml::element('actor', '', [], [NfoXml::element('name', 'Nathan Fillion')])], 'sonarr'),
        ];
    }

    /**
     * Files as other tools write them: a mark, Windows line ends, a comment, a tag nobody knows, a
     * URL after the block, tabs, and one line.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function files(): iterable
    {
        yield 'Sonarr' => ["<?xml version=\"1.0\" encoding=\"utf-8\" standalone=\"yes\"?>\n<tvshow>\n  <title>Theirs</title>\n  <watched>false</watched>\n</tvshow>\nhttps://www.thetvdb.com/?tab=series&id=78874", "  <plot>A crew takes any job.</plot>\n  <genre>Drama</genre>\n  <genre>Western</genre>\n  <studio>FOX</studio>\n"];
        yield 'a mark and Windows line ends' => ["\xEF\xBB\xBF<?xml version=\"1.0\"?>\r\n<tvshow>\r\n    <title>Theirs</title>\r\n    <!-- by hand -->\r\n    <custom a=\"1\">x</custom>\r\n</tvshow>\r\n", "    <plot>A crew takes any job.</plot>\r\n    <genre>Drama</genre>\r\n    <genre>Western</genre>\r\n    <studio>FOX</studio>\r\n"];
        yield 'tabs' => ["<tvshow>\n\t<title>Theirs</title>\n</tvshow>", "\t<plot>A crew takes any job.</plot>\n\t<genre>Drama</genre>\n\t<genre>Western</genre>\n\t<studio>FOX</studio>\n"];
        yield 'one line' => ['<tvshow><title>Theirs</title></tvshow>', '<plot>A crew takes any job.</plot><genre>Drama</genre><genre>Western</genre><studio>FOX</studio>'];
    }

    #[DataProvider('files')]
    public function testEveryByteStaysAndOnlyWhatIsMissingIsAdded(string $file, string $added): void
    {
        $fill = NfoFiller::fill($file, NfoRoot::Show, [''], ['' => self::wanted()], []);

        self::assertNull($fill->refusal);
        self::assertSame($file, str_replace($added, '', $fill->bytes), 'Taking the new tags out gives the file back byte for byte.');
        self::assertStringContainsString($added, $fill->bytes);
        self::assertSame(['plot', 'genre', 'studio'], $fill->changes['added'], 'No id, no person, and not the title it has.');
        self::assertSame(['plot', 'genre', 'studio'], array_keys($fill->filled['']));
        self::assertSame(['sonarr', 'sonarr', 'tmdb'], array_column($fill->filled[''], 'source'));
        self::assertNotNull(NfoFieldReader::blocks($fill->bytes), 'The file reads whole.');
        self::assertSame('A crew takes any job.', NfoFieldReader::blocks($fill->bytes)[0]['plot']->shown() ?? '');
    }

    public function testATagItAddedChangesAndGoesWithItsSourceAndIsTheirsOnceEdited(): void
    {
        $file = "<tvshow>\n  <title>Theirs</title>\n</tvshow>\n";
        $first = NfoFiller::fill($file, NfoRoot::Show, [''], ['' => self::wanted()], []);

        $again = NfoFiller::fill($first->bytes, NfoRoot::Show, [''], ['' => self::wanted()], $first->filled);
        self::assertFalse($again->changes(), 'The same values change nothing.');
        self::assertSame($first->bytes, $again->bytes);

        $changed = NfoFiller::fill($first->bytes, NfoRoot::Show, [''], ['' => self::wanted('A crew takes one job.')], $first->filled);
        self::assertSame(['changed' => ['plot']], array_filter($changed->changes));
        self::assertSame(str_replace('any job', 'one job', $first->bytes), $changed->bytes);

        $gone = self::wanted();
        unset($gone['studio']);
        $removed = NfoFiller::fill($first->bytes, NfoRoot::Show, [''], ['' => $gone], $first->filled);
        self::assertSame(['removed' => ['studio']], array_filter($removed->changes));
        self::assertSame(str_replace("  <studio>FOX</studio>\n", '', $first->bytes), $removed->bytes);
        self::assertSame(['source' => 'tmdb', 'text' => ''], $removed->filled['']['studio'], 'A server keeps a value whose tag left, so its copy stays an echo.');

        $back = NfoFiller::fill($removed->bytes, NfoRoot::Show, [''], ['' => self::wanted()], $removed->filled);
        self::assertSame(['added' => ['studio']], array_filter($back->changes), 'It comes back when its source gives it again.');
        self::assertSame("  <studio>FOX</studio>\n", $back->filled['']['studio']['text']);
        $theirStudio = str_replace('</tvshow>', "  <studio>Their own</studio>\n</tvshow>", $removed->bytes);
        self::assertArrayNotHasKey('studio', NfoFiller::fill($theirStudio, NfoRoot::Show, [''], ['' => $gone], $removed->filled)->filled[''], 'Once they write it, it is theirs.');

        $edited = str_replace('any job', 'my job', $first->bytes);
        $theirs = NfoFiller::fill($edited, NfoRoot::Show, [''], ['' => self::wanted('A crew takes one job.')], $first->filled);
        self::assertFalse($theirs->changes(), 'An edited tag is theirs, and the file has it.');
        self::assertSame($edited, $theirs->bytes);
        self::assertArrayNotHasKey('plot', $theirs->filled['']);
    }

    public function testEachEpisodeOfAFileGetsItsOwn(): void
    {
        $file = "<episodedetails>\n  <season>1</season>\n  <episode>1</episode>\n</episodedetails>\n<episodedetails>\n  <title>Two</title>\n  <season>1</season>\n  <episode>2</episode>\n</episodedetails>\n";
        $fill = NfoFiller::fill($file, NfoRoot::Episode, ['s1e1', 's1e2'], [
            's1e1' => ['title' => NfoField::text('title', 'One', 'sonarr'), 'aired' => NfoField::text('aired', '2002-09-20', 'sonarr')],
            's1e2' => ['title' => NfoField::text('title', 'Not two', 'sonarr'), 'aired' => NfoField::text('aired', '2002-09-27', 'sonarr')],
        ], []);

        $blocks = NfoFieldReader::blocks($fill->bytes);
        self::assertNotNull($blocks);
        self::assertSame(['One', '2002-09-20', 'Two', '2002-09-27'], [$blocks[0]['title']->shown(), $blocks[0]['aired']->shown(), $blocks[1]['title']->shown(), $blocks[1]['aired']->shown()]);
        self::assertSame(['title', 'aired'], array_keys($fill->filled['s1e1']));
        self::assertSame(['aired'], array_keys($fill->filled['s1e2']));
    }

    public function testAnEncodingIsKeptOrTheFileStays(): void
    {
        $latin = "<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?>\n<movie>\n  <title>Caf\xe9</title>\n</movie>\n";
        $fill = NfoFiller::fill($latin, NfoRoot::Movie, [''], ['' => ['plot' => NfoField::text('plot', 'Crème brûlée.', 'radarr')]], []);
        self::assertNull($fill->refusal);
        self::assertStringContainsString("<plot>Cr\xe8me br\xfbl\xe9e.</plot>", $fill->bytes, 'Written in the file\'s own encoding.');

        $cannot = NfoFiller::fill($latin, NfoRoot::Movie, [''], ['' => ['plot' => NfoField::text('plot', '東京', 'radarr')]], []);
        self::assertSame(NfoFillRefusal::Characters, $cannot->refusal);

        $utf16 = "\xFF\xFE" . mb_convert_encoding('<movie><title>X</title></movie>', 'UTF-16LE', 'UTF-8');
        self::assertSame(NfoFillRefusal::Encoding, NfoFiller::fill($utf16, NfoRoot::Movie, [''], ['' => ['plot' => NfoField::text('plot', 'x')]], [])->refusal);
    }

    public function testAClosingTagInACommentIsNoBlock(): void
    {
        $file = "<movie>\n  <!-- </movie> -->\n  <title>X</title>\n</movie>\n";
        $fill = NfoFiller::fill($file, NfoRoot::Movie, [''], ['' => ['plot' => NfoField::text('plot', 'P', 'radarr')]], []);

        self::assertSame("<movie>\n  <!-- </movie> -->\n  <title>X</title>\n  <plot>P</plot>\n</movie>\n", $fill->bytes);
        self::assertSame(NfoFillRefusal::NotWhole, NfoFiller::fill($file, NfoRoot::Movie, ['', 'x'], [], [])->refusal, 'A file with other blocks than read is left alone.');
    }
}
