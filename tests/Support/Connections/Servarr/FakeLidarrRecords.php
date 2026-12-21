<?php

declare(strict_types=1);

namespace Tests\Support\Connections\Servarr;

use App\Core\Http\HttpClient;
use App\Core\Utils\Cast;

/**
 * The track files of one album as a Lidarr keeps them, for what Tabularr asks about them. It does what Lidarr does:
 * a library scan drops the record of a path that is gone, reads a path that holds another file than before again
 * into the same record, which keeps its tracks and takes the file's size and the quality of its audio, and gives a
 * new path a record of the tracks its file's tags name, with the quality of the file's audio and no release group,
 * a Manual Import gives a file a new record on the tracks the command names, and the editor gives every
 * file of one request the same quality and release group. Lidarr reads no file name, so it has no `GET /parse`,
 * and its history says nothing of a record its library scan dropped.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class FakeLidarrRecords extends HttpClient
{
    public const string FOLDER = '/music/Artist/Album (2012)';

    public const int ALBUM = 40;
    public const int ARTIST = 4;

    /** The release a person chose for the album, which Lidarr marks monitored. */
    public const int RELEASE = 402;

    public const array FLAC = ['id' => 6, 'name' => 'FLAC'];
    public const array MP3 = ['id' => 4, 'name' => 'MP3-320'];

    /** @var list<string> Every request, such as "PUT /trackfile/editor". */
    public array $asked = [];

    /** @var array<int, array<string, mixed>> By the record's ID. */
    public array $files = [];

    /** @var array<int, int> The record of each track, by the track's ID. */
    public array $on = [];

    /** @var list<array<string, mixed>> The files of every Manual Import command, as the command named them. */
    public array $imported = [];

    /** Whether it answers at all. */
    public bool $isUp = true;

    /** Whether it answers a read of the album, which a Manual Import names. */
    public bool $answersAlbum = true;

    /** @var array<int, string> The title of each track, by its ID. */
    private array $tracks = [4001 => 'Overture', 4002 => 'Second Song', 4003 => 'Finale'];

    private int $next = 700;

    public function __construct()
    {
        // No parent constructor: nothing is sent.
        foreach (array_keys($this->tracks) as $track) {
            $this->on[$track] = 0;
        }
    }

    /**
     * Gives the album a file, on the tracks `$on`.
     *
     * @param list<int> $on
     * @param array<string, mixed> $details
     */
    public function has(string $name, array $on, array $details = []): void
    {
        $id = ++$this->next;
        $this->files[$id] = $details + [
            'id'           => $id,
            'artistId'     => self::ARTIST,
            'albumId'      => self::ALBUM,
            'path'         => self::FOLDER . '/' . $name,
            'size'         => 1000 + $id,
            'quality'      => ['quality' => self::FLAC, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
            'releaseGroup' => '',
            'indexerFlags' => 0,
            'mediaInfo'    => ['audioLanguages' => 'eng'],
        ];
        foreach ($on as $track) {
            $this->on[$track] = $id;
        }
    }

    /**
     * Reads the disk, where each file name holds a file whose tags name the tracks given with it, and whose audio
     * is the quality given with it, FLAC when none is. A path whose record is on other tracks holds another file.
     *
     * @param array<string, list<int>> $tagged
     * @param array<string, array<string, mixed>> $audio
     */
    public function scan(array $tagged, array $audio = []): void
    {
        foreach (array_keys($this->files) as $id) {
            if (!array_key_exists($this->nameOf($id), $tagged)) {
                $this->forget($id);
            }
        }
        foreach ($tagged as $name => $tracks) {
            $quality = ['quality' => ['quality' => $audio[$name] ?? self::FLAC, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]]];
            $id = $this->idOf($name);
            if ($id === 0) {
                $this->has($name, $tracks, $quality);
            } elseif (array_keys($this->on, $id, true) !== $tracks) {
                $this->files[$id] = ['size' => Cast::toInt($this->files[$id]['size']) + 1] + $quality + $this->files[$id];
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

    /** @return array<string, mixed> What the name's record says: the tracks, the quality, and the group. */
    public function record(string $name): array
    {
        $id = $this->idOf($name);
        if ($id === 0) {
            return [];
        }
        $file = $this->files[$id];

        return [
            'on'      => array_keys($this->on, $id, true),
            'quality' => Cast::toStringKeyedArray(Cast::toStringKeyedArray($file['quality'])['quality'] ?? null)['name'] ?? '',
            'group'   => $file['releaseGroup'],
        ];
    }

    /** @param array<array-key, mixed> $command A Manual Import command's files, which stay where they are. */
    public function import(array $command): void
    {
        $files = array_values(array_map(Cast::toStringKeyedArray(...), array_filter($command, is_array(...))));
        $this->asked[] = 'POST /command ManualImport';
        array_push($this->imported, ...$files);
        $names = array_map(static fn(array $file): string => basename(Cast::toString($file['path'])), $files);
        foreach ($names as $name) {
            $this->forget($this->idOf($name));
        }
        foreach ($files as $index => $file) {
            $on = is_array($file['trackIds'] ?? null) ? array_values(array_map(Cast::toInt(...), $file['trackIds'])) : [];
            $this->has($names[$index], $on, array_intersect_key($file, ['quality' => 1, 'releaseGroup' => 1, 'indexerFlags' => 1]));
        }
    }

    #[\Override]
    public function request(string $method, string $url, #[\SensitiveParameter] array $headers = [], array|string|null $jsonBody = null, array $options = []): array
    {
        $path = str_replace('/api/v1', '', (string) parse_url($url, PHP_URL_PATH));
        $this->asked[] = $method . ' ' . $path;
        if (!$this->isUp || (!$this->answersAlbum && $path === '/album/' . self::ALBUM)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Connection refused', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];
        }
        if ($method === 'PUT' && $path === '/trackfile/editor') {
            $edit = Cast::toStringKeyedArray($jsonBody);
            foreach (is_array($edit['trackFileIds'] ?? null) ? $edit['trackFileIds'] : [] as $id) {
                $this->files[Cast::toInt($id)] = array_intersect_key($edit, ['quality' => 1, 'releaseGroup' => 1]) + $this->files[Cast::toInt($id)];
            }

            return self::answer([]);
        }

        return self::answer(match ($path) {
            '/trackfile'               => array_values($this->files),
            '/track'                   => array_map(fn(int $id, string $title): array => ['id' => $id, 'albumId' => self::ALBUM, 'title' => $title, 'trackFileId' => $this->on[$id]], array_keys($this->tracks), $this->tracks),
            '/album/' . self::ALBUM    => ['id' => self::ALBUM, 'artistId' => self::ARTIST, 'title' => 'Album', 'releases' => [['id' => 401, 'monitored' => false], ['id' => self::RELEASE, 'monitored' => true]]],
            '/qualitydefinition'       => array_map(static fn(array $quality): array => ['quality' => $quality, 'title' => $quality['name']], [self::MP3, self::FLAC]),
            default                    => [],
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

    /** @return HttpResponse */
    private static function answer(mixed $data): array
    {
        return ['ok' => true, 'status' => 200, 'body' => json_encode($data, JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
    }
}
