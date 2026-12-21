<?php

declare(strict_types=1);

namespace Tests\Support\Connections\Servarr;

use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;

/**
 * The movie files of one movie as a Radarr keeps them, for what Tabularr asks about them. It does what Radarr does: a
 * path keeps its record whatever file is there, a library scan drops the record of a path that is gone and gives a
 * new path a record read from its name, a Manual Import gives a file a new record and makes the movie show the file
 * it imported last, and the bulk write changes the details alone. Every file of a movie is on the movie.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class FakeRadarrRecords extends HttpClient
{
    public const string FOLDER = '/media/Movie (2010)';

    public const int MOVIE = 9;

    public const array WEBDL = ['id' => 3, 'name' => 'WEBDL-1080p', 'source' => 'webdl', 'resolution' => 1080];
    public const array WEBDL_720 = ['id' => 5, 'name' => 'WEBDL-720p', 'source' => 'webdl', 'resolution' => 720];
    public const array BLURAY = ['id' => 7, 'name' => 'Bluray-1080p', 'source' => 'bluray', 'resolution' => 1080];
    public const array BLURAY_720 = ['id' => 6, 'name' => 'Bluray-720p', 'source' => 'bluray', 'resolution' => 720];

    private const array LANGUAGES = [0 => 'Unknown', 1 => 'English', 4 => 'German'];

    /** @var list<string> Every request, such as "PUT /moviefile/bulk". */
    public array $asked = [];

    /** @var array<int, array<string, mixed>> By the record's ID. */
    public array $files = [];

    /** @var list<array<string, mixed>> The files of every Manual Import command, as the command named them. */
    public array $imported = [];

    /** The record of the file the movie shows. */
    public int $shown = 0;

    /** @var list<string> The requests it does not answer, such as "GET /parse", while it answers the rest. */
    public array $refused = [];

    private int $next = 900;

    public function __construct()
    {
        // No parent constructor: nothing is sent.
    }

    /** @param array<string, mixed> $details */
    public function change(string $name, array $details): void
    {
        $id = $this->idOf($name);
        $this->files[$id] = $details + $this->files[$id];
    }

    /** @param array<string, mixed> $details */
    public function has(string $name, array $details = []): void
    {
        $id = ++$this->next;
        $this->files[$id] = $details + [
            'id'           => $id,
            'movieId'      => self::MOVIE,
            'path'         => self::FOLDER . '/' . $name,
            'size'         => 2000 + $id,
            'quality'      => ['quality' => self::WEBDL, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
            'languages'    => [['id' => 1, 'name' => 'English']],
            'releaseGroup' => '',
            'edition'      => '',
            'indexerFlags' => 0,
            'sceneName'    => '',
            'mediaInfo'    => ['audioLanguages' => 'eng', 'resolution' => '1920x800'],
        ];
        $this->shown = $this->shown === 0 ? $id : $this->shown;
    }

    /**
     * Reads the disk, where the files have the names `$names` now.
     *
     * @param list<string> $names
     */
    public function scan(array $names): void
    {
        foreach (array_keys($this->files) as $id) {
            if (!in_array($this->nameOf($id), $names, true)) {
                $this->forget($id);
            }
        }
        foreach ($names as $name) {
            if ($this->idOf($name) === 0) {
                $read = $this->read($name);
                $this->has($name, ['quality' => $read['quality'], 'releaseGroup' => $read['releaseGroup'], 'edition' => $read['edition']]);
            }
        }
    }

    /** The number of the name's record, or 0. */
    public function idOf(string $name): int
    {
        return array_find_key($this->files, static fn(array $file): bool => ($file['path'] ?? '') === self::FOLDER . '/' . $name) ?? 0;
    }

    /** @return array<string, mixed> What the name's record says: the quality, the group, the edition, the scene name, and whether the movie shows it. */
    public function record(string $name): array
    {
        $id = $this->idOf($name);
        if ($id === 0) {
            return [];
        }
        $file = $this->files[$id];

        return [
            'quality' => Cast::toStringKeyedArray(Cast::toStringKeyedArray($file['quality'])['quality'] ?? null)['name'] ?? '',
            'group'   => $file['releaseGroup'],
            'edition' => $file['edition'],
            'scene'   => $file['sceneName'],
            'shown'   => $id === $this->shown,
        ];
    }

    /** @param array<array-key, mixed> $command A Manual Import command's files, which stay where they are. */
    public function import(array $command): void
    {
        $files = array_values(array_map(Cast::toStringKeyedArray(...), array_filter($command, is_array(...))));
        $this->asked[] = 'POST /command ManualImport';
        array_push($this->imported, ...$files);
        foreach ($files as $file) {
            $name = basename(Cast::toString($file['path']));
            $this->forget($this->idOf($name));
            $this->has($name, array_intersect_key($file, ['quality' => 1, 'languages' => 1, 'releaseGroup' => 1, 'indexerFlags' => 1, 'edition' => 1, 'sceneName' => 1]));
            $this->shown = $this->idOf($name);
        }
    }

    #[\Override]
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        $path = str_replace('/api/v3', '', (string) parse_url($url, PHP_URL_PATH));
        $this->asked[] = $method . ' ' . $path;
        if (in_array($method . ' ' . $path, $this->refused, true)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];
        }
        if ($method === 'PUT') {
            foreach (is_array($jsonBody) ? $jsonBody : [] as $file) {
                $file = Cast::toStringKeyedArray($file);
                $this->files[Cast::toInt($file['id'])] = $file + $this->files[Cast::toInt($file['id'])];
            }

            return self::answer([]);
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $name = is_string($query['title'] ?? null) ? $query['title'] : '';

        return self::answer(match ($path) {
            '/moviefile'         => array_values($this->files),
            '/history/movie'     => [],
            '/parse'             => ['movie' => ['id' => self::MOVIE], 'parsedMovieInfo' => $this->read($name)],
            '/qualitydefinition' => array_map(static fn(array $quality): array => ['quality' => $quality, 'title' => $quality['name']], [self::WEBDL, self::WEBDL_720, self::BLURAY, self::BLURAY_720]),
            '/language'          => array_map(static fn(int $id, string $language): array => ['id' => $id, 'name' => $language], array_keys(self::LANGUAGES), self::LANGUAGES),
            default              => [],
        });
    }

    private function nameOf(int $id): string
    {
        return basename(Cast::toString($this->files[$id]['path'] ?? ''));
    }

    private function forget(int $id): void
    {
        unset($this->files[$id]);
        if ($this->shown === $id) {
            $this->shown = 0;
        }
    }

    /** @return array<string, mixed> What Radarr reads of a release in a name, for the forms the tests use, with the quality it assumes for a Matroska file that states none. */
    private function read(string $name): array
    {
        $quality = match (true) {
            str_contains($name, 'Bluray-720p')  => self::BLURAY_720,
            str_contains($name, 'Bluray-1080p') => self::BLURAY,
            str_ends_with($name, '.mkv')        => self::WEBDL,
            default                             => ['id' => 0, 'name' => 'Unknown', 'source' => 'unknown', 'resolution' => 0],
        };

        return [
            'quality'      => ['quality' => $quality, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
            'languages'    => [['id' => 0, 'name' => 'Unknown']],
            'releaseGroup' => preg_match('/-([A-Z]{3})\.\w+$/', $name, $found) === 1 ? $found[1] : '',
            'edition'      => preg_match('/\{edition-([^}]+)\}/', $name, $found) === 1 ? $found[1] : '',
        ];
    }

    /** @return HttpResponse */
    private static function answer(mixed $data): array
    {
        return ['ok' => true, 'status' => 200, 'body' => json_encode($data, JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
    }
}
