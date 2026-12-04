<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\HeldLibrary;
use App\Web\Setup\FolderState;
use App\Web\Setup\LibrarySuggestionPlanner;
use App\Web\Setup\ResolvedFolder;
use App\Web\Setup\SuggestedLibrary;
use App\Web\Setup\SuggestedPath;
use PHPUnit\Framework\TestCase;

/** The Libraries step groups the folders the connections report into the libraries it suggests. */
final class LibrarySuggestionPlannerTest extends TestCase
{
    /** The mockup's installation: Plex in a container, Sonarr and Radarr beside the app. */
    public function testPlexLibrariesLeadAndTheMediaManagersLinkToTheirFolders(): void
    {
        $plan = self::plan([
            self::read('plex', 'plex', [
                new HeldLibrary('TV Shows', MediaKind::Series, ['/mnt/media/tv']),
                new HeldLibrary('Movies', MediaKind::Movie, ['/mnt/media/movies']),
                new HeldLibrary('Kids', MediaKind::Movie, ['/mnt/media/kids/tv', '/mnt/media/kids/movies']),
                new HeldLibrary('Music', MediaKind::Music, ['/music']),
            ]),
            self::read('sonarr', 'sonarr', [new HeldLibrary('tv', null, ['/mnt/media/tv']), new HeldLibrary('tv', null, ['/mnt/media/kids/tv']), new HeldLibrary('anime', null, ['/mnt/media/anime'])]),
            self::read('radarr', 'radarr', [new HeldLibrary('movies', null, ['/mnt/media/movies']), new HeldLibrary('movies', null, ['/mnt/media/kids/movies'])]),
        ], missing: ['/music']);

        self::assertSame([
            ['TV Shows', true, '', [['/mnt/media/tv', 'series', 'sonarr', ['plex'], null]]],
            ['Movies', true, '', [['/mnt/media/movies', 'movie', 'radarr', ['plex'], null]]],
            ['Kids', true, '', [['/mnt/media/kids/tv', 'movie', null, ['plex'], null], ['/mnt/media/kids/movies', 'movie', 'radarr', ['plex'], null]]],
            ['Music', true, '', [['/music', 'music', null, ['plex'], 'plex']]],
            ['Anime', false, 'No Plex library holds this folder, so it starts unchecked.', [['/mnt/media/anime', 'series', 'sonarr', [], null]]],
        ], self::shape($plan));
    }

    /** A media manager's root of another kind links nowhere, and the deepest root of the right kind wins. */
    public function testAManagerLinksOnlyToAFolderOfItsKindAndTheDeepestRootWins(): void
    {
        $plan = self::plan([
            self::read('plex', 'plex', [new HeldLibrary('TV', MediaKind::Series, ['/media/tv']), new HeldLibrary('Films', MediaKind::Movie, ['/media/films'])]),
            self::read('sonarr-all', 'sonarr', [new HeldLibrary('media', null, ['/media'])]),
            self::read('sonarr-tv', 'sonarr', [new HeldLibrary('tv', null, ['/media/tv'])]),
        ]);

        self::assertSame([
            ['TV', true, '', [['/media/tv', 'series', 'sonarr-tv', ['plex'], null]]],
            ['Films', true, '', [['/media/films', 'movie', null, ['plex'], null]]],
        ], self::shape($plan));
    }

    /** A manager with several roots keeps the folder its own root linked, whatever its other roots are. */
    public function testTheDeepestRootWinsForAManagerWithSeveralRoots(): void
    {
        $plan = self::plan([
            self::read('plex', 'plex', [new HeldLibrary('TV', MediaKind::Series, ['/media/tv'])]),
            self::read('sonarr-tv', 'sonarr', [new HeldLibrary('tv', null, ['/media/tv']), new HeldLibrary('x', null, ['/x'])]),
            self::read('sonarr-all', 'sonarr', [new HeldLibrary('media', null, ['/media'])]),
        ]);

        self::assertSame(['TV', true, '', [['/media/tv', 'series', 'sonarr-tv', ['plex'], null]]], self::shape($plan)[0]);
    }

    /** Without a media server, every root folder is a library of its own, named after it, and starts checked. */
    public function testWithoutAMediaServerEachRootFolderIsALibrary(): void
    {
        $plan = self::plan([
            self::read('sonarr', 'sonarr', [new HeldLibrary('tv', null, ['/data/tv']), new HeldLibrary('kids-shows', null, ['/data/kids-shows'])]),
            self::read('lidarr', 'lidarr', [new HeldLibrary('music', null, ['/data/music'])]),
        ]);

        self::assertSame([
            ['TV', true, '', [['/data/tv', 'series', 'sonarr', [], null]]],
            ['Kids Shows', true, '', [['/data/kids-shows', 'series', 'sonarr', [], null]]],
            ['Music', true, '', [['/data/music', 'music', 'lidarr', [], null]]],
        ], self::shape($plan));
    }

    /** Without Plex, Jellyfin's libraries lead, and a folder both servers hold is one path linked to both. */
    public function testJellyfinLeadsWithoutPlexAndAFolderHeldTwiceIsOnePath(): void
    {
        $plan = self::plan([
            self::read('emby', 'emby', [new HeldLibrary('Series', MediaKind::Series, ['/srv/tv']), new HeldLibrary('Home', null, ['/srv/home'])]),
            self::read('jellyfin', 'jellyfin', [new HeldLibrary('Shows', MediaKind::Series, ['/srv/tv/'])]),
        ]);

        self::assertSame([
            ['Shows', true, '', [['/srv/tv/', 'series', null, ['jellyfin', 'emby'], null]]],
            ['Home', false, 'No Jellyfin library holds this folder, so it starts unchecked.', [['/srv/home', 'unknown', null, ['emby'], null]]],
        ], self::shape($plan));
    }

    /** A folder a configured library overlaps is left out, and a name a library has takes a number. */
    public function testAConfiguredFolderIsLeftOutAndATakenNameTakesANumber(): void
    {
        $plan = self::plan([
            self::read('plex', 'plex', [
                new HeldLibrary('Movies', MediaKind::Movie, ['/mnt/movies']),
                new HeldLibrary('TV', MediaKind::Series, ['/mnt/tv/current', '/mnt/old']),
            ]),
        ], configuredPaths: ['/mnt/tv'], configuredNames: ['movies']);

        self::assertSame([
            ['Movies 2', true, '', [['/mnt/movies', 'movie', null, ['plex'], null]]],
            ['TV', true, '', [['/mnt/old', 'series', null, ['plex'], null]]],
        ], self::shape($plan));
    }

    /**
     * @param list<array{connection: Connection, libraries: list<HeldLibrary>}> $reads
     * @param list<string> $missing
     * @param list<string> $configuredPaths
     * @param list<string> $configuredNames
     * @return list<SuggestedLibrary>
     */
    private static function plan(array $reads, array $missing = [], array $configuredPaths = [], array $configuredNames = []): array
    {
        return LibrarySuggestionPlanner::plan(
            $reads,
            static fn(Connection $connection, string $folder): ResolvedFolder => new ResolvedFolder(
                $folder,
                $folder,
                in_array($folder, $missing, true) ? FolderState::Missing : FolderState::Found,
            ),
            $configuredPaths,
            $configuredNames,
        );
    }

    /**
     * @param list<HeldLibrary> $libraries
     * @return array{connection: Connection, libraries: list<HeldLibrary>}
     */
    private static function read(string $id, string $type, array $libraries): array
    {
        return [
            'connection' => new Connection($id, ucfirst($id), $type, true, $type . '.invalid', 1, false, '', 'key', ''),
            'libraries'  => $libraries,
        ];
    }

    /**
     * @param list<SuggestedLibrary> $plan
     * @return list<array{string, bool, string, list<array{string, string, ?string, list<string>, ?string}>}>
     */
    private static function shape(array $plan): array
    {
        return array_map(static fn(SuggestedLibrary $library): array => [
            $library->name,
            $library->checked,
            $library->note,
            array_map(static fn(SuggestedPath $path): array => [
                $path->folder->local,
                $path->mediaType,
                $path->manager,
                $path->servers,
                $path->mappingConnection,
            ], $library->paths),
        ], $plan);
    }
}
