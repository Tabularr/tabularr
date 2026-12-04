<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\FixtureNameAnonymizer;
use Tests\Support\Contracts\FixtureRedactor;

/**
 * {@see FixtureNameAnonymizer} is what stops a real library going into the git
 * history when this repository is pushed. It is tested for both halves of its job, the
 * same way the redactor is: what it must remove, and what it must leave alone so the
 * fixtures still prove something.
 */
final class FixtureNameAnonymizerTest extends TestCase
{
    public function testATitleIsReplacedByASameLengthPseudonymOfTheSameCharacterClasses(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'The Rabbit Hole']);

        $pseudonym = $anonymizer->substitutions()['The Rabbit Hole'] ?? '';

        self::assertNotSame('The Rabbit Hole', $pseudonym);
        self::assertSame(strlen('The Rabbit Hole'), strlen($pseudonym));
        self::assertSame(1, preg_match('/^[A-Z][a-z]{2} [A-Z][a-z]{5} [A-Z][a-z]{3}$/', $pseudonym));
    }

    /**
     *  Determinism is what keeps a re-recording diffable: an unchanged server has to
     * produce an unchanged file, or every run looks like shape drift.
     */
    public function testTheSameNameAlwaysMintsTheSamePseudonym(): void
    {
        $first = new FixtureNameAnonymizer([]);
        $first->harvest(['title' => 'A Show Somewhere']);
        $second = new FixtureNameAnonymizer([]);
        $second->harvest(['Name' => 'A Show Somewhere']);

        self::assertSame(
            $first->substitutions()['A Show Somewhere'],
            $second->substitutions()['A Show Somewhere'],
        );
    }

    /**
     *  A pseudonym must not CONTAIN another harvested name. Otherwise the anonymizer
     * itself puts a real name into the file.
     *
     * This is not hypothetical. A pseudonym keeps the original's preserved runs, so the one
     * for a long folder name legitimately contains `(2013) {tmdb-176068}`; the few
     * characters before it are redrawn, and one time in ten a digit lands back on itself
     * and the long pseudonym reproduces the SHORT name in full. A live run was refused
     * exactly that way, twice.
     */
    public function testAPseudonymIsRemintedWhenItReproducesAnotherHarvestedName(): void
    {
        //  These two are not arbitrary. They are a pair SEARCHED FOR because they really
        // collide under the mint's seed. An earlier version of this test used a plausible
        // looking pair that happened not to, so it asserted nothing and a mutation round
        // walked straight through it: removing the re-mint entirely left it green.
        $short = 'Q0 (2013)';
        $long = 'Folder136 Q0 (2013)';

        // The premise, shown on an anonymizer that never sees the short name and so has no
        // collision to settle: the long name's FIRST draw reproduces it in full.
        $premise = new FixtureNameAnonymizer([]);
        $premise->harvest(['Name' => $long]);
        self::assertStringContainsString(
            $short,
            $premise->substitutions()[$long],
            'The premise: the first draw for the long name reproduces the short one.',
        );

        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => $short, 'Name' => $long]);

        self::assertStringNotContainsString($short, $anonymizer->substitutions()[$long]);
        $reals = $anonymizer->reals();
        foreach ($anonymizer->substitutions() as $real => $pseudonym) {
            foreach ($reals as $other) {
                if ($other !== $real) {
                    self::assertStringNotContainsString($other, $pseudonym);
                }
            }
        }
    }

    /**
     * Settling leaves an already-clean map alone, so an unchanged server still produces an
     * unchanged file.
     */
    public function testSettlingAnUncollidedMapChangesNothing(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'Alpha Beta', 'Name' => 'Gamma Delta']);
        $before = $anonymizer->substitutions();

        $anonymizer->settle();

        self::assertSame($before, $anonymizer->substitutions());
    }

    public function testTwoDifferentNamesNeverCollideOntoOnePseudonym(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'Alpha Beta', 'Name' => 'Gamma Delta']);

        $pseudonyms = $anonymizer->pseudonyms();

        self::assertCount(2, $pseudonyms);
        self::assertCount(2, array_unique($pseudonyms));
    }

    /**
     *  A year stands, because the fields a parser reads it against do too. And a title
     * whose year had been scrambled would make `year` unassertable.
     */
    public function testAYearInsideATitleIsKeptWhileTheRestIsReplaced(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'Something (2016)']);

        $pseudonym = $anonymizer->substitutions()['Something (2016)'];

        self::assertStringContainsString('(2016)', $pseudonym);
        self::assertStringNotContainsString('Something', $pseudonym);
    }

    /**
     *  A provider-id token keeps its FRAME and loses its id.
     *
     * The token used to be preserved whole, on the reasoning that the ids are public
     * identifiers and the Servarr path matching keys on them. Half of that is still true.
     * `{tvdb-…}` has to still be a `{tvdb-…}` or nothing can parse the folder. And the
     * other half was the hole: a kept id is a link anyone can follow back to the title the
     * pseudonym was hiding. So the frame stands and the number inside goes through the id
     * map, which is the same number `tvdbId` gets.
     */
    public function testAProviderIdTokenKeepsItsFrameAndMapsItsId(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['path' => '/mnt/media/Series/A Show (2016) {tvdb-301824}/file.mkv']);

        $folder = $anonymizer->substitutions()['A Show (2016) {tvdb-301824}'] ?? '';
        $mappedId = $anonymizer->idSubstitutions()['301824'] ?? '';

        self::assertNotSame('', $mappedId, 'The token\'s id is harvested as an id.');
        self::assertNotSame('301824', $mappedId);
        self::assertStringContainsString('{tvdb-' . $mappedId . '}', $folder);
        self::assertStringNotContainsString('301824', $folder);
        self::assertStringContainsString('(2016)', $folder);
        self::assertStringNotContainsString('A Show', $folder);
    }

    /**
     *  One id, one replacement, in all four of its spellings.
     *
     * A recording spells the same external id as a JSON number, as a folder token, as a
     * prefixed URI and as a lookup parameter. Anything less than all four is worse than
     * none: the ones that survive are an index straight back to the ones that did not.
     */
    public function testOneIdIsReplacedIdenticallyInEverySpelling(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest([
            'tvdbId' => 301824,
            'path'   => '/mnt/media/Series/A Show (2016) {tvdb-301824}/file.mkv',
            'Guid'   => [['id' => 'tvdb://301824']],
        ]);

        $mapped = $anonymizer->idSubstitutions()['301824'] ?? '';
        self::assertNotSame('', $mapped);

        $redactor = new FixtureRedactor(
            [],
            [],
            ['/mnt/media' => '/fixtures/media'],
            $anonymizer->substitutions(),
            $anonymizer->idSubstitutions(),
        );

        self::assertSame(
            ['tvdbId' => (int) $mapped],
            $redactor->redact(['tvdbId' => 301824]),
            'The bare field is a NUMBER and needs the int spelling of the map.',
        );
        self::assertSame(
            ['Guid' => [['id' => 'tvdb://' . $mapped]]],
            $redactor->redact(['Guid' => [['id' => 'tvdb://301824']]]),
        );
        self::assertSame(
            'http://sonarr.fixture/api/v3/series/lookup?term=tvdb%3A' . $mapped,
            $redactor->redactUrl('http://sonarr.fixture/api/v3/series/lookup?term=tvdb%3A301824'),
        );
        self::assertStringContainsString(
            '{tvdb-' . $mapped . '}',
            $anonymizer->substitutions()['A Show (2016) {tvdb-301824}'],
        );
    }

    /**
     * An id keeps its class so the parsers still recognize what they are holding: digits
     * stay digits, hex stays hex, and a provider marker in front of digits survives.
     */
    public function testAnIdKeepsItsCharacterClassesAndItsProviderMarker(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'imdbId'         => 'tt0983213',
            'tmdbId'         => 19913,
            'foreignArtistId' => '20244d07-534f-4eff-b4d4-930878889970',
        ]);
        $ids = $anonymizer->idSubstitutions();

        self::assertSame(1, preg_match('/^tt\d{7}$/', $ids['tt0983213']), 'IMDb marker plus seven digits.');
        self::assertNotSame('tt0983213', $ids['tt0983213']);

        self::assertSame(1, preg_match('/^\d{5}$/', $ids['19913']), 'Digits stay digits, never hex letters.');

        $guid = $ids['20244d07-534f-4eff-b4d4-930878889970'];
        self::assertSame(
            1,
            preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $guid),
            'A MusicBrainz GUID has to come out a MusicBrainz GUID.',
        );
        self::assertNotSame('20244d07-534f-4eff-b4d4-930878889970', $guid);
    }

    /**
     *  An all-digit id never gains a leading zero.
     *
     * It travels through a fixture as a JSON INTEGER, and `0022883` read back as one is
     * 22883. Five digits where the shape guarantee promised seven, and a different number
     * besides. A recording run produced exactly that (`tmdb://0022883`) before the guard.
     */
    public function testAnAllDigitIdStaysAllDigitsAndKeepsItsDigitCount(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        //  Two hundred ids, not two. Both properties this asserts fail only on a DRAW.
        // a leading zero is one chance in ten, and a hex letter where a digit belongs is
        // about one in three per character. So a handful of ids passes a broken
        // implementation most of the time. A mutation round proved exactly that: twenty-one
        // ids let both mutants through. At two hundred neither survives twice.
        //  EIGHT digits, not seven. `isHexish()` only looks at values of eight characters
        // or more, so a shorter id takes the same path whether or not that test is right.
        // and a seven-digit sample let "hex detection ignores the letter test" survive a
        // mutation round. An all-digit id long enough to be mistaken for hex is the one
        // that proves digits stay digits.
        $payload = [];
        foreach (range(37_700_000, 37_700_199) as $index => $id) {
            $payload['item' . $index] = ['tmdbId' => $id];
        }
        $anonymizer->harvest($payload);

        $ids = $anonymizer->idSubstitutions();
        self::assertCount(200, $ids);

        foreach ($ids as $real => $pseudonym) {
            self::assertSame(strlen((string) $real), strlen($pseudonym));
            self::assertSame(
                1,
                preg_match('/^[1-9][0-9]*$/', $pseudonym),
                $pseudonym . ' is not a plain number the way the field it goes back into is.',
            );
            self::assertSame(
                strlen($pseudonym),
                strlen((string) (int) $pseudonym),
                $pseudonym . ' loses a digit the moment it is read back as a number.',
            );
        }
    }

    /**
     *  A short numeric id is substituted, but it is not EVIDENCE.
     *
     * A GUID is written in hyphen-delimited groups of four, so a four- or five-digit
     * provider id matches inside an unrelated one as often as chance allows. A live run was
     * refused on `4497` and `5165`, both of them real ids sitting in the middle of a
     * MusicBrainz GUID that had nothing to do with them. The leak check gives up nothing
     * real by ignoring them. The inventory test checks that every id in every committed
     * file is a published pseudonym, and that has no such hole.
     */
    public function testTheLeakCheckOnlyTakesDistinctiveIdsAsEvidence(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'a' => ['tvdbId' => 4497],
            'b' => ['tmdbId' => 51064],
            'c' => ['tvdbId' => 301824],
            'd' => ['imdbId' => 'tt0983213'],
        ]);

        $needles = $anonymizer->realIds();

        self::assertNotContains('4497', $needles, 'Four digits inside a GUID group is chance.');
        self::assertNotContains('51064', $needles);
        self::assertContains('301824', $needles, 'Six digits is long enough to mean something.');
        self::assertContains('tt0983213', $needles, 'And a letter makes it distinctive at any length.');

        // All four are still SUBSTITUTED. The filter is about evidence, not about coverage.
        foreach (['4497', '51064', '301824', 'tt0983213'] as $id) {
            self::assertArrayHasKey($id, $anonymizer->idSubstitutions());
        }
    }

    /**
     *  A year in a title beats a four-digit id that happens to look like one.
     *
     * Some other title's `tmdbId` really was `2016`, and because the id map was consulted
     * before the year rule every `(2016)` in every folder name in the corpus came out as
     * `(5604)`. Tests read the year back off the string; an id shaped like one is the
     * ambiguous case, and the unambiguous rule has to win.
     */
    public function testAYearIsKeptEvenWhenSomeOtherTitlesIdLooksLikeOne(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest([
            'other' => ['tmdbId' => 2016],
            'path'  => '/mnt/media/Videos/Some Movie (2016)/Some Movie (2016).mkv',
        ]);

        self::assertArrayHasKey('2016', $anonymizer->idSubstitutions(), 'The premise: 2016 is a real id here.');
        self::assertStringContainsString('(2016)', $anonymizer->substitutions()['Some Movie (2016)']);
    }

    /**
     *  A composite key's id is the SAME id, and gets the same pseudonym.
     *
     * Emby's `PresentationUniqueKey` is `p-tmdb-Movie-<tmdbId>-<hash>`. It reads like an
     * opaque server handle, which is why it sat in the vocabulary allowlist. And it is
     * not: the middle field is the item's real provider id, committed verbatim two lines
     * from a `ProviderIds.Tmdb` that had already been replaced. One spelling anonymized and
     * another spelling of the same fact left standing is the exact failure this suite is
     * for, and the assertion that catches it is that the two must come out EQUAL.
     */
    public function testAcompositeKeysIdMatchesTheProviderIdOfTheSameItem(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'Items' => [[
                'ProviderIds'           => ['Tmdb' => '38142'],
                'PresentationUniqueKey' => 'p-tmdb-Movie-38142-4d4b13f0077e48cb93b45cab913754a4',
            ]],
        ]);

        $redactor = new FixtureRedactor(
            [],
            [],
            [],
            $anonymizer->substitutions(),
            $anonymizer->idSubstitutions(),
        );
        $rewritten = $redactor->redact([
            'ProviderIds'           => ['Tmdb' => '38142'],
            'PresentationUniqueKey' => 'p-tmdb-Movie-38142-4d4b13f0077e48cb93b45cab913754a4',
        ]);

        $tmdb = self::stringAt($rewritten, 'ProviderIds', 'Tmdb');
        $composite = self::stringAt($rewritten, 'PresentationUniqueKey');

        self::assertNotSame('38142', $tmdb, 'The premise: the provider id is anonymized.');
        self::assertSame(
            'p-tmdb-Movie-' . $tmdb . '-' . ($anonymizer->idSubstitutions()['4d4b13f0077e48cb93b45cab913754a4'] ?? ''),
            $composite,
            'The composite has to carry the SAME pseudonym, or one field indexes the other.',
        );
        self::assertStringNotContainsString('38142', $composite);
        self::assertStringNotContainsString('4d4b13f0', $composite, 'The trailing hash is an id too.');
        self::assertStringStartsWith('p-tmdb-Movie-', $composite, 'And Emby\'s own words survive.');
    }

    /**
     *  A Plex guid is a ROUTE and then an id. Everything before the last segment is Plex's
     * word for what kind of thing this is, and scrambling it would break the guid parsing
     * the suite records; `tmdb://<id>`. One segment. Behaves exactly as before.
     */
    public function testAplexGuidKeepsEverySegmentBeforeTheLastOne(): void
    {
        self::assertSame('5d77686c103a2d001f571373', FixtureNameAnonymizer::bareId('plex://movie/5d77686c103a2d001f571373'));
        self::assertSame('62a3245d52758f8243740884', FixtureNameAnonymizer::bareId('plex://show/62a3245d52758f8243740884'));
        self::assertSame('176068', FixtureNameAnonymizer::bareId('tmdb://176068'));
        self::assertSame('tt0983213', FixtureNameAnonymizer::bareId('imdb://tt0983213'));
        self::assertSame('301824', FixtureNameAnonymizer::bareId('tvdb:301824'));

        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['guid' => 'plex://movie/5d77686c103a2d001f571373']);
        $redactor = new FixtureRedactor([], [], [], [], $anonymizer->idSubstitutions());

        $rewritten = self::stringAt(
            $redactor->redact(['guid' => 'plex://movie/5d77686c103a2d001f571373']),
            'guid',
        );

        self::assertStringStartsWith('plex://movie/', $rewritten);
        self::assertStringNotContainsString('5d77686c', $rewritten);
        self::assertSame(strlen('plex://movie/5d77686c103a2d001f571373'), strlen($rewritten));
    }

    /**
     *  A year in prose is a year, even when some other title's id is that number.
     *
     * The mint preserves years, but only inside a value it MINTED. Three album folders in
     * the corpus were shaped `_ (2019)`. One punctuation character, a space, a year. No
     * letter, so the segment eligibility rejected them, so nothing minted them, so the raw
     * id map met the year with no protection at all and `(2019)` was committed as `(3319)`.
     * All three were real release years; the recording confirmed it.
     *
     * The id FIELD still takes the full map, because `"tvdbId": 2019` is an id whatever it
     * looks like. What changed is that prose does not.
     */
    public function testAYearInAnUnmintedValueSurvivesAnIdOfTheSameNumber(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['other' => ['tmdbId' => 2019]]);
        self::assertArrayHasKey('2019', $anonymizer->idSubstitutions(), 'The premise: 2019 is a real id here.');

        $redactor = new FixtureRedactor(
            [],
            [],
            [],
            $anonymizer->substitutions(),
            $anonymizer->idSubstitutions(),
        );

        // `_ (2019)` has no letter, so no segment eligibility ever minted it, which is
        // exactly the value that reached the substitution unprotected.
        $rewritten = $redactor->redact([
            'Path'   => '/fixtures/media/Music/An Artist/_ (2019)',
            'tmdbId' => 2019,
        ]);

        self::assertStringEndsWith('_ (2019)', self::stringAt($rewritten, 'Path'));

        self::assertIsArray($rewritten);
        self::assertNotSame(2019, $rewritten['tmdbId'] ?? null, 'The id field is still anonymized.');
    }

    /**
     *  An id spelled in WORDS is scrambled in words. A Wikipedia article slug under
     * `ProviderIds` is an external id by position and a title by content, and the
     * marker-preserving rule must not spare it: there are no digits after the leading
     * letters, so there is no marker to keep.
     */
    public function testAnIdentifierWithNoDigitsIsScrambledEntirely(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['ProviderIds' => ['Wikipedia' => 'All_You_Need_Is_Kill']]);

        $mapped = $anonymizer->idSubstitutions()['All_You_Need_Is_Kill'] ?? '';

        self::assertNotSame('', $mapped);
        self::assertStringNotContainsString('You', $mapped);
        self::assertStringNotContainsString('Kill', $mapped);
        self::assertSame(1, preg_match('/^[A-Za-z]{3}_[A-Za-z]{3}_[A-Za-z]{4}_[A-Za-z]{2}_[A-Za-z]{4}$/', $mapped));
    }

    /**
     *  An absolute outbound URL is replaced, not substituted.
     *
     * `chartsite.example/<Artist-name>/Alben/<Album>-125694` spells the artist the way the
     * destination site spells it, which is never the way the payload does. So a
     * substitution map built from the payload's own strings cannot possibly match it. A
     * relative URL under the same key is the product's own artwork route and stays.
     */
    public function testAnAbsoluteLinkIsReplacedWhileARelativeOneIsKept(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'links'  => [['url' => 'https://chartsite.example/Quarry-lights/Alben/Harbour-lanterns-125694']],
            'images' => [['url' => '/MediaCover/1/poster.jpg?lastWrite=639083419282229912']],
        ]);
        $redactor = new FixtureRedactor(
            [],
            [],
            [],
            $anonymizer->substitutions(),
            $anonymizer->idSubstitutions(),
            $anonymizer->urlSubstitutions(),
        );

        $rewritten = $redactor->redact([
            'links'  => [['url' => 'https://chartsite.example/Quarry-lights/Alben/Harbour-lanterns-125694']],
            'images' => [['url' => '/MediaCover/1/poster.jpg?lastWrite=639083419282229912']],
        ]);

        $link = self::stringAt($rewritten, 'links', 0, 'url');
        self::assertStringStartsWith('https://link.fixture/', $link);
        self::assertStringNotContainsString('Quarry', $link);
        self::assertStringNotContainsString('chartsite.example', $link);
        self::assertSame(
            strlen('https://chartsite.example/Quarry-lights/Alben/Harbour-lanterns-125694')
            - strlen('chartsite.example') + strlen('link.fixture'),
            strlen($link),
            'Same shape apart from the host it now names.',
        );

        self::assertSame(
            '/MediaCover/1/poster.jpg?lastWrite=639083419282229912',
            self::stringAt($rewritten, 'images', 0, 'url'),
            'Nobody\'s data in a relative artwork route.',
        );
    }

    /**
     * A long number is NOT a year and must not be spared by the year rule. The guard on
     * both sides of the match is what keeps `301824` from being read as `30` + `1824`.
     */
    public function testALongNumberIsNotMistakenForAYear(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'Serial 301824 Thing']);

        self::assertStringNotContainsString('1824', $anonymizer->substitutions()['Serial 301824 Thing']);
    }

    /**
     * Paths are harvested SEGMENT by segment below a configured media root, so the folder
     * layout goes with the titles. Structure above the root is not the user's.
     */
    public function testEveryFolderAndFileNameBelowTheMediaRootIsHarvested(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['path' => '/mnt/media/Series/Kids Shows/Season 01/Episode Name.mkv']);

        $reals = $anonymizer->reals();

        self::assertContains('Kids Shows', $reals);
        self::assertContains('Season 01', $reals);
        self::assertContains('Episode Name', $reals, 'The stem is harvested...');
        self::assertNotContains('Episode Name.mkv', $reals, '...and the extension is left as format.');
    }

    /**
     *  A DIRECTORY whose name contains dots is not a filename with a huge extension.
     *
     * The last segment of a path has its extension stripped before harvesting, and the rule
     * was "cut at the last dot". An album directory called `...And Justice for All (1988)`
     * was therefore cut at its third character; the `..` that survived failed every
     * eligibility test, and the whole music library's album folders went unharvested. What
     * got committed was each folder title with only its inner words replaced. By whatever
     * happened to be in the map from elsewhere. And its year scrambled by an unrelated id
     * that matched those four digits. Nothing failed; the only visible symptom was a count
     * of committed `(NNNN)` runs that were not years.
     */
    public function testADirectoryNameFullOfDotsIsHarvestedWhole(): void
    {
        $album = '...And Justice for All (1988)';

        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['Path' => '/mnt/media/Music/Some Band/' . $album]);

        self::assertContains($album, $anonymizer->reals());

        $pseudonym = $anonymizer->substitutions()[$album];
        self::assertStringStartsWith('...', $pseudonym, 'The dots are punctuation and stay.');
        self::assertStringContainsString('(1988)', $pseudonym, 'And the year is a year.');
        self::assertStringNotContainsString('Justice', $pseudonym);
        self::assertSame(strlen($album), strlen($pseudonym));
    }

    /**
     *  A bare generic folder label is NOT harvested. And that is not a shortcut, it is a
     * correction. Substituting `Series` rewrote the word wherever else it appeared
     * (`SeriesName` is a Jellyfin FIELD name) and made the leak check refuse every fixture
     * in a run, because `seriesId` contains it. A whole recording session was lost that way.
     *
     * A segment earns substitution by looking like a name: a space, a digit, or length.
     */
    public function testABareGenericFolderLabelIsLeftAlone(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['path' => '/mnt/media/Series/Videos/Music/Kids/Quarry Lights/TV-MAIN-SD/x.mkv']);

        $reals = $anonymizer->reals();

        foreach (['Series', 'Videos', 'Music', 'Kids'] as $structural) {
            self::assertNotContains($structural, $reals);
        }
        self::assertContains('Quarry Lights', $reals, 'Long enough to be somebody rather than a folder label.');
        self::assertContains('TV-MAIN-SD', $reals, 'Long enough too.');
    }

    /**
     * And the enum-ish vocabulary a product picks is not a name either. `albumType` is
     * literally `"Album"` on Lidarr, and harvesting that poisoned the same two mechanisms.
     */
    public function testProductVocabularyIsNotTreatedAsAName(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['albumType' => 'Album', 'edition' => 'Extended Cut']);

        self::assertSame([], $anonymizer->reals());
    }

    public function testAPathOutsideEveryConfiguredRootIsLeftAlone(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['path' => '/var/lib/jellyfin/config/system.xml']);

        self::assertSame([], $anonymizer->reals(), 'That is the server\'s own directory, not the library.');
    }

    /**
     *  The same map reaches the URL and the body, because both go through the redactor.
     * `NameStartsWith=Quarry Lights` is a replay lookup key: a name that changed in one and
     * not the other would leave the test asking for something no recording answers.
     */
    public function testTheMapRewritesTheRequestUrlAndTheBodyIdentically(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['artistName' => 'Quarry Lights']);
        $redactor = new FixtureRedactor([], [], [], $anonymizer->substitutions());
        $pseudonym = $anonymizer->substitutions()['Quarry Lights'];

        self::assertSame(
            'http://jellyfin.fixture/Items?NameStartsWith=' . $pseudonym,
            $redactor->redactUrl('http://jellyfin.fixture/Items?NameStartsWith=Quarry Lights'),
        );
        self::assertSame(['Name' => $pseudonym], $redactor->redact(['Name' => 'Quarry Lights']));
    }

    /**
     *  Under a name key, two characters is enough. Letters or not.
     *
     * The four-character-and-a-letter bar came from the path harvester, where it earns its
     * place sparing folder labels. Applied to name-keyed values it was simply wrong, and
     * the corpus showed it: `BT` is an artist, `11.22.63` is a series, and a three-letter
     * `releaseGroup` is a scene group. All three sat in the committed fixtures unchanged
     * because a rule written for paths was reused where nothing needed guessing. The
     * server had already said the value was a name.
     */
    public function testAShortOrLetterlessNameKeyValueIsStillSubstituted(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['AlbumArtist' => 'BT', 'title' => '11.22.63', 'releaseGroup' => 'EbP']);
        $names = $anonymizer->substitutions();

        self::assertArrayHasKey('BT', $names);
        self::assertSame(1, preg_match('/^[A-Z]{2}$/', $names['BT']));

        self::assertArrayHasKey('11.22.63', $names);
        self::assertNotSame('11.22.63', $names['11.22.63']);
        self::assertSame(1, preg_match('/^\d\d\.\d\d\.\d\d$/', $names['11.22.63']), 'Digits and dots, same shape.');

        self::assertArrayHasKey('EbP', $names);
        self::assertSame(1, preg_match('/^[A-Z][a-z][A-Z]$/', $names['EbP']));

        self::assertTrue(FixtureNameAnonymizer::isAnonymizableName('BT'));
        self::assertTrue(FixtureNameAnonymizer::isAnonymizableName('11.22.63'));
        self::assertFalse(
            FixtureNameAnonymizer::isAnonymizableName('-'),
            'Nothing a same-shape pseudonym could change; calling it a candidate only fails the check forever.',
        );

        //  And the REDACTOR has to carry it through. It keeps its own floor. A two-
        // character credential would rewrite a payload into confetti. And applying that
        // one to names left every short artist in the corpus real while the map above
        // said otherwise. Minting a pseudonym nothing substitutes is worse than not
        // minting it, because it looks done.
        $redactor = new FixtureRedactor([], [], [], $names);
        self::assertSame(
            ['AlbumArtist' => $names['BT'], 'releaseGroup' => $names['EbP']],
            $redactor->redact(['AlbumArtist' => 'BT', 'releaseGroup' => 'EbP']),
        );
    }

    /**
     *  A name key can still hold the product's own words, and those are not names.
     *
     * Jellyfin titles a video stream `1080p HEVC` under `Title` and Servarr will put `x265`
     * in one. Minting those does two kinds of damage: the word is rewritten wherever else
     * it appears, and the leak check then finds `1080p` inside `[Bluray-1080p]`, which the
     * filename mint preserves on purpose. And refuses the fixture. A dry run came back
     * with fifteen refusals reading `1080p survived redaction`, every one of them the
     * anonymizer objecting to its own correct output.
     *
     * A file extension counts for the same reason: once a name may be two characters long,
     * a three-letter name spelling `srt` rewrites the extension of every subtitle path.
     */
    public function testFormatVocabularyUnderANameKeyIsNotTreatedAsAName(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'Title'        => '1080p HEVC',
            'releaseGroup' => 'x265',
            'title'        => '[Bluray-1080p][DTS 5.1]',
            'Name'         => 'srt',
        ]);

        self::assertSame([], $anonymizer->reals());
        self::assertSame([], $anonymizer->substitutions());

        self::assertTrue(FixtureNameAnonymizer::isFormatVocabulary('1080p'));
        self::assertTrue(FixtureNameAnonymizer::isFormatVocabulary('1080p HEVC'));
        self::assertTrue(FixtureNameAnonymizer::isFormatVocabulary('srt'));
        self::assertFalse(
            FixtureNameAnonymizer::isFormatVocabulary('Japanese [Original]'),
            'A title that merely mentions a bracket is still a title.',
        );
    }

    /**
     * The path bar is unchanged, and that is the point of splitting the two rules: in a
     * path nothing has told us the segment is a name, so it still has to look like one.
     */
    public function testThePathSegmentBarIsUnchanged(): void
    {
        self::assertFalse(FixtureNameAnonymizer::isAnonymizableSegment('BT'));
        self::assertFalse(FixtureNameAnonymizer::isAnonymizableSegment('Music'));
        self::assertTrue(FixtureNameAnonymizer::isAnonymizableSegment('Season 01'));
        self::assertTrue(FixtureNameAnonymizer::isAnonymizableSegment('Quarry Lights'));
    }

    /**
     * A year or a count is not an id and is not harvested: those are what the parser
     * assertions are built on and must survive intact.
     */
    public function testYearsAndCountsAreNeverHarvested(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'year'             => 2016,
            'episodeFileCount' => 13,
            // A genuinely opaque server handle, and one that stays vocabulary.
            // `PresentationUniqueKey` used to sit here and has moved to the id keys: on
            // Emby it spells out the item's real provider id.
            'ETag'             => 'abcdef0123456789',
        ]);

        self::assertSame([], $anonymizer->reals());
        self::assertSame([], $anonymizer->realIds());
    }

    /**
     * A list-valued name field. `Taglines` is harvested entry by entry rather than
     * skipped for not being a string.
     */
    public function testAListOfNamesIsHarvestedEntryByEntry(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['Taglines' => ['First Line Here', 'Second Line Here']]);

        self::assertContains('First Line Here', $anonymizer->reals());
        self::assertContains('Second Line Here', $anonymizer->reals());
    }

    /**
     * Names nested inside lists of objects are reached. A Servarr item's
     * `alternateTitles[].title` is exactly that shape.
     */
    public function testNamesNestedInsideListsOfObjectsAreReached(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['alternateTitles' => [['title' => 'Another Name For It']]]);

        self::assertContains('Another Name For It', $anonymizer->reals());
    }

    /**
     * Multi-byte text keeps its non-ASCII characters: substituting the tail bytes of a
     * UTF-8 sequence individually would produce a file that is not valid JSON.
     */
    public function testMultiByteTextStaysValidUtf8(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'Amélie Poulain']);

        $pseudonym = $anonymizer->substitutions()['Amélie Poulain'];

        self::assertNotFalse(json_encode($pseudonym), 'A mangled UTF-8 sequence cannot be encoded.');
        self::assertSame(strlen('Amélie Poulain'), strlen($pseudonym));
        self::assertSame(mb_strlen('Amélie Poulain'), mb_strlen($pseudonym));
    }

    /**
     *  A title written entirely in a non-Latin script is anonymized like any other.
     *
     * The first implementation passed non-ASCII bytes through, which meant the one kind of
     * title that stands out most. `ひゃくえむ。` was the one kind left untouched. Byte
     * width is preserved so the shape guarantee still holds.
     */
    public function testANonLatinTitleIsAnonymizedRatherThanPassedThrough(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['OriginalTitle' => 'ひゃくえむ。']);

        $pseudonym = $anonymizer->substitutions()['ひゃくえむ。'] ?? '';

        self::assertNotSame('ひゃくえむ。', $pseudonym);
        self::assertStringNotContainsString('ひゃ', $pseudonym);
        self::assertSame(strlen('ひゃくえむ。'), strlen($pseudonym), 'Same bytes...');
        self::assertSame(mb_strlen('ひゃくえむ。'), mb_strlen($pseudonym), '...and the same characters.');
        self::assertNotFalse(json_encode($pseudonym));
    }

    /**
     *  A PATH under a name key is harvested as segments, never as one string.
     *
     * Radarr's `folderName` and Jellyfin's `Path` are absolute paths sitting under
     * name-ish keys. Minting one whole produced a pseudonym for the ROOT as well, so
     * substitution rewrote `/srv/library/media` before the root rewrite ever saw it. And
     * every path assertion in the suite then failed on a fixture that no longer began with
     * the placeholder root.
     */
    public function testAnAbsolutePathUnderANameKeyIsHarvestedAsSegments(): void
    {
        // `title` is a genuine NAME key, so this exercises the reroute rather than the
        // path-key path. Radarr's `folderName` and Jellyfin's `Path` have since been moved
        // to PATH_KEYS outright, and the guard stays as the answer for the next name key
        // that turns out to hold a path.
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['title' => '/mnt/media/Videos/Some Movie (2009)/Some Movie (2009).mkv']);

        $reals = $anonymizer->reals();

        self::assertContains('Some Movie (2009)', $reals);
        self::assertNotContains(
            '/mnt/media/Videos/Some Movie (2009)/Some Movie (2009).mkv',
            $reals,
            'Minting the whole path mints the root with it.',
        );
        foreach ($reals as $real) {
            self::assertStringNotContainsString('/mnt/media', $real);
        }
    }

    /**
     *  A URL's path never reaches a filesystem path.
     *
     * The two maps were one, and `strtr()` takes the longest key at each position: an
     * artist's link gave the map `/<artist>/`, which is longer than the bare `<artist>`
     * folder segment, so a committed Jellyfin `Path` came out with a URL's pseudonym spliced
     * into the middle of it. Anonymized correctly and structurally wrong. And only visible
     * at all because the published list spells a URL pseudonym with its slashes on.
     */
    public function testAUrlPseudonymIsNeverSubstitutedIntoAFilesystemPath(): void
    {
        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest([
            'links' => [['url' => 'https://artistsite.example/Quarrylights/']],
            'Path'  => '/mnt/media/Music/Quarrylights/An Album (2010)',
        ]);
        $redactor = new FixtureRedactor(
            [],
            [],
            ['/mnt/media' => '/fixtures/media'],
            $anonymizer->substitutions(),
            $anonymizer->idSubstitutions(),
            $anonymizer->urlSubstitutions(),
        );

        $path = self::stringAt(
            $redactor->redact(['Path' => '/mnt/media/Music/Quarrylights/An Album (2010)']),
            'Path',
        );

        self::assertStringStartsWith('/fixtures/media/', $path);
        self::assertStringNotContainsString('Quarrylights', $path);
        self::assertSame(
            substr_count('/fixtures/media/Music/Quarrylights/An Album (2010)', '/'),
            substr_count($path, '/'),
            'The segment keeps its place: a URL pseudonym carries slashes and would add two.',
        );
        self::assertArrayNotHasKey(
            '/Quarrylights/',
            $anonymizer->substitutions(),
            'A URL path is not in the name map at all.',
        );
        self::assertArrayHasKey('/Quarrylights/', $anonymizer->urlSubstitutions());
    }

    /**
     *  A renamed filename keeps everything a quality parser reads, and loses the rest.
     *
     * A Servarr filename is half title and half vocabulary: `[Bluray-1080p]`, `[DTS 5.1]`,
     * `[x265]`, `[10bit]`, `[HDR10]`, `[JA]` are the format, and they are exactly what the
     * code under test grades a file on. Scrambling them turned every recorded filename into
     * one no parser could read, which is the opposite of what a fixture is for.
     *
     * The trailing `-GROUP` is the other half. It is not format. It names a scene group
     * that a library can be fingerprinted from. So it goes, along with the title.
     */
    public function testAFilenameKeepsItsFormatTokensAndLosesItsTitleAndReleaseGroup(): void
    {
        $segment = 'Some Movie (2009) {tmdb-19913} [Bluray-1080p][DTS 5.1][x265][10bit][HDR10][JA][CMvN]-NTb';

        $anonymizer = new FixtureNameAnonymizer(['/mnt/media']);
        $anonymizer->harvest(['path' => '/mnt/media/Videos/' . $segment . '.mkv']);

        $pseudonym = $anonymizer->substitutions()[$segment] ?? '';
        self::assertNotSame('', $pseudonym);

        foreach (['[Bluray-1080p]', '[DTS 5.1]', '[x265]', '[10bit]', '[HDR10]', '[JA]', '[CMvN]', '(2009)'] as $token) {
            self::assertStringContainsString($token, $pseudonym, $token . ' is format, and a parser reads it.');
        }

        self::assertStringNotContainsString('Some Movie', $pseudonym);
        self::assertStringNotContainsString('19913', $pseudonym, 'The tmdb id inside the token is mapped.');
        self::assertStringContainsString('{tmdb-', $pseudonym, 'The token frame still parses.');
        self::assertStringNotContainsString('-NTb', $pseudonym, 'A release group is not format.');
        self::assertSame(strlen($segment), strlen($pseudonym));
    }

    /**
     *  A Plex person is a name because of the key ABOVE it.
     *
     * `Role`, `Director`, `Writer`, `Producer`, `Label` and `Collection` are lists of
     * `{tag, role}`, and `tag` alone says nothing. The identical shape under `Genre` and
     * `Country` holds "Animation" and "Japan", which are the product's words. Reading the
     * child key without its parent gets one of those two wrong whichever way it is decided.
     */
    public function testAPlexTagIsANameUnderAPersonAndVocabularyUnderAGenre(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest([
            'Role'    => [['tag' => 'Kim Seong-min', 'role' => 'Narrator Person']],
            'Genre'   => [['tag' => 'Animation']],
            'Country' => [['tag' => 'Japan']],
        ]);

        $reals = $anonymizer->reals();

        self::assertContains('Kim Seong-min', $reals);
        self::assertContains('Narrator Person', $reals);
        self::assertNotContains('Animation', $reals);
        self::assertNotContains('Japan', $reals);
    }

    /**
     * The committed side is the pseudonyms alone, sorted. No original ever reaches the
     * file the inventory test reads.
     */
    public function testThePublishedListHoldsPseudonymsOnlyAndIsSorted(): void
    {
        $anonymizer = new FixtureNameAnonymizer([]);
        $anonymizer->harvest(['title' => 'Zulu Title', 'Name' => 'Alpha Title']);

        $pseudonyms = $anonymizer->pseudonyms();
        $sorted = $pseudonyms;
        sort($sorted);

        self::assertSame($sorted, $pseudonyms);
        self::assertNotContains('Zulu Title', $pseudonyms);
        self::assertNotContains('Alpha Title', $pseudonyms);
    }

    /**
     * The string a redacted payload holds at a nested position.
     *
     * `redact()` returns `mixed` by design. It walks whatever a server sent. So every
     * assertion about one value would otherwise open with three lines of narrowing.
     */
    private static function stringAt(mixed $node, string|int ...$keys): string
    {
        foreach ($keys as $key) {
            self::assertIsArray($node, 'Expected an array at ' . $key . '.');
            self::assertArrayHasKey($key, $node);
            $node = $node[$key];
        }
        self::assertIsString($node);

        return $node;
    }
}
