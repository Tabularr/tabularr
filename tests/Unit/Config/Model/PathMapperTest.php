<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use App\Config\Model\PathMapper;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

final class PathMapperTest extends TestCase
{
    public function testIdentityWhenNoRules(): void
    {
        $mapper = new PathMapper([]);
        self::assertSame('/media/movies/Dune (2021)/Dune.mkv', $mapper->toLocal('/media/movies/Dune (2021)/Dune.mkv'));
    }

    public function testMapsRemotePrefixToLocal(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/srv/library/media'],
        ]);
        self::assertSame('/srv/library/media/Videos/A.mkv', $mapper->toLocal('/data/Videos/A.mkv'));
    }

    public function testLongestRemotePrefixWins(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/short'],
            ['remote' => '/data/movies', 'local' => '/long/movies'],
        ]);
        self::assertSame('/long/movies/A.mkv', $mapper->toLocal('/data/movies/A.mkv'));
        self::assertSame('/short/shows/B.mkv', $mapper->toLocal('/data/shows/B.mkv'));
    }

    public function testToleratesWindowsSlashesOnInput(): void
    {
        $mapper = new PathMapper([
            ['remote' => 'D:/data', 'local' => '/media'],
        ]);
        self::assertSame('/media/Videos/A.mkv', $mapper->toLocal('D:\\data\\Videos\\A.mkv'));
    }

    public function testUnmatchedPathIsReturnedUnchanged(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/media'],
        ]);
        self::assertSame('/other/A.mkv', $mapper->toLocal('/other/A.mkv'));
    }

    /** A Windows service reports its own spelling, which need not match the rule's case. */
    public function testAWindowsRemotePrefixMatchesInAnyCase(): void
    {
        $mapper = new PathMapper([
            ['remote' => 'd:\\media', 'local' => '/mnt/media'],
            ['remote' => '\\\\nas\\Share', 'local' => '/mnt/share'],
        ]);

        self::assertSame(['/mnt/media/Movies/Film.mkv'], $mapper->toLocalCandidates('D:\\Media\\Movies\\Film.mkv'));
        self::assertSame(['/mnt/share/TV/Show.mkv'], $mapper->toLocalCandidates('\\\\NAS\\share\\TV\\Show.mkv'));
        self::assertSame(['D:\\MediaX\\Film.mkv'], $mapper->toLocalCandidates('D:\\MediaX\\Film.mkv'), 'The boundary still holds.');
    }

    /** A POSIX name is case-sensitive, so `/Data` is another directory than `/data`. */
    public function testAPosixRemotePrefixMatchesOnlyInItsOwnCase(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/media'],
        ]);

        self::assertSame(['/Data/A.mkv'], $mapper->toLocalCandidates('/Data/A.mkv'));
    }

    public function testPrefixBoundaryIsRespected(): void
    {
        // "/data2" must not match the "/data" rule.
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/media'],
        ]);
        self::assertSame('/data2/A.mkv', $mapper->toLocal('/data2/A.mkv'));
    }

    /**
     * The case the whole candidate list exists for.
     *
     * One server exports `/srv/library/media`; this machine reaches parts of that tree
     * through a mapped drive, another mapped drive and a UNC share. All three rules are
     * correct, for different files, and nothing in the remote path says which. A mapper
     * that answers with one of them makes the other two configured-but-dead, which is
     * exactly what left a Radarr library with 1025 files and zero matches.
     */
    public function testEveryRuleSharingARemotePrefixIsOfferedAsACandidate(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media'],
            ['remote' => '/srv/library/media', 'local' => 'Z:'],
            ['remote' => '/srv/library/media', 'local' => 'V:'],
        ]);

        self::assertSame(
            [
                '//RaiDrive-Administrator/media/Videos/Anime/A.mkv',
                'Z:/Videos/Anime/A.mkv',
                'V:/Videos/Anime/A.mkv',
            ],
            $mapper->toLocalCandidates('/srv/library/media/Videos/Anime/A.mkv'),
        );
    }

    public function testToLocalIsTheFirstCandidate(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/first'],
            ['remote' => '/data', 'local' => '/second'],
        ]);

        self::assertSame('/first/A.mkv', $mapper->toLocal('/data/A.mkv'));
        self::assertSame(['/first/A.mkv', '/second/A.mkv'], $mapper->toLocalCandidates('/data/A.mkv'));
    }

    /**
     * Nested prefixes still order longest-first, and the shorter rule is a REAL second
     * candidate rather than a shadowed one: `/data/movies` mounted separately does not
     * stop `/data` from also being a valid route to the same file.
     */
    public function testNestedPrefixesAreOrderedLongestFirstAndBothOffered(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/short'],
            ['remote' => '/data/movies', 'local' => '/long'],
        ]);

        self::assertSame(
            ['/long/A.mkv', '/short/movies/A.mkv'],
            $mapper->toLocalCandidates('/data/movies/A.mkv'),
        );
        self::assertSame(['/short/shows/B.mkv'], $mapper->toLocalCandidates('/data/shows/B.mkv'));
    }

    /**
     * No rules is not "no candidates". It is the identity mapping, which is one
     * candidate. Callers loop over the list unconditionally; an empty list there would
     * turn the commonest configuration (app and server agree on paths) into a total miss.
     */
    public function testCandidatesFallBackToTheInputItself(): void
    {
        self::assertSame(['/media/A.mkv'], (new PathMapper([]))->toLocalCandidates('/media/A.mkv'));

        $mapper = new PathMapper([['remote' => '/data', 'local' => '/media']]);
        self::assertSame(['/other/A.mkv'], $mapper->toLocalCandidates('/other/A.mkv'));
    }

    /**
     * Two rules that land on the same local path are one candidate. The duplicate would
     * otherwise buy a second identical database query per file.
     */
    public function testIdenticalTranslationsAreCollapsed(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data', 'local' => '/media'],
            ['remote' => '/data', 'local' => '/media/'],
        ]);

        self::assertSame(['/media/A.mkv'], $mapper->toLocalCandidates('/data/A.mkv'));
    }

    /**
     * The inverse, which is how a local path is looked up in a catalog keyed by the
     * remote's own paths. A Radarr bulk pull, where translating the catalog instead
     * would mean re-indexing tens of thousands of items to answer one question.
     */
    public function testToRemoteCandidatesTranslatesALocalPathBack(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/srv/library/media', 'local' => 'Z:'],
        ]);

        self::assertSame(
            ['/srv/library/media/Videos/Anime/A.mkv'],
            $mapper->toRemoteCandidates('Z:/Videos/Anime/A.mkv'),
        );
    }

    /**
     * Several local routes to one remote tree collapse to the one remote path, and a
     * local path belonging to a different rule gets that rule's answer, not the first.
     */
    public function testToRemoteCandidatesPicksTheRuleMatchingTheLocalPath(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media'],
            ['remote' => '/srv/library/media', 'local' => 'Z:'],
            ['remote' => '/other', 'local' => 'V:'],
        ]);

        self::assertSame(['/srv/library/media/Videos/German/A.mkv'], $mapper->toRemoteCandidates('//RaiDrive-Administrator/media/Videos/German/A.mkv'));
        self::assertSame(['/srv/library/media/Videos/Anime/A.mkv'], $mapper->toRemoteCandidates('Z:/Videos/Anime/A.mkv'));
        self::assertSame(['/other/Videos/Finnish/A.mkv'], $mapper->toRemoteCandidates('V:/Videos/Finnish/A.mkv'));
    }

    public function testToRemoteCandidatesToleratesTrailingSlashesAndBackslashes(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/media/', 'local' => 'Z:/'],
        ]);

        self::assertSame(['/media/Videos/A.mkv'], $mapper->toRemoteCandidates('Z:\\Videos\\A.mkv'));
    }

    /**
     * A local path under no rule is its own remote candidate. The identity case, and the
     * only correct answer for a library the connection does not carry.
     */
    public function testToRemoteCandidatesFallsBackToTheInput(): void
    {
        $mapper = new PathMapper([['remote' => '/media', 'local' => 'Z:']]);

        self::assertSame(['T:/test/A.mkv'], $mapper->toRemoteCandidates('T:/test/A.mkv'));
        self::assertSame(['/anything'], (new PathMapper([]))->toRemoteCandidates('/anything'));
    }

    /**
     * Round trip: whatever a rule maps one way, the inverse maps back. Not a tautology.
     * The two directions sort by different prefix lengths and rtrim different sides.
     */
    public function testTheTwoDirectionsAgree(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media'],
            ['remote' => '/srv/library/media', 'local' => 'Z:'],
            ['remote' => '/srv/library/media', 'local' => 'V:'],
        ]);

        foreach ($mapper->toLocalCandidates('/srv/library/media/Videos/X/A.mkv') as $local) {
            self::assertContains(
                '/srv/library/media/Videos/X/A.mkv',
                $mapper->toRemoteCandidates($local),
                "The inverse of {$local} lost the remote path it came from.",
            );
        }
    }

    /**
     * The inverse direction sorts by LOCAL length, and nothing until now depended on it.
     *
     * Both rules match a path under `/media/movies`, and only the ordering says which one
     * a caller that takes the first candidate uses. Sorted the other way, or not sorted at
     * all. `/media` wins and every file under the separately-mounted subtree is asked for
     * by the wrong remote prefix. The remote catalog then answers "no such path" for a file
     * that is right there, which is the invisible half of a path-mapping miss: no error, no
     * warning, just a library that matches nothing.
     */
    public function testToRemoteCandidatesOrdersByLongestLocalPrefixFirst(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/short', 'local' => '/media'],
            ['remote' => '/long/movies', 'local' => '/media/movies'],
        ]);

        self::assertSame(
            ['/long/movies/A.mkv', '/short/movies/A.mkv'],
            $mapper->toRemoteCandidates('/media/movies/A.mkv'),
        );
        self::assertSame('/long/movies/A.mkv', $mapper->toRemoteCandidates('/media/movies/A.mkv')[0]);
    }

    /**
     * The boundary on the INVERSE side. `/media2` is not under `/media`, and a prefix test
     * that forgets the separator says it is. Mapping a file from a library the connection
     * does not carry onto a remote path that names a different one.
     */
    public function testToRemoteCandidatesRespectsThePrefixBoundary(): void
    {
        $mapper = new PathMapper([['remote' => '/data', 'local' => '/media']]);

        self::assertSame(['/media2/A.mkv'], $mapper->toRemoteCandidates('/media2/A.mkv'));
        self::assertSame(['/data/A.mkv'], $mapper->toRemoteCandidates('/media/A.mkv'));
    }

    /**
     * A remote prefix stored with its trailing slash matches the same paths as one without.
     * The forward direction trims it before appending the separator; without that trim the
     * test becomes `str_starts_with($path, '/data//')` and the rule matches nothing at all.
     *
     * The doubled form is the one that was wrong: it matched (the test rtrims) and then
     * cut the suffix at the UN-rtrimmed length, eating the first character of every mapped
     * path. `/data/Videos/A.mkv` came back as `/media/ideos/A.mkv`. Config normalization
     * collapses a run before a rule ever reaches this class, so nothing on disk produced it;
     * what produced it is that the two directions cut in different places.
     *
     * @param string $remote
     */
    #[DataProvider('trailingSeparatorForms')]
    public function testAnyTrailingSeparatorFormOnTheRemotePrefixMapsTheWholeSuffix(string $remote): void
    {
        $mapper = new PathMapper([['remote' => $remote, 'local' => '/media']]);

        self::assertSame(['/media/Videos/A.mkv'], $mapper->toLocalCandidates('/data/Videos/A.mkv'));
    }

    /**
     * @return list<array{string}>
     */
    public static function trailingSeparatorForms(): array
    {
        return [['/data'], ['/data/'], ['/data//'], ['/data///']];
    }

    /**
     * The inverse, for the same three forms. It already cut at the rtrimmed length, and
     * this is what says so rather than leaving it to be re-derived.
     *
     * @param string $local
     */
    #[DataProvider('trailingSeparatorLocalForms')]
    public function testAnyTrailingSeparatorFormOnTheLocalPrefixMapsTheWholeSuffix(string $local): void
    {
        $mapper = new PathMapper([['remote' => '/data', 'local' => $local]]);

        self::assertSame(['/data/Videos/A.mkv'], $mapper->toRemoteCandidates('/media/Videos/A.mkv'));
    }

    /**
     * @return list<array{string}>
     */
    public static function trailingSeparatorLocalForms(): array
    {
        return [['/media'], ['/media/'], ['/media//'], ['/media///']];
    }

    /**
     * Whitespace around a configured prefix is not part of it. Both sides are stored from
     * what the user typed into the connection editor, and a pasted value carrying a space
     * would otherwise produce a rule that can never match on the remote side and a
     * space-prefixed junk path on the local one.
     */
    public function testWhitespaceAroundEitherSideOfAMappingIsNotPartOfThePrefix(): void
    {
        $mapper = new PathMapper([['remote' => "  /data	", 'local' => '  /media  ']]);

        self::assertSame(['/media/Videos/A.mkv'], $mapper->toLocalCandidates('/data/Videos/A.mkv'));
        self::assertSame(['/data/Videos/A.mkv'], $mapper->toRemoteCandidates('/media/Videos/A.mkv'));
    }

    /**
     * A half-filled row is not a rule. Keeping one whose local side is empty makes every
     * remote path under its prefix translate to a path rooted at `/`, which is both wrong
     * and indistinguishable from a correct answer at the call site.
     */
    public function testAMappingMissingEitherSideIsDropped(): void
    {
        $localMissing = new PathMapper([['remote' => '/data', 'local' => '']]);
        self::assertSame(['/data/Videos/A.mkv'], $localMissing->toLocalCandidates('/data/Videos/A.mkv'));

        $remoteMissing = new PathMapper([['remote' => '', 'local' => '/media']]);
        self::assertSame(['/media/Videos/A.mkv'], $remoteMissing->toRemoteCandidates('/media/Videos/A.mkv'));
    }

    /**
     * `coversLocalPath()` answers whether the person pointed this connection at the tree a
     * path is in, which is what lets a caller refuse an id match in a library the service has
     * never been shown.
     */
    public function testCoversLocalPathIsTrueOnlyUnderAMappedLocalRoot(): void
    {
        $mapper = new PathMapper([
            ['remote' => '/data/tv', 'local' => '/media/Series'],
            ['remote' => '/data/films', 'local' => 'Z:/Videos'],
        ]);

        self::assertTrue($mapper->coversLocalPath('/media/Series/Show (2020)'));
        self::assertTrue($mapper->coversLocalPath('/media/Series'), 'The root itself is covered.');
        self::assertTrue($mapper->coversLocalPath('Z:\\Videos\\Film (2020)'), 'Either separator is accepted.');
        self::assertFalse($mapper->coversLocalPath('/media/Anime/Show (2020)'));
        self::assertFalse($mapper->coversLocalPath('/media/SeriesExtra/Show (2020)'), 'A prefix is not a parent.');
    }

    /**
     * A mapper with no rules states no root, so it narrows nothing. A caller refusing a match
     * on this answer refuses none on an install where the app and the service see the same
     * absolute paths, which is the honest reading: nothing was configured to say otherwise.
     */
    public function testCoversLocalPathIsTrueForEveryPathWhenNoRuleIsConfigured(): void
    {
        $mapper = new PathMapper([]);

        self::assertTrue($mapper->coversLocalPath('/anything/at/all'));
    }

    public function testAHalfFilledRowDoesNotNarrowCoverage(): void
    {
        // The constructor drops it, so the mapper has no rules and covers everything rather
        // than covering only a root rooted at `/`.
        $mapper = new PathMapper([['remote' => '/data', 'local' => '']]);

        self::assertTrue($mapper->coversLocalPath('/media/Series/Show (2020)'));
    }

    public function testAnInvalidRuleDoesNotStopLaterRulesAndCoverageTrimsSeparators(): void
    {
        $mapper = new PathMapper([
            ['remote' => '', 'local' => '/bad'],
            ['remote' => '/data', 'local' => '/media///'],
        ]);
        self::assertSame(['/media/Film'], $mapper->toLocalCandidates('/data/Film'));
        self::assertTrue($mapper->coversLocalPath('/media'));
        self::assertTrue($mapper->coversLocalPath('/media/Film'));
        self::assertFalse($mapper->coversLocalPath('/mediaExtra/Film'));
    }

    /**
     * A local prefix compares the way this host's filesystem does, so on Windows a rule typed
     * in one casing covers a library stored in another, and on Linux it stays a different
     * folder.
     */
    public function testALocalPrefixComparesTheWayThisHostsFilesystemDoes(): void
    {
        $mapper = new PathMapper([['remote' => '/tv', 'local' => 'Z:/TV']]);
        $foldsCase = HostPlatform::current()->isWindows();

        self::assertSame($foldsCase ? ['/tv/Show'] : ['z:/tv/Show'], $mapper->toRemoteCandidates('z:/tv/Show'));
        self::assertSame($foldsCase ? ['/tv/'] : ['z:/tv'], $mapper->toRemoteCandidates('z:/tv'));
        self::assertSame($foldsCase, $mapper->coversLocalPath('z:/tv/Show'));
        self::assertFalse($mapper->coversLocalPath('z:/tvshows/Show'), 'A prefix is still not a parent.');
    }

    /**
     * A mapper given the library paths it serves spells a local candidate the way the
     * library is configured, which is how the stored rows spell it. A path outside them, or
     * one this host's filesystem tells apart, keeps the spelling it arrived with.
     */
    public function testLocalRootsGiveACandidateTheConfiguredSpelling(): void
    {
        $mapper = new PathMapper([['remote' => '/data', 'local' => '/media/tv']], ['/media/tv']);
        self::assertSame(['/media/tv/Show/ep.mkv'], $mapper->toLocalCandidates('/data/Show/ep.mkv'));

        $sameHost = new PathMapper([], ['d:/Media/TV']);
        $foldsCase = HostPlatform::current()->isWindows();
        self::assertSame(
            [$foldsCase ? 'd:/Media/TV/Show/ep.mkv' : 'D:\\Media\\TV\\Show\\ep.mkv'],
            $sameHost->toLocalCandidates('D:\\Media\\TV\\Show\\ep.mkv'),
        );
        self::assertSame(['/elsewhere/ep.mkv'], $sameHost->toLocalCandidates('/elsewhere/ep.mkv'));
    }

    /** A folder's name may end in a space, and the name without it can be another folder's. */
    public function testAMappedPathKeepsTheSpaceItEndsIn(): void
    {
        $mapper = new PathMapper([['remote' => '/data/tv', 'local' => '/media/tv']]);

        self::assertSame('/media/tv/Show ', $mapper->toLocal('/data/tv/Show '));
        self::assertSame('/data/tv/Show ', $mapper->toRemoteCandidates('/media/tv/Show ')[0]);
    }

    /**
     * A path a connection sends with a NUL byte names no file, and PHP 8.6 throws when a stat
     * call is handed one, so the mapper refuses it with or without rules and no caller gets it.
     */
    public function testARemotePathWithANulByteIsRefusedAndMapsToNothing(): void
    {
        foreach ([new PathMapper([['remote' => '/data', 'local' => '/srv']]), new PathMapper([])] as $mapper) {
            $refused = $mapper->localCandidatesOf("/data/a\0b.mkv");

            self::assertTrue($refused->isFailure());
            self::assertSame(LogLevel::Warning, $refused->getLogLevel());
            self::assertStringContainsString('holds a NUL byte', $refused->getMessage());
            self::assertSame([], $mapper->toLocalCandidates("/data/a\0b.mkv"));
            self::assertNull($mapper->toLocal("/data/a\0b.mkv"));
        }

        $mapped = (new PathMapper([['remote' => '/data', 'local' => '/srv']]))->localCandidatesOf('/data/a.mkv');
        self::assertTrue($mapped->isSuccess());
        self::assertSame(['/srv/a.mkv'], $mapped->getValue());
    }

    /**
     * A mapper given a refusal log logs each path it refuses at Warning once, under the place
     * that built it, so a sync that asks about one location many times logs it once, and a
     * mapper with no refusal log stays silent, as a caller that logs the refusal itself needs.
     */
    public function testARefusalLogHearsEachRefusedPathOnce(): void
    {
        $logger = new SpyLogger();
        $mapper = (new PathMapper([['remote' => '/data', 'local' => '/srv']]))->withRefusalLog(new ResultHandler($logger), 'PlexSyncService::run');

        self::assertSame([], $mapper->toLocalCandidates("/data/a\0b.mkv"));
        self::assertSame([], $mapper->toLocalCandidates("/data/a\0b.mkv"));
        self::assertNull($mapper->toLocal("/data/a\0b.mkv"));
        self::assertNull($mapper->toLocal("/data/c\0d.mkv"));
        self::assertSame(['/srv/a.mkv'], $mapper->toLocalCandidates('/data/a.mkv'));

        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(2, $warnings, 'Each refused path is logged once.');
        self::assertStringContainsString('/data/a\0b.mkv, holds a NUL byte', $warnings[0]);
        self::assertStringContainsString('/data/c\0d.mkv, holds a NUL byte', $warnings[1]);
        self::assertSame('PlexSyncService::run', $logger->entries[0]['origin']);

        $silent = new SpyLogger();
        $plain = new PathMapper([]);
        self::assertSame([], $plain->toLocalCandidates("/data/a\0b.mkv"));
        self::assertSame([], $silent->entries);
        self::assertSame(['/data/a.mkv'], $plain->withRefusalLog(new ResultHandler($silent), 'Test')->toLocalCandidates('/data/a.mkv'), 'The copy maps as the mapper does.');
        self::assertSame([], $silent->entries);
    }
}
