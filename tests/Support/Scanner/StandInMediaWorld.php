<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;
use Tests\Support\Http\StandInServicesHttpClient;

/**
 * One small library as Jellyfin, Emby, Plex, Sonarr, Radarr, Lidarr, TMDB, and TheTVDB each
 * describe it, in the shapes the repository's recorded answers under tests/Fixtures/Contracts
 * hold, for a test that runs the whole application against them through
 * {@see StandInServicesHttpClient}.
 *
 * Each title has a key, and every id a service gives it is made from the key, so a test can say
 * which ids, names, and folders belong to a title and find them in the recorded requests. The
 * switches a test sets change what the services answer: a media server that has not listed a file
 * yet, a server that counts an item its listing does not return, and the titles each change feed
 * names as changed since a time.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 * @phpstan-type WorldTitle array{key: string, library: string, kind: string, name: string, year: int, folder: string, tvdb: int, tmdb: int, files: list<array{path: string, season: int, episode: int}>}
 */
final class StandInMediaWorld
{
    /** The libraries, keyed by the key every service's id for the library is made from. */
    public const array LIBRARIES = [
        'tv'     => ['name' => 'TV Shows', 'folder' => 'TV', 'jellyfin' => 'tvshows', 'plex' => 'show', 'section' => 1],
        'anime'  => ['name' => 'Anime', 'folder' => 'Anime', 'jellyfin' => 'tvshows', 'plex' => 'show', 'section' => 2],
        'movies' => ['name' => 'Movies', 'folder' => 'Movies', 'jellyfin' => 'movies', 'plex' => 'movie', 'section' => 3],
        'music'  => ['name' => 'Music', 'folder' => 'Music', 'jellyfin' => 'music', 'plex' => 'artist', 'section' => 4],
    ];

    /** @var array<string, WorldTitle> keyed by title key */
    public array $titles = [];

    /** @var array<string, true> paths of files a media server does not list yet, keyed by path */
    public array $unlisted = [];

    /** @var array<string, int> items a Jellyfin or Emby library counts beyond what its listing returns, keyed by library key */
    public array $extraCounted = [];

    /** @var array<string, int> the time each title was last saved on the media servers, keyed by title key */
    public array $savedAt = [];

    /** @var list<string> the title keys each media manager's history names as changed since the start of the test */
    public array $managerHistory = [];

    /** @var list<string> the title keys TMDB and TheTVDB list as changed */
    public array $providerChanges = [];

    public function __construct(public readonly string $root, public readonly int $start) {}

    /**
     * A series with its episode files, each `[season, episode]`.
     *
     * @param list<array{int, int}> $episodes
     */
    public function addSeries(string $key, string $library, string $name, int $year, int $tvdb, array $episodes): void
    {
        $folder = $this->root . '/' . self::LIBRARIES[$library]['folder'] . '/' . $name . ' (' . $year . ') {tvdb-' . $tvdb . '}';
        $files = [];
        foreach ($episodes as [$season, $episode]) {
            $files[] = ['path' => sprintf('%s/Season %02d/%s - S%02dE%02d.mkv', $folder, $season, $name, $season, $episode), 'season' => $season, 'episode' => $episode];
        }
        $this->titles[$key] = ['key' => $key, 'library' => $library, 'kind' => 'series', 'name' => $name, 'year' => $year, 'folder' => $folder, 'tvdb' => $tvdb, 'tmdb' => $tvdb + 50000, 'files' => $files];
        $this->savedAt[$key] = $this->start - 86400;
    }

    public function addMovie(string $key, string $name, int $year, int $tmdb): void
    {
        $folder = $this->root . '/Movies/' . $name . ' (' . $year . ') {tmdb-' . $tmdb . '}';
        $this->titles[$key] = ['key' => $key, 'library' => 'movies', 'kind' => 'movie', 'name' => $name, 'year' => $year, 'folder' => $folder, 'tvdb' => 0, 'tmdb' => $tmdb, 'files' => [['path' => $folder . '/' . $name . ' (' . $year . ').mkv', 'season' => 0, 'episode' => 0]]];
        $this->savedAt[$key] = $this->start - 86400;
    }

    public function addAlbum(string $key, string $artist, string $album, int $year): void
    {
        $folder = $this->root . '/Music/' . $artist . '/' . $album . ' (' . $year . ')';
        $this->titles[$key] = ['key' => $key, 'library' => 'music', 'kind' => 'album', 'name' => $album, 'year' => $year, 'folder' => $folder, 'tvdb' => 0, 'tmdb' => 0, 'files' => [['path' => $folder . '/01 - ' . $album . '.flac', 'season' => 0, 'episode' => 1]]];
        $this->savedAt[$key] = $this->start - 86400;
    }

    /** Writes a random-byte stand-in for every file of every title. */
    public function writeFiles(): void
    {
        foreach ($this->titles as $title) {
            foreach ($title['files'] as $file) {
                if (!is_dir(dirname($file['path']))) {
                    mkdir(dirname($file['path']), 0777, true);
                }
                file_put_contents($file['path'], random_bytes(512));
            }
        }
    }

    /**
     * Every string a request about the title would carry: each service's id for it and for each
     * of its files, its provider ids, its name, and its folder's name.
     *
     * @return list<string>
     */
    public function marksOf(string $key): array
    {
        $title = $this->titles[$key];
        $marks = [
            self::jellyfinId('title', $key), self::embyId('title', $key), (string) self::plexKey('title', $key),
            'series/' . self::managerId($key), 'movie/' . self::managerId($key), 'artist/' . self::managerId($key),
            'seriesId=' . self::managerId($key), 'movieId=' . self::managerId($key), 'artistId=' . self::managerId($key), 'albumId=' . self::managerId($key),
            rawurlencode($title['name']), basename($title['folder']), rawurlencode(basename($title['folder'])),
        ];
        if ($title['tvdb'] > 0) {
            $marks[] = 'tvdb:' . $title['tvdb'];
            $marks[] = 'tvdb.' . $title['tvdb'];
            $marks[] = '/series/' . $title['tvdb'];
        }
        if ($title['tmdb'] > 0) {
            $marks[] = 'tmdb:' . $title['tmdb'];
            $marks[] = '/tv/' . $title['tmdb'];
            $marks[] = '/movie/' . $title['tmdb'];
        }
        foreach ($title['files'] as $index => $file) {
            $marks[] = self::jellyfinId('file' . $index, $key);
            $marks[] = self::embyId('file' . $index, $key);
            $marks[] = (string) self::plexKey('file' . $index, $key);
        }

        return array_values(array_unique($marks));
    }

    /**
     * The marks of a library: each media server's id for it.
     *
     * @return list<string>
     */
    public static function libraryMarks(string $library): array
    {
        return [self::jellyfinId('library', $library), self::embyId('library', $library), '/library/sections/' . self::LIBRARIES[$library]['section'] . '/'];
    }

    /** @return HttpResponse */
    public function answer(string $method, string $url, string $body): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */

        return match ($host) {
            'jellyfin.test' => $this->jellyfinFamily('jellyfin', $path, $query),
            'emby.test'     => $this->jellyfinFamily('emby', $path, $query),
            'plex.test'     => $this->plex($path, $query),
            'sonarr.test'   => $this->servarr('sonarr', $path, $query),
            'radarr.test'   => $this->servarr('radarr', $path, $query),
            'lidarr.test'   => $this->servarr('lidarr', $path, $query),
            'api.themoviedb.org' => $this->tmdb($path, $query),
            'api4.thetvdb.com'   => $this->tvdb($method, $path, $query),
            default         => StandInServicesHttpClient::notFound(),
        };
    }

    // The Jellyfin family.

    public static function jellyfinId(string $what, string $key): string
    {
        return md5('jellyfin:' . $what . ':' . $key);
    }

    public static function embyId(string $what, string $key): string
    {
        return (string) (100000 + (crc32('emby:' . $what . ':' . $key) % 800000));
    }

    /**
     * @param array<string, string> $query
     * @return HttpResponse
     */
    private function jellyfinFamily(string $server, string $path, array $query): array
    {
        $emby = $server === 'emby';
        $path = (string) preg_replace('~^/emby~i', '', $path);

        return match (true) {
            $path === '/System/Info/Public', $path === '/System/Info' => StandInServicesHttpClient::json([
                'Id' => $server . '-server', 'ServerName' => ucfirst($server), 'LocalAddress' => 'http://' . $server . '.test',
                'Version' => $emby ? '4.9.5.0' : '10.11.11', 'ProductName' => $emby ? 'Emby Server' : 'Jellyfin Server', 'OperatingSystem' => 'Linux',
            ]),
            $path === '/Users' => StandInServicesHttpClient::json([['Id' => 'user-1', 'Name' => 'admin', 'Policy' => ['IsAdministrator' => true, 'IsDisabled' => false]]]),
            $path === '/Library/VirtualFolders' => StandInServicesHttpClient::json(array_map(
                fn(string $library): array => [
                    'Name' => self::LIBRARIES[$library]['name'],
                    'ItemId' => $emby ? self::embyId('library', $library) : self::jellyfinId('library', $library),
                    'Id' => $emby ? self::embyId('library', $library) : self::jellyfinId('library', $library),
                    'CollectionType' => self::LIBRARIES[$library]['jellyfin'],
                    'Locations' => [$this->root . '/' . self::LIBRARIES[$library]['folder']],
                ],
                array_keys(self::LIBRARIES),
            )),
            $path === '/ScheduledTasks' => StandInServicesHttpClient::json([['Key' => 'RefreshLibrary', 'LastExecutionResult' => ['Status' => 'Completed', 'EndTimeUtc' => gmdate('Y-m-d\TH:i:s.0000000\Z', $this->start - 600)]]]),
            $path === '/Items', str_starts_with($path, '/Users/') && str_ends_with($path, '/Items') => $this->jellyfinItems($server, $query),
            default => StandInServicesHttpClient::notFound(),
        };
    }

    /**
     * The items of `/Items`, filtered by the query the way the server filters them.
     *
     * @param array<string, string> $query
     * @return HttpResponse
     */
    private function jellyfinItems(string $server, array $query): array
    {
        $items = $this->jellyfinWorld($server);
        $libraryOf = [];
        foreach ($items as $item) {
            $libraryOf[Cast::toString($item['Id'])] = Cast::toString($item['_library']);
        }
        $ids = isset($query['Ids']) ? array_flip(explode(',', $query['Ids'])) : null;
        $types = isset($query['IncludeItemTypes']) ? array_flip(explode(',', $query['IncludeItemTypes'])) : null;
        $parent = $query['ParentId'] ?? null;
        $term = isset($query['searchTerm']) ? strtolower($query['searchTerm']) : null;
        $providers = isset($query['AnyProviderIdEquals']) ? array_flip(array_map(strtolower(...), explode(',', $query['AnyProviderIdEquals']))) : null;
        $since = isset($query['MinDateLastSaved']) ? (int) strtotime($query['MinDateLastSaved']) : null;
        $out = [];
        foreach ($items as $item) {
            if ($ids !== null && !isset($ids[Cast::toString($item['Id'])])) {
                continue;
            }
            if ($types !== null && !isset($types[Cast::toString($item['Type'])])) {
                continue;
            }
            if ($parent !== null && $parent !== $item['_libraryId'] && !in_array($parent, Cast::toStringList($item['_ancestors']), true)) {
                continue;
            }
            if ($term !== null && !str_contains(strtolower(Cast::toString($item['Name'])), $term)) {
                continue;
            }
            if ($providers !== null) {
                $found = false;
                foreach (Cast::toStringKeyedArray($item['ProviderIds']) as $provider => $id) {
                    $found = $found || isset($providers[strtolower($provider) . '.' . Cast::toString($id)]);
                }
                if (!$found) {
                    continue;
                }
            }
            if ($since !== null && $item['_savedAt'] < $since) {
                continue;
            }
            $out[] = $item;
        }
        $total = count($out);
        if ($parent !== null && isset($this->extraCounted[$libraryOf[$parent] ?? '']) && ($libraryOf[$parent] ?? '') !== '' && $parent === self::familyId($server, 'library', $libraryOf[$parent])) {
            $total += $this->extraCounted[$libraryOf[$parent]];
        }
        $start = (int) ($query['StartIndex'] ?? 0);
        $limit = isset($query['Limit']) ? (int) $query['Limit'] : 100000;
        $page = array_map(
            static fn(array $item): array => array_filter($item, static fn(string $field): bool => !str_starts_with($field, '_'), ARRAY_FILTER_USE_KEY),
            array_slice($out, $start, $limit),
        );

        return StandInServicesHttpClient::json(['Items' => $page, 'TotalRecordCount' => $total, 'StartIndex' => $start]) + ['headers' => ['date' => gmdate('D, d M Y H:i:s \G\M\T')]];
    }

    private static function familyId(string $server, string $what, string $key): string
    {
        return $server === 'emby' ? self::embyId($what, $key) : self::jellyfinId($what, $key);
    }

    /** @return list<array<string, mixed>> every item the server holds, with `_` fields for the filters */
    private function jellyfinWorld(string $server): array
    {
        $items = [];
        foreach ($this->titles as $key => $title) {
            $library = self::familyId($server, 'library', $title['library']);
            $titleId = self::familyId($server, 'title', $key);
            $saved = $this->savedAt[$key];
            $common = ['_library' => $title['library'], '_libraryId' => $library, '_savedAt' => $saved, 'DateCreated' => gmdate('Y-m-d\TH:i:s.0000000\Z', $this->start - 86400 * 2), 'DateLastSaved' => gmdate('Y-m-d\TH:i:s.0000000\Z', $saved), 'Etag' => md5($key . $saved)];
            $providerIds = array_filter(['Tvdb' => $title['tvdb'] > 0 ? (string) $title['tvdb'] : null, 'Tmdb' => $title['tmdb'] > 0 ? (string) $title['tmdb'] : null]);
            $listed = array_values(array_filter($title['files'], fn(array $file): bool => !isset($this->unlisted[$file['path']])));
            if ($title['kind'] === 'movie') {
                if ($listed === []) {
                    continue;
                }
                $items[] = $common + ['Id' => $titleId, 'Name' => $title['name'], 'SortName' => strtolower($title['name']), 'Type' => 'Movie', 'ProductionYear' => $title['year'], 'Path' => $listed[0]['path'], 'ProviderIds' => $providerIds, 'ParentId' => $library, '_ancestors' => [$library], 'MediaSources' => [['Id' => $titleId, 'Path' => $listed[0]['path'], 'Size' => 512]]];
                continue;
            }
            if ($title['kind'] === 'album') {
                $artistId = self::familyId($server, 'artist', $key);
                $items[] = $common + ['Id' => $artistId, 'Name' => basename(dirname($title['folder'])), 'Type' => 'MusicArtist', 'Path' => dirname($title['folder']), 'ProviderIds' => [], 'ParentId' => $library, '_ancestors' => [$library], 'ChildCount' => 1, 'RecursiveItemCount' => count($listed)];
                $items[] = $common + ['Id' => $titleId, 'Name' => $title['name'], 'Type' => 'MusicAlbum', 'ProductionYear' => $title['year'], 'Path' => $title['folder'], 'ProviderIds' => [], 'ParentId' => $artistId, 'AlbumArtists' => [['Id' => $artistId, 'Name' => basename(dirname($title['folder']))]], 'ArtistItems' => [['Id' => $artistId, 'Name' => basename(dirname($title['folder']))]], '_ancestors' => [$library, $artistId], 'ChildCount' => count($listed), 'RecursiveItemCount' => count($listed)];
                foreach ($listed as $index => $file) {
                    $fileId = self::familyId($server, 'file' . array_search($file, $title['files'], true), $key);
                    $items[] = $common + ['Id' => $fileId, 'Name' => $title['name'] . ' ' . ($index + 1), 'Type' => 'Audio', 'Path' => $file['path'], 'IndexNumber' => $file['episode'], 'ParentId' => $titleId, 'AlbumId' => $titleId, 'Album' => $title['name'], 'AlbumArtists' => [['Id' => $artistId, 'Name' => basename(dirname($title['folder']))]], 'ProviderIds' => [], '_ancestors' => [$library, $artistId, $titleId], 'MediaSources' => [['Id' => $fileId, 'Path' => $file['path'], 'Size' => 512]]];
                }
                continue;
            }
            $items[] = $common + ['Id' => $titleId, 'Name' => $title['name'], 'SortName' => strtolower($title['name']), 'Type' => 'Series', 'ProductionYear' => $title['year'], 'Path' => $title['folder'], 'ProviderIds' => $providerIds, 'ParentId' => $library, '_ancestors' => [$library], 'ChildCount' => count(array_unique(array_column($listed, 'season'))), 'RecursiveItemCount' => count($listed)];
            foreach (array_unique(array_column($listed, 'season')) as $season) {
                $seasonId = self::familyId($server, 'season' . $season, $key);
                $items[] = $common + ['Id' => $seasonId, 'Name' => 'Season ' . $season, 'Type' => 'Season', 'IndexNumber' => $season, 'Path' => $title['folder'] . sprintf('/Season %02d', $season), 'SeriesId' => $titleId, 'SeriesName' => $title['name'], 'ParentId' => $titleId, 'ProviderIds' => [], '_ancestors' => [$library, $titleId]];
            }
            foreach ($listed as $file) {
                $fileId = self::familyId($server, 'file' . array_search($file, $title['files'], true), $key);
                $seasonId = self::familyId($server, 'season' . $file['season'], $key);
                $items[] = $common + ['Id' => $fileId, 'Name' => 'Episode ' . $file['episode'], 'Type' => 'Episode', 'Path' => $file['path'], 'IndexNumber' => $file['episode'], 'ParentIndexNumber' => $file['season'], 'SeriesId' => $titleId, 'SeriesName' => $title['name'], 'SeasonId' => $seasonId, 'ParentId' => $seasonId, 'ProviderIds' => [], '_ancestors' => [$library, $titleId, $seasonId], 'MediaSources' => [['Id' => $fileId, 'Path' => $file['path'], 'Size' => 512]]];
            }
        }
        usort($items, static fn(array $a, array $b): int => strcmp($a['Id'], $b['Id']));

        return $items;
    }

    // Plex.

    public static function plexKey(string $what, string $key): int
    {
        return 1000 + (crc32('plex:' . $what . ':' . $key) % 900000);
    }

    /**
     * @param array<string, string> $query
     * @return HttpResponse
     */
    private function plex(string $path, array $query): array
    {
        if ($path === '/identity') {
            return StandInServicesHttpClient::json(['MediaContainer' => ['size' => 0, 'claimed' => true, 'machineIdentifier' => 'plex-machine', 'version' => '1.43.3.10896']]);
        }
        if ($path === '/:/prefs') {
            return StandInServicesHttpClient::json(['MediaContainer' => ['size' => 0, 'Setting' => []]]);
        }
        // The server's label catalog, which a walk of a music section reads for the albums'
        // labels, as a real Plex answers it. No item of this world carries a label.
        if ($path === '/library/tags') {
            return StandInServicesHttpClient::json(['MediaContainer' => ['size' => 0, 'Directory' => []]]);
        }
        if ($path === '/library/sections') {
            $directories = [];
            foreach (self::LIBRARIES as $library => $meta) {
                $saved = max(array_map(fn(array $t): int => $this->savedAt[$t['key']], array_filter($this->titles, static fn(array $t): bool => $t['library'] === $library)) ?: [$this->start - 86400]);
                $directories[] = ['key' => (string) $meta['section'], 'type' => $meta['plex'], 'title' => $meta['name'], 'agent' => 'tv.plex.agents.' . $meta['plex'], 'uuid' => md5('section' . $library), 'updatedAt' => $saved, 'scannedAt' => $saved, 'contentChangedAt' => $saved, 'createdAt' => $this->start - 86400 * 30, 'Location' => [['id' => $meta['section'], 'path' => $this->root . '/' . $meta['folder']]]];
            }

            return StandInServicesHttpClient::json(['MediaContainer' => ['size' => count($directories), 'Directory' => $directories]]);
        }
        if (preg_match('~^/library/sections/(\d+)/all$~', $path, $m) === 1) {
            $library = array_keys(self::LIBRARIES)[(int) array_search((int) $m[1], array_column(self::LIBRARIES, 'section'), true)];
            $type = (int) ($query['type'] ?? 0);
            $metadata = [];
            foreach ($this->plexWorld() as $item) {
                if ($item['_library'] !== $library) {
                    continue;
                }
                $itemType = ['movie' => 1, 'show' => 2, 'season' => 3, 'episode' => 4, 'artist' => 8, 'album' => 9, 'track' => 10][Cast::toString($item['type'])] ?? 0;
                if ($type !== 0 && $itemType !== $type) {
                    continue;
                }
                if (isset($query['title']) && !str_contains(strtolower(Cast::toString($item['title'])), strtolower($query['title']))) {
                    continue;
                }
                foreach (['updatedAt>' => 'updatedAt', 'addedAt>' => 'addedAt'] as $filter => $field) {
                    if (isset($query[$filter]) && $item[$field] <= (int) $query[$filter]) {
                        continue 2;
                    }
                }
                $metadata[] = $item;
            }

            return $this->plexPage($metadata, $query, ['librarySectionID' => (int) $m[1]]);
        }
        if (preg_match('~^/library/metadata/([\d,]+)(/(allLeaves|children))?$~', $path, $m) === 1) {
            $keys = array_flip(explode(',', $m[1]));
            $world = $this->plexWorld();
            $out = [];
            foreach ($world as $item) {
                $match = match ($m[3] ?? '') {
                    'allLeaves' => isset($keys[Cast::toString($item['grandparentRatingKey'] ?? '')]) || (isset($keys[Cast::toString($item['parentRatingKey'] ?? '')]) && in_array($item['type'], ['episode', 'track'], true)),
                    'children'  => isset($keys[Cast::toString($item['parentRatingKey'] ?? '')]),
                    default     => isset($keys[Cast::toString($item['ratingKey'])]),
                };
                if ($match) {
                    $out[] = $item;
                }
            }

            return $this->plexPage($out, $query, []);
        }

        return StandInServicesHttpClient::notFound();
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, string> $query
     * @param array<string, mixed> $container
     * @return HttpResponse
     */
    private function plexPage(array $items, array $query, array $container): array
    {
        $start = (int) ($query['X-Plex-Container-Start'] ?? 0);
        $size = (int) ($query['X-Plex-Container-Size'] ?? 100000);
        $page = array_map(
            static fn(array $item): array => array_filter($item, static fn(string $field): bool => !str_starts_with($field, '_'), ARRAY_FILTER_USE_KEY),
            array_slice($items, $start, $size),
        );

        return StandInServicesHttpClient::json(['MediaContainer' => $container + ['size' => count($page), 'totalSize' => count($items), 'offset' => $start, 'Metadata' => $page]]);
    }

    /** @return list<array<string, mixed>> */
    private function plexWorld(): array
    {
        $items = [];
        foreach ($this->titles as $key => $title) {
            $section = self::LIBRARIES[$title['library']]['section'];
            $ratingKey = (string) self::plexKey('title', $key);
            $saved = $this->savedAt[$key];
            $listed = array_values(array_filter($title['files'], fn(array $file): bool => !isset($this->unlisted[$file['path']])));
            $guids = array_values(array_filter([
                $title['tvdb'] > 0 ? ['id' => 'tvdb://' . $title['tvdb']] : null,
                $title['tmdb'] > 0 ? ['id' => 'tmdb://' . $title['tmdb']] : null,
            ]));
            $common = ['_library' => $title['library'], 'librarySectionID' => $section, 'addedAt' => $this->start - 86400 * 2, 'updatedAt' => $saved];
            $media = static fn(string $file, string $id): array => [['id' => (int) $id, 'Part' => [['id' => (int) $id, 'key' => '/library/parts/' . $id . '/file.mkv', 'file' => $file, 'size' => 512]]]];
            if ($title['kind'] === 'movie') {
                if ($listed === []) {
                    continue;
                }
                $items[] = $common + ['ratingKey' => $ratingKey, 'key' => '/library/metadata/' . $ratingKey, 'guid' => 'plex://movie/' . md5($key), 'type' => 'movie', 'title' => $title['name'], 'year' => $title['year'], 'Guid' => $guids, 'Media' => $media($listed[0]['path'], (string) self::plexKey('file0', $key))];
                continue;
            }
            if ($title['kind'] === 'album') {
                $artistKey = (string) self::plexKey('artist', $key);
                $items[] = $common + ['ratingKey' => $artistKey, 'key' => '/library/metadata/' . $artistKey . '/children', 'guid' => 'plex://artist/' . md5($key), 'type' => 'artist', 'title' => basename(dirname($title['folder'])), 'Location' => [['path' => dirname($title['folder'])]]];
                $items[] = $common + ['ratingKey' => $ratingKey, 'key' => '/library/metadata/' . $ratingKey . '/children', 'guid' => 'plex://album/' . md5($key), 'type' => 'album', 'title' => $title['name'], 'year' => $title['year'], 'parentRatingKey' => $artistKey, 'parentTitle' => basename(dirname($title['folder'])), 'leafCount' => count($listed)];
                foreach ($listed as $file) {
                    $fileKey = (string) self::plexKey('file' . array_search($file, $title['files'], true), $key);
                    $items[] = $common + ['ratingKey' => $fileKey, 'key' => '/library/metadata/' . $fileKey, 'type' => 'track', 'title' => $title['name'], 'index' => $file['episode'], 'parentRatingKey' => $ratingKey, 'grandparentRatingKey' => $artistKey, 'parentTitle' => $title['name'], 'grandparentTitle' => basename(dirname($title['folder'])), 'Media' => $media($file['path'], $fileKey)];
                }
                continue;
            }
            $items[] = $common + ['ratingKey' => $ratingKey, 'key' => '/library/metadata/' . $ratingKey . '/children', 'guid' => 'plex://show/' . md5($key), 'type' => 'show', 'title' => $title['name'], 'year' => $title['year'], 'Guid' => $guids, 'leafCount' => count($listed), 'childCount' => count(array_unique(array_column($listed, 'season'))), 'Location' => [['path' => $title['folder']]]];
            foreach (array_unique(array_column($listed, 'season')) as $season) {
                $seasonKey = (string) self::plexKey('season' . $season, $key);
                $items[] = $common + ['ratingKey' => $seasonKey, 'key' => '/library/metadata/' . $seasonKey . '/children', 'type' => 'season', 'title' => 'Season ' . $season, 'index' => $season, 'parentRatingKey' => $ratingKey, 'parentTitle' => $title['name']];
            }
            foreach ($listed as $file) {
                $fileKey = (string) self::plexKey('file' . array_search($file, $title['files'], true), $key);
                $items[] = $common + ['ratingKey' => $fileKey, 'key' => '/library/metadata/' . $fileKey, 'type' => 'episode', 'title' => 'Episode ' . $file['episode'], 'index' => $file['episode'], 'parentIndex' => $file['season'], 'parentRatingKey' => (string) self::plexKey('season' . $file['season'], $key), 'grandparentRatingKey' => $ratingKey, 'grandparentTitle' => $title['name'], 'Media' => $media($file['path'], $fileKey)];
            }
        }

        return $items;
    }

    // The media managers.

    public static function managerId(string $key): int
    {
        return 1 + (crc32('manager:' . $key) % 9000);
    }

    /**
     * @param array<string, string> $query
     * @return HttpResponse
     */
    private function servarr(string $type, string $path, array $query): array
    {
        $path = (string) preg_replace('~^/api/v[13]~', '', $path);
        $kind = ['sonarr' => 'series', 'radarr' => 'movie', 'lidarr' => 'album'][$type];
        $mine = array_filter($this->titles, static fn(array $title): bool => $title['kind'] === $kind);
        $resource = ['sonarr' => 'series', 'radarr' => 'movie', 'lidarr' => 'artist'][$type];

        if (in_array($path, ['/tag', '/customformat', '/importlistexclusion', '/importlistexclusion/paged', '/wanted/missing'], true)) {
            return StandInServicesHttpClient::json([]);
        }
        if ($path === '/qualityprofile') {
            return StandInServicesHttpClient::json([['id' => 1, 'name' => 'Any']]);
        }
        if ($path === '/system/status') {
            return StandInServicesHttpClient::json(['version' => $type === 'lidarr' ? '2.13.3.4711' : '4.0.15.2941', 'appName' => ucfirst($type)]);
        }
        if ($path === '/rootfolder') {
            $folders = [];
            foreach (self::LIBRARIES as $library => $meta) {
                if (in_array($library, $type === 'sonarr' ? ['tv', 'anime'] : ($type === 'radarr' ? ['movies'] : ['music']), true)) {
                    $folders[] = ['id' => $meta['section'], 'path' => $this->root . '/' . $meta['folder'], 'accessible' => true];
                }
            }

            return StandInServicesHttpClient::json($folders);
        }
        if ($path === '/history/since') {
            $records = [];
            foreach ($this->managerHistory as $key) {
                if (isset($mine[$key])) {
                    $records[] = ['id' => self::managerId($key) * 10, 'date' => gmdate('Y-m-d\TH:i:s\Z', $this->savedAt[$key]), 'eventType' => 'downloadFolderImported', $kind === 'album' ? 'artistId' : ($kind . 'Id') => self::managerId($key), 'data' => ['importedPath' => $mine[$key]['files'][0]['path']]];
                }
            }

            return StandInServicesHttpClient::json($records);
        }
        if ($path === '/' . $resource) {
            return StandInServicesHttpClient::json(array_values(array_map(fn(array $title): array => $this->servarrItem($type, $title), $mine)));
        }
        if (preg_match('~^/' . $resource . '/(\d+)$~', $path, $m) === 1) {
            foreach ($mine as $title) {
                if (self::managerId($title['key']) === (int) $m[1]) {
                    return StandInServicesHttpClient::json($this->servarrItem($type, $title));
                }
            }

            return StandInServicesHttpClient::notFound();
        }
        if ($path === '/' . $resource . '/lookup') {
            $term = $query['term'] ?? '';
            $out = [];
            foreach ($mine as $title) {
                if ($term === 'tvdb:' . $title['tvdb'] || $term === 'tmdb:' . $title['tmdb'] || str_contains(strtolower($title['name']), strtolower($term))) {
                    $out[] = $this->servarrItem($type, $title);
                }
            }

            return StandInServicesHttpClient::json($out);
        }
        if (in_array($path, ['/episode', '/episodefile', '/moviefile', '/trackfile', '/track', '/album'], true)) {
            $id = (int) ($query['seriesId'] ?? $query['movieId'] ?? $query['artistId'] ?? $query['albumId'] ?? 0);
            foreach ($mine as $title) {
                if (self::managerId($title['key']) !== $id) {
                    continue;
                }

                return StandInServicesHttpClient::json(match ($path) {
                    '/episode' => array_map(fn(array $file, int $i): array => ['id' => $id * 100 + $i, 'seriesId' => $id, 'seasonNumber' => $file['season'], 'episodeNumber' => $file['episode'], 'title' => 'Episode ' . $file['episode'], 'hasFile' => true, 'episodeFileId' => $id * 100 + $i, 'monitored' => true], $title['files'], array_keys($title['files'])),
                    '/album' => [$this->servarrAlbum($title)],
                    '/track' => array_map(fn(array $file, int $i): array => ['id' => $id * 100 + $i, 'albumId' => $id, 'artistId' => $id, 'trackNumber' => (string) $file['episode'], 'title' => $title['name'], 'hasFile' => true, 'trackFileId' => $id * 100 + $i], $title['files'], array_keys($title['files'])),
                    default => array_map(fn(array $file, int $i): array => ['id' => $id * 100 + $i, $kind === 'album' ? 'artistId' : ($kind . 'Id') => $id, 'albumId' => $id, 'seasonNumber' => $file['season'], 'path' => $file['path'], 'relativePath' => basename($file['path']), 'size' => 512, 'dateAdded' => gmdate('Y-m-d\TH:i:s\Z', $this->start - 86400 * 2), 'quality' => ['quality' => ['id' => 3, 'name' => 'WEBDL-1080p']], 'languages' => [], 'customFormats' => []], $title['files'], array_keys($title['files'])),
                });
            }

            return StandInServicesHttpClient::json([]);
        }

        return StandInServicesHttpClient::notFound();
    }

    /**
     * @param WorldTitle $title
     * @return array<string, mixed>
     */
    private function servarrItem(string $type, array $title): array
    {
        $id = self::managerId($title['key']);
        if ($type === 'lidarr') {
            return ['id' => $id, 'artistName' => basename(dirname($title['folder'])), 'foreignArtistId' => md5('artist' . $title['key']), 'path' => dirname($title['folder']), 'monitored' => true, 'qualityProfileId' => 1, 'tags' => [], 'statistics' => ['trackFileCount' => count($title['files'])]];
        }
        $common = ['id' => $id, 'title' => $title['name'], 'sortTitle' => strtolower($title['name']), 'year' => $title['year'], 'path' => $title['folder'], 'monitored' => true, 'qualityProfileId' => 1, 'tags' => [], 'added' => gmdate('Y-m-d\TH:i:s\Z', $this->start - 86400 * 2), 'tmdbId' => $title['tmdb'], 'imdbId' => ''];

        return $type === 'sonarr'
            ? $common + ['tvdbId' => $title['tvdb'], 'seriesType' => $title['library'] === 'anime' ? 'anime' : 'standard', 'status' => 'continuing', 'seasons' => array_map(static fn(int $season): array => ['seasonNumber' => $season, 'monitored' => true], array_values(array_unique(array_column($title['files'], 'season')))), 'statistics' => ['episodeFileCount' => count($title['files'])]]
            : $common + ['hasFile' => true, 'status' => 'released', 'movieFile' => ['id' => $id * 100, 'path' => $title['files'][0]['path'], 'relativePath' => basename($title['files'][0]['path']), 'size' => 512]];
    }

    /**
     * @param WorldTitle $title
     * @return array<string, mixed>
     */
    private function servarrAlbum(array $title): array
    {
        $id = self::managerId($title['key']);

        return ['id' => $id, 'title' => $title['name'], 'artistId' => $id, 'foreignAlbumId' => md5('album' . $title['key']), 'releaseDate' => $title['year'] . '-01-01T00:00:00Z', 'albumType' => 'Album', 'monitored' => true, 'statistics' => ['trackFileCount' => count($title['files'])]];
    }

    // The metadata providers.

    /**
     * @param array<string, string> $query
     * @return HttpResponse
     */
    private function tmdb(string $path, array $query): array
    {
        $path = (string) preg_replace('~^/3~', '', $path);
        if ($path === '/tv/changes' || $path === '/movie/changes') {
            $results = [];
            foreach ($this->providerChanges as $key) {
                $title = $this->titles[$key];
                if (($path === '/tv/changes') === ($title['kind'] === 'series')) {
                    $results[] = ['id' => $title['tmdb'], 'adult' => false];
                }
            }

            return StandInServicesHttpClient::json(['results' => $results, 'page' => 1, 'total_pages' => 1, 'total_results' => count($results)]);
        }
        if (preg_match('~^/(tv|movie)/(\d+)$~', $path, $m) === 1) {
            foreach ($this->titles as $title) {
                if ($title['tmdb'] === (int) $m[2]) {
                    return StandInServicesHttpClient::json(['id' => $title['tmdb'], 'name' => $title['name'], 'title' => $title['name'], 'original_name' => $title['name'], 'overview' => '', 'first_air_date' => $title['year'] . '-01-01', 'release_date' => $title['year'] . '-01-01', 'genres' => [], 'external_ids' => ['tvdb_id' => $title['tvdb'] ?: null], 'seasons' => []]);
                }
            }
        }
        if (preg_match('~^/find/(\d+)$~', $path, $m) === 1) {
            foreach ($this->titles as $title) {
                if ($title['tvdb'] === (int) $m[1]) {
                    return StandInServicesHttpClient::json(['tv_results' => [['id' => $title['tmdb'], 'name' => $title['name']]], 'movie_results' => []]);
                }
            }

            return StandInServicesHttpClient::json(['tv_results' => [], 'movie_results' => []]);
        }

        return StandInServicesHttpClient::notFound();
    }

    /**
     * @param array<string, string> $query
     * @return HttpResponse
     */
    private function tvdb(string $method, string $path, array $query): array
    {
        $path = (string) preg_replace('~^/v4~', '', $path);
        if ($path === '/login') {
            return StandInServicesHttpClient::json(['status' => 'success', 'data' => ['token' => 'tvdb-token']]);
        }
        if ($path === '/updates') {
            $data = [];
            foreach ($this->providerChanges as $key) {
                if ($this->titles[$key]['tvdb'] > 0) {
                    $data[] = ['recordType' => 'series', 'recordId' => $this->titles[$key]['tvdb'], 'method' => 'update', 'timeStamp' => $this->savedAt[$key]];
                }
            }

            return StandInServicesHttpClient::json(['status' => 'success', 'data' => $data, 'links' => ['next' => null]]);
        }
        if (preg_match('~^/series/(\d+)(/extended)?$~', $path, $m) === 1) {
            foreach ($this->titles as $title) {
                if ($title['tvdb'] === (int) $m[1]) {
                    return StandInServicesHttpClient::json(['status' => 'success', 'data' => ['id' => $title['tvdb'], 'name' => $title['name'], 'year' => (string) $title['year'], 'remoteIds' => [], 'seasons' => [], 'genres' => []]]);
                }
            }
        }

        return StandInServicesHttpClient::notFound();
    }
}
