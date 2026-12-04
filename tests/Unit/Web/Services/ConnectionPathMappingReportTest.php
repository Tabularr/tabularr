<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\LocalDirectoryProbe;
use App\Library\Files\MediaFileScopeRepository;
use App\Web\Services\ConnectionPathMappingReport;
use App\Web\Services\ConnectionRootFolderProbe;
use PHPUnit\Framework\TestCase;

/**
 * "Test Mappings". The report that turns a silent misconfiguration into a sentence.
 *
 * The scenarios below are real ones, because they are the ones that were
 * indistinguishable from the outside: a rule that resolves to nothing looks exactly like
 * a rule that resolves to everything, and a media server reporting thirty-five folders
 * for an app that indexes two is *correct* rather than broken.
 */
final class ConnectionPathMappingReportTest extends TestCase
{
    /** One reported root can resolve to files on multiple independent local mounts. */
    public function testRootTotalsKeepEveryCandidateAndItsEvidence(): void
    {
        $result = $this->reportFor([
            ['remote' => '/remote', 'local' => '/first'], ['remote' => '/remote', 'local' => '/second'],
        ], ['/remote/Title'], ['/first/Title' => 3, '/second/Title' => 5]);
        self::assertSame([[
            'remote' => '/remote/Title', 'candidates' => [
                ['local' => '/first/Title', 'files' => 3, 'on_disk' => true],
                ['local' => '/second/Title', 'files' => 5, 'on_disk' => true],
            ], 'files' => 8, 'on_disk' => true,
        ]], $result['roots']);
        self::assertSame(8, $result['total_matched']);
        self::assertTrue($result['rules'][0]['matches_a_reported_folder']);
    }

    /** A failed index count stays zero and does not claim files exist. */
    public function testCountFailuresUseTheDiskEvidence(): void
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn($this->connection([['remote' => '/remote', 'local' => '/local']]));
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsFor')->willReturn(Result::successWithArray(['/remote']));
        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('countLiveFilesByPathPrefix')->willReturn(Result::databaseFailure('count refused'));
        $directories = self::createStub(LocalDirectoryProbe::class);
        $directories->method('exists')->willReturn(false);
        $directories->method('unreachableReason')->willReturn('Directory unavailable.');
        $result = (new ConnectionPathMappingReport($registry, $probe, $files, $directories, $this->libraries([]), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger())))->forConnection('radarr');
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue()['total_matched']);
        self::assertSame(0, $result->getValue()['rules'][0]['files']);
        self::assertFalse($result->getValue()['rules'][0]['on_disk']);
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private function connection(array $mappings): Connection
    {
        return new Connection('radarr', 'Radarr', 'radarr', true, 'host', 7878, false, '', 'key', '', $mappings);
    }

    /**
     * @param list<array{remote: string, local: string}> $mappings
     * @param list<string> $roots
     * @param array<string, int> $counts local prefix => indexed files under it
     * @param list<string> $onDisk local prefixes the filesystem answers for. Pinned, never
     *        probed for real: a test that asks this machine what it has asserts on the
     *        machine it happens to run on.
     * @param list<string> $libraryPaths the configured library paths
     */
    private function report(array $mappings, array $roots, array $counts, bool $probeWorks = true, array $onDisk = [], array $libraryPaths = []): ConnectionPathMappingReport
    {
        // (built below; every caller reads it through reportFor(), which checks the
        // Result before touching its value. The house rule, and the reason a report
        // that failed to build can never be mistaken for one that found nothing.)
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn($this->connection($mappings));

        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsFor')->willReturn(
            $probeWorks
                ? Result::successWithArray($roots, '', LogLevel::Debug)->withCategory('test')
                : Result::invalidArgumentFailure('Radarr could not be reached.', LogLevel::Debug),
        );

        $files = self::createStub(MediaFileScopeRepository::class);
        $files->method('countLiveFilesByPathPrefix')->willReturnCallback(
            static fn(string $prefix): Result => Result::successWithInt($counts[$prefix] ?? 0, '', LogLevel::Debug)->withCategory('test'),
        );

        $directories = self::createStub(LocalDirectoryProbe::class);
        $directories->method('exists')->willReturnCallback(
            static fn(string $path): bool => in_array($path, $onDisk, true),
        );
        $directories->method('unreachableReason')->willReturn('Drive Q: is not visible to Tabularr at all.');

        return new ConnectionPathMappingReport($registry, $probe, $files, $directories, $this->libraries($libraryPaths), \Tests\Support\Files\ProbeGuardFactory::probesEverything(), new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()));
    }

    /**
     * A rule typed `Z:/TV` counts a library stored as `z:/tv` on Windows, where the two are
     * one folder, because the count asks in the library path's spelling. On Linux they are
     * two folders and the count finds nothing.
     */
    public function testARuleInAnotherLetterCaseCountsTheLibraryOnlyWhereNamesFold(): void
    {
        $result = $this->reportFor(
            [['remote' => '/data/tv', 'local' => 'Z:/TV']],
            ['/data/tv/Show'],
            ['z:/tv' => 7, 'z:/tv/Show' => 7],
            libraryPaths: ['z:/tv'],
        );

        $expected = HostPlatform::current()->isWindows() ? 7 : 0;
        self::assertSame($expected, $result['rules'][0]['files']);
        self::assertSame($expected, $result['roots'][0]['files']);
    }

    /** A rule typed `d:/tv` matches the `D:\TV` a Windows service reports, as the mapper does. */
    public function testAWindowsRuleMatchesAReportedFolderInAnotherLetterCase(): void
    {
        $result = $this->reportFor([['remote' => 'd:/tv', 'local' => 'Z:']], ['D:\\TV\\Show'], []);

        self::assertTrue($result['rules'][0]['matches_a_reported_folder']);
    }

    /** @param list<string> $paths */
    private function libraries(array $paths): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([new Library(
            'tv',
            'TV',
            '',
            array_map(static fn(string $path): LibraryPath => new LibraryPath($path, 'tv', 1, null, false), $paths),
        )]);

        return $registry;
    }

    /**
     * @param list<array{remote: string, local: string}> $mappings
     * @param list<string> $roots
     * @param array<string, int> $counts
     * @param list<string> $onDisk
     * @param list<string> $libraryPaths
     * @return array{
     *     rules: list<array{remote: string, local: string, files: int, matches_a_reported_folder: bool, on_disk: bool, unreachable: string}>,
     *     roots: list<array{remote: string, candidates: list<array{local: string, files: int, on_disk: bool}>, files: int, on_disk: bool}>,
     *     roots_available: bool, roots_error: string, total_matched: int
     * }
     */
    private function reportFor(array $mappings, array $roots, array $counts, bool $probeWorks = true, array $onDisk = [], array $libraryPaths = []): array
    {
        $result = $this->report($mappings, $roots, $counts, $probeWorks, $onDisk, $libraryPaths)->forConnection('radarr');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** The three-route configuration: each rule reaches a different slice of the library. */
    public function testEachRuleIsCountedAgainstTheIndex(): void
    {
        $result = $this->reportFor(
            [
                ['remote' => '/srv/library/media', 'local' => 'Z:'],
                ['remote' => '/srv/library/media', 'local' => 'V:'],
            ],
            ['/srv/library/media'],
            ['Z:' => 935, 'V:' => 15],
        );

        $rules = $result['rules'];
        self::assertSame(935, $rules[0]['files']);
        self::assertSame(15, $rules[1]['files']);
        // Both candidates are tried for the one reported root, so its total is the sum.
        self::assertSame(950, $result['total_matched']);
    }

    /**
     * A file under two reported folders is still one file.
     *
     * Plex and Jellyfin can legitimately report nested locations. One section's folder
     * sitting inside another's. And every count here is a subtree total. Adding them up
     * counts everything under the deeper folder once for it and again for its ancestor,
     * which is how a headline count can come out larger than the library it describes.
     */
    public function testNestedReportedFoldersDoNotCountTheSameFilesTwice(): void
    {
        $result = $this->reportFor(
            [['remote' => '/media', 'local' => 'Z:']],
            ['/media', '/media/movies'],
            ['Z:' => 900, 'Z:/movies' => 300],
        );

        // Each folder still reports its own subtree honestly...
        self::assertSame(900, $result['roots'][0]['files']);
        self::assertSame(300, $result['roots'][1]['files']);
        // ...but the total is the library, not the library plus part of itself again.
        self::assertSame(900, $result['total_matched']);
    }

    /** A rule pointing where nothing is indexed is the failure the report exists to name. */
    public function testARuleThatReachesNothingIsCountedAsZero(): void
    {
        $result = $this->reportFor(
            [['remote' => '/media', 'local' => 'Q:/Typo']],
            ['/media'],
            [],
        );

        self::assertSame(0, $result['rules'][0]['files']);
    }

    /**
     * The other direction: a prefix no reported folder relates to can never fire, however
     * many files happen to sit under its local half.
     */
    public function testARuleMatchingNoReportedFolderIsFlagged(): void
    {
        $result = $this->reportFor(
            [['remote' => '/wrong/prefix', 'local' => 'Z:']],
            ['/srv/library/media'],
            ['Z:' => 935],
        );

        self::assertFalse($result['rules'][0]['matches_a_reported_folder']);
    }

    /**
     * A rule at the MOUNT covering a deeper reported folder is the normal way to map a
     * whole tree, and must not be flagged. Nor must the reverse. One remote tree split
     * across two local mounts by naming folders inside it.
     */
    public function testAParentOrChildOfAReportedFolderStillCounts(): void
    {
        $parent = $this->reportFor(
            [['remote' => '/media', 'local' => 'Z:']],
            ['/media/movies'],
            ['Z:' => 10],
        );
        self::assertTrue($parent['rules'][0]['matches_a_reported_folder']);

        $child = $this->reportFor(
            [['remote' => '/media/movies/4k', 'local' => 'Z:']],
            ['/media/movies'],
            ['Z:' => 10],
        );
        self::assertTrue($child['rules'][0]['matches_a_reported_folder']);
    }

    /**
     * A reported folder with no local files is NOT automatically a fault. Plex reports
     * thirty-five language sections to an app that indexes two; the report says which
     * resolved and leaves the judgment to the reader.
     */
    public function testFoldersWithNoLocalFilesAreReportedWithoutBeingCalledErrors(): void
    {
        $result = $this->reportFor(
            [['remote' => '/srv/library/media', 'local' => 'Z:']],
            ['/srv/library/media/Videos/Anime', '/srv/library/media/Videos/Korean'],
            ['Z:/Videos/Anime' => 935],
        );

        $roots = $result['roots'];
        self::assertSame(935, $roots[0]['files']);
        self::assertSame(0, $roots[1]['files']);
        self::assertSame(935, $result['total_matched']);
    }

    /** With no rules at all, every reported folder is asked about as itself. */
    public function testWithNoRulesTheReportedFolderIsCheckedAsIs(): void
    {
        $result = $this->reportFor([], ['/mnt/media'], ['/mnt/media' => 42]);

        self::assertSame(
            [['local' => '/mnt/media', 'files' => 42, 'on_disk' => true]],
            $result['roots'][0]['candidates'],
        );
    }

    /**
     * A service that is down still gets a report. Of the half that can be checked
     * locally. Claiming a rule matches no reported folder when no folders could be read
     * would be a fabricated verdict.
     */
    public function testAnUnreachableServiceStillReportsTheLocalHalf(): void
    {
        $result = $this->reportFor(
            [['remote' => '/media', 'local' => 'Z:']],
            [],
            ['Z:' => 935],
            probeWorks: false,
        );

        $value = $result;
        self::assertFalse($value['roots_available']);
        self::assertNotSame('', $value['roots_error']);
        self::assertSame(935, $value['rules'][0]['files']);
        self::assertSame([], $value['roots']);
    }

    /**
     * The whole reason the filesystem tier exists: Sonarr reports nineteen series
     * folders, the rules translate all nineteen correctly, and not one of them is in a
     * library here. The app indexes movies. With only the index to go on this reads as
     * "0 of 19 resolve", which is the vocabulary of a broken configuration for a
     * configuration that is right.
     */
    public function testAFolderThatIsNotIndexedButExistsOnDiskIsSeparatedFromOneThatIsMissing(): void
    {
        $result = $this->reportFor(
            [['remote' => '/srv/library/media', 'local' => 'Z:']],
            ['/srv/library/media/Series/ANIME', '/srv/library/media/Series/GONE'],
            [],
            onDisk: ['Z:/Series/ANIME', 'Z:'],
        );

        self::assertSame(0, $result['roots'][0]['files']);
        self::assertTrue($result['roots'][0]['on_disk']);
        self::assertFalse($result['roots'][1]['on_disk']);
        // The rule itself is sound, so it must not carry an explanation of a failure.
        self::assertTrue($result['rules'][0]['on_disk']);
        self::assertSame('', $result['rules'][0]['unreachable']);
    }

    /** Indexed files are proof enough. A path with rows under it is never stat'd. */
    public function testAnIndexedPathIsNotProbedOnDisk(): void
    {
        $result = $this->reportFor(
            [['remote' => '/media', 'local' => 'Z:']],
            ['/media'],
            ['Z:' => 942],
            // Deliberately empty: were the probe consulted, this would come back false.
            onDisk: [],
        );

        self::assertTrue($result['rules'][0]['on_disk']);
        self::assertTrue($result['roots'][0]['on_disk']);
    }

    /**
     * The one row that is a fault, and the only one carrying advice. On a service
     * install "drive Z: is invisible to this process" is a different repair from "that
     * folder is not there", and it is the likely one.
     */
    public function testARuleReachingNeitherIndexNorDiskExplainsWhy(): void
    {
        $result = $this->reportFor(
            [['remote' => '/media', 'local' => 'Q:/Typo']],
            ['/media'],
            [],
        );

        self::assertFalse($result['rules'][0]['on_disk']);
        self::assertNotSame('', $result['rules'][0]['unreachable']);
    }

    /**
     * One remote tree, three local routes: the folder is reachable if ANY of them holds
     * it, which is exactly the Z:/V:/UNC configuration seen in production.
     */
    public function testARootIsOnDiskWhenAnyOneCandidateIs(): void
    {
        $result = $this->reportFor(
            [
                ['remote' => '/srv/library/media', 'local' => 'Z:'],
                ['remote' => '/srv/library/media', 'local' => 'V:'],
            ],
            ['/srv/library/media/Videos/Anime'],
            [],
            onDisk: ['V:/Videos/Anime', 'V:'],
        );

        $candidates = $result['roots'][0]['candidates'];
        self::assertFalse($candidates[0]['on_disk']);
        self::assertTrue($candidates[1]['on_disk']);
        self::assertTrue($result['roots'][0]['on_disk']);
    }

    public function testAnUnknownConnectionFails(): void
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(null);

        $report = new ConnectionPathMappingReport(
            $registry,
            self::createStub(ConnectionRootFolderProbe::class),
            self::createStub(MediaFileScopeRepository::class),
            self::createStub(LocalDirectoryProbe::class),
            $this->libraries([]),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        self::assertTrue($report->forConnection('nope')->isFailure());
    }
}
