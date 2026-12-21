<?php

declare(strict_types=1);

namespace Tests\Support\Connections\Servarr;

use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;

/**
 * The file records of one series as a Sonarr keeps them, for what Tabularr asks about them. It does what
 * Sonarr 4.0.20 does: a path keeps its record whatever file is there, a path that is gone loses its record
 * with the next library scan, a new path gets a record read from its name, a Manual Import gives a file a
 * new record, and the bulk write changes the details alone.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class FakeSonarrRecords extends HttpClient
{
    public const string FOLDER = '/media/Show (2012)';

    public const array WEBDL = ['id' => 3, 'name' => 'WEBDL-1080p', 'source' => 'web', 'resolution' => 1080];
    public const array SDTV = ['id' => 1, 'name' => 'SDTV', 'source' => 'television', 'resolution' => 480];
    public const array HDTV = ['id' => 9, 'name' => 'HDTV-1080p', 'source' => 'television', 'resolution' => 1080];
    public const array BLURAY = ['id' => 7, 'name' => 'Bluray-1080p', 'source' => 'bluray', 'resolution' => 1080];
    public const array BLURAY_720 = ['id' => 6, 'name' => 'Bluray-720p', 'source' => 'bluray', 'resolution' => 720];

    private const array LANGUAGES = [0 => 'Unknown', 1 => 'English', 4 => 'German', 8 => 'Japanese'];

    /** @var list<string> Every request, such as "PUT /episodefile/bulk". */
    public array $asked = [];

    /** @var array<int, array<string, mixed>> By the record's ID. */
    public array $files = [];

    /** @var array<int, int> The record of each episode, by the episode's ID, which is its season times 100 and its number. */
    public array $on = [];

    /** @var list<array<string, mixed>> The history of the records it dropped, the oldest first. */
    public array $dropped = [];

    /** Whether it answers at all. */
    public bool $isUp = true;

    /** @var list<string> The requests it does not answer, such as "GET /history/series", while it answers the rest. */
    public array $refused = [];

    /** Whether a Manual Import puts a file on the episodes the command names, or leaves it on none. */
    public bool $takesEpisodes = true;

    /** Whether it stops answering once a Manual Import is done. */
    public bool $goesAwayAfterImport = false;

    /** @var array<int, array<string, mixed>> By the episode's ID. */
    private array $episodes = [];

    private int $next = 500;

    public function __construct()
    {
        // No parent constructor: nothing is sent.
        foreach ([101 => 'Pilot', 102 => 'The French Connection', 103 => 'Spider-Man', 104 => 'A Proper Burial', 1 => 'A special'] as $id => $title) {
            $number = $id % 100;
            $season = intdiv($id, 100);
            $this->on[$id] = 0;
            $this->episodes[$id] = [
                'id'                    => $id,
                'seasonNumber'          => $season,
                'episodeNumber'         => $number,
                'absoluteEpisodeNumber' => $season === 1 ? $number + 20 : null,
                'airDate'               => sprintf('2012-0%d-%02d', $season + 1, $number),
                'title'                 => $title,
            ];
        }
    }

    /**
     * Gives the series a file, on the episodes `$on`.
     *
     * @param list<int> $on
     * @param array<string, mixed> $details
     */
    public function has(string $name, array $on, array $details = []): void
    {
        $id = ++$this->next;
        $this->files[$id] = $details + [
            'id'           => $id,
            'path'         => self::FOLDER . '/' . $name,
            'quality'      => ['quality' => self::HDTV, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
            'languages'    => [['id' => 1, 'name' => 'English']],
            'releaseGroup' => '',
            'indexerFlags' => 0,
            'releaseType'  => 'singleEpisode',
            'sceneName'    => '',
            'mediaInfo'    => ['audioLanguages' => 'eng', 'resolution' => '1920x1080'],
        ];
        foreach ($on as $episode) {
            $this->on[$episode] = $id;
        }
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
                foreach (array_keys($this->on, $id, true) as $episode) {
                    $this->dropped[] = [
                        'episodeId'   => $episode,
                        'sourceTitle' => $this->files[$id]['path'],
                        'quality'     => $this->files[$id]['quality'],
                        'languages'   => $this->files[$id]['languages'],
                        'date'        => gmdate('Y-m-d\TH:i:s\Z', 1_700_000_000 + 60 * $id),
                        'eventType'   => 'episodeFileDeleted',
                        'data'        => ['reason' => 'MissingFromDisk', 'releaseGroup' => $this->files[$id]['releaseGroup'], 'indexerFlags' => '1'],
                    ];
                }
                $this->forget($id);
            }
        }
        foreach ($names as $name) {
            $on = array_column($this->numbered($name), 'id');
            if ($this->idOf($name) === 0 && $on !== []) {
                $info = $this->read($name);
                $this->has($name, array_map(Cast::toInt(...), $on), ['quality' => $info['quality'], 'releaseGroup' => $info['releaseGroup']]);
            }
        }
    }

    /** The number of the name's record, or 0. */
    public function idOf(string $name): int
    {
        return array_find_key($this->files, static fn(array $file): bool => ($file['path'] ?? '') === self::FOLDER . '/' . $name) ?? 0;
    }

    /** @param array<string, mixed> $details */
    public function change(string $name, array $details): void
    {
        $id = $this->idOf($name);
        $this->files[$id] = $details + $this->files[$id];
    }

    /** @return array<string, mixed> What the name's record says: the episodes, the quality, the revision, the languages, and the group. */
    public function record(string $name): array
    {
        $id = $this->idOf($name);
        if ($id === 0) {
            return [];
        }
        $file = $this->files[$id];
        $quality = Cast::toStringKeyedArray($file['quality']);

        return [
            'on'       => array_keys($this->on, $id, true),
            'quality'  => Cast::toStringKeyedArray($quality['quality'] ?? null)['name'] ?? '',
            'version'  => Cast::toStringKeyedArray($quality['revision'] ?? null)['version'] ?? 0,
            'language' => implode(',', array_map(static fn(mixed $language): string => is_array($language) ? Cast::toString($language['name'] ?? '') : '', is_array($file['languages']) ? $file['languages'] : [])),
            'group'    => $file['releaseGroup'],
        ];
    }

    /** @param array<array-key, mixed> $command A Manual Import command's files, which stay where they are. */
    public function import(array $command): void
    {
        $files = array_values(array_map(Cast::toStringKeyedArray(...), array_filter($command, is_array(...))));
        $this->asked[] = 'POST /command ManualImport';
        $names = array_map(static fn(array $file): string => basename(Cast::toString($file['path'])), $files);
        foreach ($names as $name) {
            $this->forget($this->idOf($name));
        }
        $this->isUp = !$this->goesAwayAfterImport;
        foreach ($files as $index => $file) {
            $on = is_array($file['episodeIds']) && $this->takesEpisodes ? array_values(array_map(Cast::toInt(...), $file['episodeIds'])) : [];
            $this->has($names[$index], $on, array_intersect_key($file, ['quality' => 1, 'languages' => 1, 'releaseGroup' => 1, 'indexerFlags' => 1]));
        }
    }

    #[\Override]
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        $path = str_replace('/api/v3', '', (string) parse_url($url, PHP_URL_PATH));
        $this->asked[] = $method . ' ' . $path;
        if (!$this->isUp || in_array($method . ' ' . $path, $this->refused, true)) {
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
            '/episodefile'       => array_values($this->files),
            '/episode'           => array_map(fn(array $episode): array => $episode + ['episodeFileId' => $this->on[Cast::toInt($episode['id'])]], array_values($this->episodes)),
            '/history/series'    => $this->dropped,
            '/parse'             => ['series' => ['id' => 7], 'parsedEpisodeInfo' => $this->read($name), 'episodes' => $this->numbered($name)],
            '/qualitydefinition' => array_map(static fn(array $quality): array => ['quality' => $quality, 'title' => $quality['name']], [self::SDTV, self::WEBDL, self::HDTV, self::BLURAY, self::BLURAY_720]),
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
        $this->on = array_map(static fn(int $file): int => $file === $id ? 0 : $file, $this->on);
    }

    /** @return array<string, mixed> What Sonarr reads of a release in a name, for the forms the tests use. */
    private function read(string $name): array
    {
        $quality = match (true) {
            str_contains($name, 'Bluray-720p')                                        => self::BLURAY_720,
            str_ends_with($name, '.mkv'), preg_match('/\b1080p\b/', $name) === 1 => self::HDTV,
            default                                                                    => ['id' => 0, 'name' => 'Unknown', 'source' => 'unknown', 'resolution' => 0],
        };
        $language = preg_match('/French|GERMAN/', $name) === 1 ? 4 : 0;

        return [
            'quality'                => ['quality' => $quality, 'revision' => ['version' => preg_match('/\bPROPER\b/i', $name) === 1 ? 2 : 1, 'real' => 0, 'isRepack' => false]],
            'languages'              => [['id' => $language, 'name' => self::LANGUAGES[$language]]],
            'releaseGroup'           => preg_match('/-([A-Z]{3}|Man)\.\w+$/', $name, $found) === 1 ? $found[1] : '',
            'seasonNumber'           => 0,
            'episodeNumbers'         => [],
            'absoluteEpisodeNumbers' => [],
            'airDate'                => '',
        ];
    }

    /** @return list<array<string, mixed>> The episodes a name numbers by a season and episodes, an air date, or an absolute number. */
    private function numbered(string $name): array
    {
        if (preg_match('/S(\d+)E(\d+)(?:-E(\d+))?/', $name, $found) === 1) {
            $ids = [(int) $found[1] * 100 + (int) $found[2], (int) $found[1] * 100 + (int) ($found[3] ?? $found[2])];

            return array_values(array_filter($this->episodes, static fn(array $episode): bool => in_array($episode['id'], $ids, true)));
        }
        if (preg_match('/\d{4}-\d{2}-\d{2}/', $name, $found) === 1) {
            return array_values(array_filter($this->episodes, static fn(array $episode): bool => $episode['airDate'] === $found[0]));
        }
        $absolute = preg_match('/ - (\d{2})\b/', $name, $found) === 1 ? (int) $found[1] : -1;

        return array_values(array_filter($this->episodes, static fn(array $episode): bool => $episode['absoluteEpisodeNumber'] === $absolute));
    }

    /** @return HttpResponse */
    private static function answer(mixed $data): array
    {
        return ['ok' => true, 'status' => 200, 'body' => json_encode($data, JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
    }
}
