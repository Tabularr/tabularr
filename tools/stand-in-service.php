<?php

declare(strict_types=1);

/**
 * A stand-in Sonarr, Radarr, Lidarr, TMDB, or TheTVDB for a preview or a measurement on a
 * private data root.
 *
 *     php -S 127.0.0.1:8372 tools/stand-in-service.php
 *
 * As a media manager it answers the connection test and replies with an empty list to
 * everything else. A path under `/3/` is answered as TMDB, and one under `/v4/` as TheTVDB, so
 * a provider client whose base address names the stand-in gets an answer of the shape the real
 * service gives, the connection test of each included, so a save on the Connections page passes
 * its test. It prints each request's method and path, which is the record of what was
 * sent. Headers and bodies hold keys, so it prints neither. `.claude/launch.json` starts it as
 * `stand-in-service`.
 *
 * `STAND_IN_SERVARR_ANSWERS` names a folder whose `<last path segment>.json`, such as
 * `series.json`, answers a media manager's request of that name in place of the empty list.
 *
 * Three variables shape a provider's answers, and each is optional.
 *
 * - `STAND_IN_RECORDS` names an SQLite file of the records to serve, with the tables
 *   `records(service, kind, id, name, year, imdb, tmdb, tvdb)` and
 *   `seasons(service, id, season, episodes)`. A record it does not hold is answered 404. With
 *   no file every id is a record named after itself.
 * - `STAND_IN_DELAY_MS` is how long each answer waits, the service's measured answer time.
 * - `STAND_IN_LIMIT_PER_SECOND` answers 429 to a request past that many in one second, the
 *   service's own limit.
 */

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$uri = $_SERVER['REQUEST_URI'] ?? '';
$path = (string) parse_url(is_string($uri) ? $uri : '', PHP_URL_PATH);
$query = [];
parse_str((string) parse_url(is_string($uri) ? $uri : '', PHP_URL_QUERY), $query);
file_put_contents('php://stderr', sprintf("stand-in received %s %s\n", is_string($method) ? $method : '', $path));

header('Content-Type: application/json');

if (!str_starts_with($path, '/3/') && !str_starts_with($path, '/v4/')) {
    $answers = (string) getenv('STAND_IN_SERVARR_ANSWERS');
    $answer = $answers === '' ? '' : $answers . '/' . basename($path) . '.json';
    echo match (true) {
        str_ends_with($path, '/system/status') => json_encode(['appName' => 'Sonarr', 'instanceName' => 'Stand-in', 'version' => '4.0.0.1'], JSON_THROW_ON_ERROR),
        $answer !== '' && is_file($answer) => (string) file_get_contents($answer),
        default => '[]',
    };

    return;
}

$delay = (int) getenv('STAND_IN_DELAY_MS');
if ($delay > 0) {
    usleep($delay * 1000);
}
if (standInOverLimit((int) getenv('STAND_IN_LIMIT_PER_SECOND'))) {
    http_response_code(429);
    header('Retry-After: 1');
    echo '{"status_message":"Too many requests."}';

    return;
}

[$status, $body] = str_starts_with($path, '/3/')
    ? standInTmdb(substr($path, 2), $query)
    : standInTvdb(substr($path, 3), $query);
http_response_code($status);
echo json_encode($body, JSON_THROW_ON_ERROR);

/**
 * Whether this request is past the limit of the second it falls in. The count lives in a file
 * per port, because `php -S` keeps nothing between requests.
 */
function standInOverLimit(int $limit): bool
{
    if ($limit <= 0) {
        return false;
    }
    $file = sys_get_temp_dir() . '/stand-in-limit-' . (int) ($_SERVER['SERVER_PORT'] ?? 0) . '.txt';
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        return false;
    }
    flock($handle, LOCK_EX);
    [$second, $count] = array_map(intval(...), explode(' ', (string) stream_get_contents($handle)) + [0, 0]);
    $now = time();
    $count = $second === $now ? $count + 1 : 1;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, $now . ' ' . $count);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $count > $limit;
}

/**
 * The record of one id, from `STAND_IN_RECORDS` when it names a file.
 *
 * @return array{name: string, year: int, imdb: string, tmdb: string, tvdb: string, seasons: array<int, int>}|null
 */
function standInRecord(string $service, string $kind, string $id): ?array
{
    $file = (string) getenv('STAND_IN_RECORDS');
    if ($file === '') {
        return ['name' => 'Title ' . $id, 'year' => 2000, 'imdb' => '', 'tmdb' => $service === 'tmdb' ? $id : '', 'tvdb' => $service === 'tvdb' ? $id : '', 'seasons' => $kind === 'series' ? [1 => 10] : []];
    }
    $database = new SQLite3($file, SQLITE3_OPEN_READONLY);
    $statement = $database->prepare('SELECT name, year, imdb, tmdb, tvdb FROM records WHERE service = :service AND kind = :kind AND id = :id');
    if ($statement === false) {
        return null;
    }
    $statement->bindValue(':service', $service);
    $statement->bindValue(':kind', $kind);
    $statement->bindValue(':id', $id);
    $row = $statement->execute();
    $found = $row === false ? false : $row->fetchArray(SQLITE3_ASSOC);
    if (!is_array($found)) {
        return null;
    }
    $seasons = [];
    $seasonStatement = $database->prepare('SELECT season, episodes FROM seasons WHERE service = :service AND id = :id ORDER BY season');
    if ($seasonStatement !== false) {
        $seasonStatement->bindValue(':service', $service);
        $seasonStatement->bindValue(':id', $id);
        $rows = $seasonStatement->execute();
        while ($rows !== false && is_array($season = $rows->fetchArray(SQLITE3_ASSOC))) {
            $seasons[(int) $season['season']] = (int) $season['episodes'];
        }
    }

    return [
        'name' => (string) $found['name'],
        'year' => (int) $found['year'],
        'imdb' => (string) $found['imdb'],
        'tmdb' => (string) $found['tmdb'],
        'tvdb' => (string) $found['tvdb'],
        'seasons' => $seasons,
    ];
}

/**
 * The id another scheme's id names, from the records file.
 */
function standInLookup(string $service, string $kind, string $column, string $value): string
{
    $file = (string) getenv('STAND_IN_RECORDS');
    if ($file === '' || !in_array($column, ['imdb', 'tmdb', 'tvdb'], true)) {
        return '';
    }
    $database = new SQLite3($file, SQLITE3_OPEN_READONLY);
    $statement = $database->prepare('SELECT id FROM records WHERE service = :service AND kind = :kind AND ' . $column . ' = :value LIMIT 1');
    if ($statement === false) {
        return '';
    }
    $statement->bindValue(':service', $service);
    $statement->bindValue(':kind', $kind);
    $statement->bindValue(':value', $value);
    $row = $statement->execute();
    $found = $row === false ? false : $row->fetchArray(SQLITE3_NUM);

    return is_array($found) ? (string) $found[0] : '';
}

/**
 * The search results for a name, the records whose name starts with it.
 *
 * @return list<array{id: string, name: string, year: int}>
 */
function standInSearch(string $service, string $kind, string $name): array
{
    $file = (string) getenv('STAND_IN_RECORDS');
    if ($file === '' || trim($name) === '') {
        return [];
    }
    $database = new SQLite3($file, SQLITE3_OPEN_READONLY);
    $statement = $database->prepare('SELECT id, name, year FROM records WHERE service = :service AND kind = :kind AND name LIKE :name LIMIT 5');
    if ($statement === false) {
        return [];
    }
    $statement->bindValue(':service', $service);
    $statement->bindValue(':kind', $kind);
    $statement->bindValue(':name', str_replace(['%', '_'], ['\%', '\_'], trim($name)) . '%');
    $rows = $statement->execute();
    $out = [];
    while ($rows !== false && is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
        $out[] = ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'year' => (int) $row['year']];
    }

    return $out;
}

/**
 * A TMDB answer: the connection test's key check, a movie, a series with its appended seasons,
 * a find, or a search.
 *
 * @param array<array-key, mixed> $query
 * @return array{0: int, 1: array<array-key, mixed>}
 */
function standInTmdb(string $path, array $query): array
{
    $notFound = [404, ['status_code' => 34, 'status_message' => 'The resource you requested could not be found.']];
    // The connection test's key check, as TMDB answers an accepted key.
    if ($path === '/authentication') {
        return [200, ['success' => true, 'status_code' => 1, 'status_message' => 'Success.']];
    }
    if (preg_match('~^/(movie|tv)/(\d+)$~', $path, $match) === 1) {
        $kind = $match[1] === 'movie' ? 'movie' : 'series';
        $record = standInRecord('tmdb', $kind, $match[2]);
        if ($record === null) {
            return $notFound;
        }
        $body = [
            'id' => (int) $match[2],
            'original_language' => 'en',
            'overview' => 'A stand-in record.',
            'genres' => [['id' => 18, 'name' => 'Drama']],
            'vote_average' => 7.1,
            'vote_count' => 100,
            'status' => $kind === 'movie' ? 'Released' : 'Ended',
            'poster_path' => '/p' . $match[2] . '.jpg',
            'backdrop_path' => '/b' . $match[2] . '.jpg',
            'external_ids' => ['imdb_id' => $record['imdb'] === '' ? null : $record['imdb'], 'tvdb_id' => $record['tvdb'] === '' ? null : (int) $record['tvdb']],
        ];
        if ($kind === 'movie') {
            $body += ['title' => $record['name'], 'original_title' => $record['name'], 'release_date' => $record['year'] . '-01-01', 'runtime' => 100, 'imdb_id' => $record['imdb']];
        } else {
            $episodes = array_sum($record['seasons']);
            $seasons = [];
            foreach ($record['seasons'] as $season => $count) {
                $seasons[] = ['season_number' => $season, 'episode_count' => $count, 'name' => 'Season ' . $season, 'air_date' => $record['year'] . '-01-01'];
            }
            $body += ['name' => $record['name'], 'original_name' => $record['name'], 'first_air_date' => $record['year'] . '-01-01', 'episode_run_time' => [45], 'number_of_episodes' => $episodes, 'seasons' => $seasons, 'episode_groups' => ['results' => []]];
            foreach (explode(',', (string) ($query['append_to_response'] ?? '')) as $append) {
                if (preg_match('~^season/(\d+)$~', $append, $seasonMatch) === 1) {
                    $number = (int) $seasonMatch[1];
                    $list = [];
                    for ($episode = 1; $episode <= ($record['seasons'][$number] ?? 0); $episode++) {
                        $list[] = ['id' => (int) $match[2] * 1000 + $number * 100 + $episode, 'episode_number' => $episode, 'season_number' => $number, 'name' => 'Episode ' . $episode, 'air_date' => $record['year'] . '-01-01', 'runtime' => 45, 'overview' => '', 'crew' => []];
                    }
                    $body[$append] = ['season_number' => $number, 'episodes' => $list];
                }
            }
        }

        return [200, $body];
    }
    if (preg_match('~^/find/(.+)$~', $path, $match) === 1) {
        $column = match ((string) ($query['external_source'] ?? '')) {
            'imdb_id' => 'imdb',
            'tvdb_id' => 'tvdb',
            default => '',
        };
        $movie = standInLookup('tmdb', 'movie', $column, rawurldecode($match[1]));
        $series = standInLookup('tmdb', 'series', $column, rawurldecode($match[1]));

        return [200, ['movie_results' => $movie === '' ? [] : [['id' => (int) $movie]], 'tv_results' => $series === '' ? [] : [['id' => (int) $series]], 'tv_episode_results' => []]];
    }
    if (preg_match('~^/search/(movie|tv)$~', $path, $match) === 1) {
        $results = [];
        foreach (standInSearch('tmdb', $match[1] === 'movie' ? 'movie' : 'series', (string) ($query['query'] ?? '')) as $found) {
            $results[] = ['id' => (int) $found['id'], 'title' => $found['name'], 'name' => $found['name'], 'original_title' => $found['name'], 'original_name' => $found['name'], 'release_date' => $found['year'] . '-01-01', 'first_air_date' => $found['year'] . '-01-01', 'original_language' => 'en', 'overview' => ''];
        }

        return [200, ['page' => 1, 'results' => $results, 'total_results' => count($results)]];
    }

    return $notFound;
}

/**
 * A TheTVDB answer: a login, the connection test's probe, a series or a movie, its episodes, a
 * remote id, or a search.
 *
 * @param array<array-key, mixed> $query
 * @return array{0: int, 1: array<array-key, mixed>}
 */
function standInTvdb(string $path, array $query): array
{
    $notFound = [404, ['status' => 'failure', 'message' => 'NotFoundException', 'data' => null]];
    if ($path === '/login') {
        $claims = rtrim(strtr(base64_encode((string) json_encode(['exp' => time() + 30 * 86_400])), '+/', '-_'), '=');

        return [200, ['status' => 'success', 'data' => ['token' => 'stand-in.' . $claims . '.unsigned']]];
    }
    // The connection test's probe under a token, as TheTVDB answers it.
    if ($path === '/genders') {
        return [200, ['status' => 'success', 'data' => [['id' => 1, 'name' => 'Male'], ['id' => 2, 'name' => 'Female'], ['id' => 3, 'name' => 'Other']]]];
    }
    if (preg_match('~^/(series|movies)/(\d+)/extended$~', $path, $match) === 1) {
        $kind = $match[1] === 'series' ? 'series' : 'movie';
        $record = standInRecord('tvdb', $kind, $match[2]);
        if ($record === null) {
            return $notFound;
        }
        $remote = [];
        if ($record['imdb'] !== '') {
            $remote[] = ['id' => $record['imdb'], 'type' => 2, 'sourceName' => 'IMDB'];
        }
        if ($record['tmdb'] !== '') {
            $remote[] = ['id' => $record['tmdb'], 'type' => 12, 'sourceName' => 'TheMovieDB.com'];
        }
        $data = [
            'id' => (int) $match[2],
            'name' => $record['name'],
            'slug' => 'stand-in-' . $match[2],
            'year' => (string) $record['year'],
            'originalLanguage' => 'eng',
            'originalCountry' => 'usa',
            'image' => '/banners/stand-in/' . $match[2] . '.jpg',
            'remoteIds' => $remote,
            'genres' => [['id' => 1, 'name' => 'Drama']],
            'status' => ['id' => 2, 'name' => $kind === 'series' ? 'Ended' : 'Released'],
            'artworks' => [],
            'nameTranslations' => ['eng'],
            'overviewTranslations' => ['eng'],
            'translations' => ['nameTranslations' => [['language' => 'eng', 'name' => $record['name']]], 'overviewTranslations' => [['language' => 'eng', 'overview' => 'A stand-in record.']]],
        ];
        if ($kind === 'series') {
            $seasons = [];
            foreach (array_keys($record['seasons']) as $season) {
                $seasons[] = ['id' => (int) $match[2] * 100 + $season, 'number' => $season, 'type' => ['id' => 1, 'type' => 'official', 'name' => 'Aired Order']];
            }
            $data += ['firstAired' => $record['year'] . '-01-01', 'averageRuntime' => 45, 'seasons' => $seasons, 'seasonTypes' => [['id' => 1, 'type' => 'official', 'name' => 'Aired Order']]];
        } else {
            $data += ['runtime' => 100, 'first_release' => ['country' => 'usa', 'date' => $record['year'] . '-01-01']];
        }

        return [200, ['status' => 'success', 'data' => $data]];
    }
    if (preg_match('~^/series/(\d+)/episodes/([^/]+)/([^/]+)$~', $path, $match) === 1) {
        $record = standInRecord('tvdb', 'series', $match[1]);
        if ($record === null) {
            return $notFound;
        }
        $all = [];
        foreach ($record['seasons'] as $season => $count) {
            for ($episode = 1; $episode <= $count; $episode++) {
                $all[] = ['id' => (int) $match[1] * 1000 + $season * 100 + $episode, 'seasonNumber' => $season, 'number' => $episode, 'name' => 'Episode ' . $episode, 'aired' => $record['year'] . '-01-01', 'runtime' => 45, 'overview' => ''];
            }
        }
        $page = (int) ($query['page'] ?? 0);

        return [200, ['status' => 'success', 'data' => ['episodes' => array_slice($all, $page * 500, 500)], 'links' => ['total_items' => count($all), 'page_size' => 500]]];
    }
    if (preg_match('~^/search/remoteid/(.+)$~', $path, $match) === 1) {
        $value = rawurldecode($match[1]);
        $column = str_starts_with($value, 'tt') ? 'imdb' : 'tmdb';
        $data = [];
        foreach (['series', 'movie'] as $kind) {
            $id = standInLookup('tvdb', $kind, $column, $value);
            if ($id !== '') {
                $data[] = [$kind => ['id' => (int) $id]];
            }
        }

        return [200, ['status' => 'success', 'data' => $data]];
    }
    if ($path === '/search') {
        $data = [];
        foreach (standInSearch('tvdb', ($query['type'] ?? '') === 'movie' ? 'movie' : 'series', (string) ($query['query'] ?? '')) as $found) {
            $data[] = ['tvdb_id' => $found['id'], 'name' => $found['name'], 'year' => (string) $found['year'], 'primary_language' => 'eng', 'translations' => ['eng' => $found['name']]];
        }

        return [200, ['status' => 'success', 'data' => $data]];
    }

    return $notFound;
}
