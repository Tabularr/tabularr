<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\FixtureRedactor;

/**
 * {@see FixtureRedactor} is the one thing standing between a live API key and a committed
 * file, so it is tested for both halves of its job: erasing what must not be there, and
 * leaving intact everything the fixture exists to prove.
 *
 * The second half is the one that rots quietly. A redactor that blanks a path, drops a key
 * or collapses a list still produces a file that parses, and every contract test around it
 * keeps passing while proving nothing.
 */
final class FixtureRedactorTest extends TestCase
{
    public function testASecretIsErasedWhereverItAppearsIncludingInsideALongerString(): void
    {
        $redactor = new FixtureRedactor(FixtureRedactor::secrets(['s3cret-api-key']));

        $out = $redactor->redact([
            'header' => 'X-Api-Key: s3cret-api-key',
            'nested' => ['deep' => ['value' => 's3cret-api-key']],
        ]);

        self::assertSame([
            'header' => 'X-Api-Key: [redacted]',
            'nested' => ['deep' => ['value' => '[redacted]']],
        ], $out);
    }

    /**
     *  Longest first. A short secret that is a prefix of a long one would otherwise be
     * substituted inside it, leaving the long one's tail in the file. A partial credential
     * is still a credential.
     */
    public function testTheLongestSecretIsSubstitutedFirstSoNoTailSurvives(): void
    {
        $redactor = new FixtureRedactor(FixtureRedactor::secrets(['abcd', 'abcdefghijkl']));

        self::assertSame('[redacted]', $redactor->redactString('abcdefghijkl'));
    }

    /**
     * A two-character "secret" would rewrite the payload into confetti, and nothing this
     * app treats as a credential or a host is that short.
     */
    public function testAnImplausiblyShortSecretIsIgnoredRatherThanAppliedEverywhere(): void
    {
        $redactor = new FixtureRedactor(FixtureRedactor::secrets(['ab']));

        self::assertSame('abracadabra', $redactor->redactString('abracadabra'));
    }

    public function testAHostIsRewrittenToItsCanonicalFormRatherThanErased(): void
    {
        $redactor = new FixtureRedactor(['http://box.example:8989' => 'http://sonarr.fixture']);

        self::assertSame(
            'http://sonarr.fixture/api/v3/series/1',
            $redactor->redactString('http://box.example:8989/api/v3/series/1'),
        );
    }

    /**
     * A value under a credential-shaped key goes even when its content was never on the
     * caller's list. A server can hand back a credential nobody sent it.
     */
    public function testAValueUnderACredentialShapedKeyIsErasedByNameAlone(): void
    {
        $redactor = new FixtureRedactor([], ['apikey', 'machineidentifier']);

        $out = $redactor->redact([
            'ApiKey' => 'never-seen-before',
            'machineIdentifier' => 'a1b2c3',
            'title' => 'kept',
        ]);

        self::assertSame([
            'ApiKey' => '[redacted]',
            'machineIdentifier' => '[redacted]',
            'title' => 'kept',
        ], $out);
    }

    /** An object under an erased key goes whole, since its children are keyed by nothing the lists name. */
    public function testAnObjectUnderAnErasedKeyIsErasedWhole(): void
    {
        $redactor = new FixtureRedactor([], ['overviews']);

        $out = $redactor->redact(['overviews' => ['eng' => 'text', 'fra' => 'texte'], 'title' => 'kept']);

        self::assertSame(['overviews' => '[redacted]', 'title' => 'kept'], $out);
    }

    /**
     *  The shape-preservation half. A path root is rewritten and the STRUCTURE BELOW IT is
     * kept verbatim. That structure is exactly what the path-matching code under test
     * consumes, so a redactor that blanked the whole path would leave the fixture parsing
     * and proving nothing.
     */
    public function testAPathRootIsRewrittenWhileTheStructureBelowItIsKept(): void
    {
        $redactor = new FixtureRedactor([], [], ['/mnt/user/Media' => '/fixtures/media']);

        self::assertSame(
            '/fixtures/media/Series/Show (2016)/Season 01/episode.mkv',
            $redactor->redactString('/mnt/user/Media/Series/Show (2016)/Season 01/episode.mkv'),
        );
    }

    /**
     * A path is not always the whole value: it turns up inside an error message, inside a
     * `sceneName`, inside a JSON blob a server embedded as a string. A prefix-only rewrite
     * left every one of those in the file.
     */
    public function testARootIsRewrittenInTheMIDDLEOfAValueNotOnlyAtItsStart(): void
    {
        $redactor = new FixtureRedactor([], [], ['/mnt/user/Media' => '/fixtures/media']);

        self::assertSame(
            'could not open /fixtures/media/Movies/a.mkv for reading',
            $redactor->redactString('could not open /mnt/user/Media/Movies/a.mkv for reading'),
        );
    }

    /**
     *  And a BACKSLASH root mid-value, which is the pair of blind spots that lined up:
     * the redactor only looked at position zero, and the leak check compared raw bytes, so
     * a Windows path quoted inside a message went through both untouched.
     */
    public function testABackslashRootInTheMiddleOfAValueIsRewrittenAndNormalized(): void
    {
        $redactor = new FixtureRedactor([], [], ['Z:/Media' => '/fixtures/media']);

        self::assertSame(
            'failed on /fixtures/media/Movies/a.mkv (code 2)',
            $redactor->redactString('failed on Z:\Media\Movies\a.mkv (code 2)'),
        );
    }

    public function testEveryOccurrenceOfARootIsRewrittenNotJustTheFirst(): void
    {
        $redactor = new FixtureRedactor([], [], ['/mnt/media' => '/fixtures/media']);

        self::assertSame(
            'moved /fixtures/media/a.mkv to /fixtures/media/b.mkv',
            $redactor->redactString('moved /mnt/media/a.mkv to /mnt/media/b.mkv'),
        );
    }

    /**
     * The longest configured root wins, so a nested root cannot be swallowed by its parent
     * and silently lose a segment.
     */
    public function testTheLongestMatchingPathRootWins(): void
    {
        $redactor = new FixtureRedactor([], [], [
            '/mnt/user' => '/fixtures/other',
            '/mnt/user/Media' => '/fixtures/media',
        ]);

        self::assertSame('/fixtures/media/Movies/a.mkv', $redactor->redactString('/mnt/user/Media/Movies/a.mkv'));
    }

    /**
     * The same share reaches Plex as `/mnt/user/media` and Windows as `Z:\Media`; a match
     * that only worked in one case would leave the other in the file.
     */
    public function testPathRootsMatchRegardlessOfCaseOrSeparator(): void
    {
        $redactor = new FixtureRedactor([], [], ['Z:/Media' => '/fixtures/media']);

        self::assertSame('/fixtures/media/Movies/a.mkv', $redactor->redactString('z:\\media\\Movies\\a.mkv'));
    }

    /**
     *  A name is substituted where it sits under a NAME-BEARING KEY, and nowhere else.
     *
     * Blind string replacement was the first attempt and it was wrong twice over. The
     * user's Jellyfin libraries are called `Movies` and `Music`, so the map rewrote
     * `/Library/VirtualFolders` into `/Vvigary/VirtualFolders`, `"Type": "Movie"` into
     * gibberish, and `Fields=…,Genres,…` into a field list no server understands. Turning
     * the API's own vocabulary into noise inside the very files that exist to record what
     * the API says. A name is a name under `Name`; under `Type` it is the product's word.
     */
    public function testANameIsSubstitutedOnlyUnderAKeyThatHoldsAName(): void
    {
        $redactor = new FixtureRedactor([], [], [], ['Movies' => 'Xxxxxx']);

        self::assertSame(
            ['Name' => 'Xxxxxx', 'Type' => 'Movies', 'Movies' => 'Movies'],
            $redactor->redact(['Name' => 'Movies', 'Type' => 'Movies', 'Movies' => 'Movies']),
        );
    }

    /**
     * A list under a name key inherits its standing. `Taglines` holds names, `Locations`
     * holds paths. So the entries are substituted rather than skipped for not being
     * directly under the key.
     */
    public function testAListUnderANameKeyHasItsEntriesSubstituted(): void
    {
        $redactor = new FixtureRedactor([], [], [], ['Some Tagline' => 'Xxxx Xxxxxxx']);

        self::assertSame(
            ['Taglines' => ['Xxxx Xxxxxxx'], 'Other' => ['Some Tagline']],
            $redactor->redact(['Taglines' => ['Some Tagline'], 'Other' => ['Some Tagline']]),
        );
    }

    /**
     *  In a URL, the name reaches the query VALUE and nothing else. The artist a lookup
     * filters on has to change identically in the URL and the body, because that URL is the
     * replay key.
     */
    public function testANameRewritesAQueryValueAndLeavesTheRouteAndParameterNameAlone(): void
    {
        $redactor = new FixtureRedactor([], [], [], ['Quarry Lights' => 'Memixjpxj']);

        self::assertSame(
            'http://jellyfin.fixture/Library/Items?NameStartsWith=Memixjpxj&IncludeItemTypes=MusicArtist',
            $redactor->redactUrl('http://jellyfin.fixture/Library/Items?NameStartsWith=Quarry Lights&IncludeItemTypes=MusicArtist'),
        );
    }

    /**
     *  And a value that is the API's OWN vocabulary is left alone, even though it is a
     * value.
     *
     * `Fields=Path,MediaSources,Genres,RemoteTrailers` is the client's field list. A name
     * map that reached it rewrote `Genres` into `Zpcsms` and produced a recorded request no
     * server would understand. So only the search parameters take the name pass.
     */
    public function testAFieldListInAQueryValueIsNotTreatedAsAName(): void
    {
        $redactor = new FixtureRedactor([], [], [], ['Genres' => 'Zpcsms']);

        self::assertSame(
            'http://jellyfin.fixture/Items?Fields=Path,MediaSources,Genres&NameStartsWith=Zpcsms',
            $redactor->redactUrl('http://jellyfin.fixture/Items?Fields=Path,MediaSources,Genres&NameStartsWith=Genres'),
        );
    }

    /**
     * A name reaches a URL percent-encoded, and the encoded form is registered as its own
     * pair. So the query changes without the URL being taken apart and rebuilt, which is
     * what would risk changing the replay key's encoding.
     */
    public function testAPercentEncodedNameInAQueryValueIsRewrittenToo(): void
    {
        $redactor = new FixtureRedactor([], [], [], ['Depeche Mode' => 'Xxxxxxx Xxxx']);

        self::assertSame(
            'http://emby.fixture/Items?NameStartsWith=Xxxxxxx+Xxxx',
            $redactor->redactUrl('http://emby.fixture/Items?NameStartsWith=Depeche+Mode'),
        );
    }

    public function testACredentialInAQueryStringIsStrippedEvenWhenItsValueWasUnknown(): void
    {
        $redactor = new FixtureRedactor();

        self::assertSame(
            'http://plex.fixture/library/sections?X-Plex-Token=[redacted]&type=1',
            $redactor->redactString('http://plex.fixture/library/sections?X-Plex-Token=abc123&type=1'),
        );
    }

    public function testAnEmailAddressIsReplacedWhereverItTurnsUp(): void
    {
        $redactor = new FixtureRedactor();

        self::assertSame('owner: [redacted-email]', $redactor->redactString('owner: someone@example.com'));
    }

    /**
     * Non-string leaves are handed back untouched: an int that became a string, or a bool
     * that became "1", is a shape change, and the whole point is that there are none.
     */
    public function testNonStringValuesKeepTheirTypes(): void
    {
        $redactor = new FixtureRedactor(FixtureRedactor::secrets(['s3cret-api-key']));

        self::assertSame(
            ['size' => 1_890_973_252, 'monitored' => true, 'ratings' => null, 'score' => 6.6],
            $redactor->redact(['size' => 1_890_973_252, 'monitored' => true, 'ratings' => null, 'score' => 6.6]),
        );
    }

    /**
     * Lists keep their length and their ordering. A redactor that de-duplicated or dropped
     * entries would break every pagination and batching assertion downstream.
     */
    public function testListsKeepTheirLengthAndOrder(): void
    {
        $redactor = new FixtureRedactor(FixtureRedactor::secrets(['s3cret-api-key']));

        self::assertSame(
            [['id' => 3], ['id' => 1], ['id' => 3]],
            $redactor->redact([['id' => 3], ['id' => 1], ['id' => 3]]),
        );
    }

    /**
     * Keys are redacted too: a map keyed by a host or a path leaks just as much as a value.
     */
    public function testAKeyThatIsItselfASecretIsRewritten(): void
    {
        $redactor = new FixtureRedactor([], [], ['/mnt/user/Media' => '/fixtures/media']);

        self::assertSame(
            ['/fixtures/media/Movies' => 1],
            $redactor->redact(['/mnt/user/Media/Movies' => 1]),
        );
    }
}
