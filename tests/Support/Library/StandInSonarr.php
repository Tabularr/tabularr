<?php

declare(strict_types=1);

namespace Tests\Support\Library;

/**
 * A Sonarr that holds the series of one test: its episodes, and its files with the episodes it has each on. It
 * answers the paths the Sonarr sync asks, and 503 to everything while it is down.
 */
final class StandInSonarr
{
    public bool $down = false;
    /** @var list<string> The addresses asked. */
    public array $asked = [];
    /** @var array<string, array{id: int, size: int, on: list<string>}> Sonarr's files, by path, each on episodes as S01E02. */
    private array $files = [];
    private int $nextRecord = 100;

    /** @param non-empty-array<string, string> $episodes The title of each episode, by its number as S01E02. */
    public function __construct(private readonly string $path, private readonly array $episodes) {}

    /**
     * Has a file on these episodes, as after an import. A file Sonarr holds at the path already keeps its record.
     *
     * @param list<string> $on
     */
    public function has(string $path, int $size, array $on): void
    {
        $this->files[$path] = ['id' => $this->files[$path]['id'] ?? $this->nextRecord++, 'size' => $size, 'on' => $on];
    }

    public function forget(string $path): void
    {
        unset($this->files[$path]);
    }

    /** @return array{int, string} */
    public function answer(string $url): array
    {
        $this->asked[] = $url;
        if ($this->down) {
            return [503, ''];
        }
        $series = ['id' => 7, 'title' => basename($this->path), 'path' => $this->path, 'tvdbId' => 1, 'seasons' => []];

        return [200, json_encode(match (true) {
            str_contains($url, '/episodefile') => array_map(static fn(string $path, array $file): array => ['id' => $file['id'], 'seriesId' => 7, 'path' => $path, 'size' => $file['size'], 'quality' => ['quality' => ['id' => 7, 'name' => 'Bluray-1080p']], 'customFormats' => [['id' => 5, 'name' => 'Remaster']], 'releaseGroup' => 'STANDIN'], array_keys($this->files), array_values($this->files)),
            str_contains($url, '/episode')     => $this->episodes(),
            str_ends_with($url, '/series/7')   => $series,
            str_contains($url, '/series')      => [$series],
            default                            => [],
        }, JSON_THROW_ON_ERROR)];
    }

    /** @return list<array<string, mixed>> */
    private function episodes(): array
    {
        $listed = [];
        foreach ($this->episodes as $episode => $title) {
            sscanf($episode, 'S%dE%d', $season, $number);
            $file = array_find($this->files, static fn(array $file): bool => in_array($episode, $file['on'], true));
            $listed[] = ['id' => (int) $season * 1000 + (int) $number, 'seasonNumber' => $season, 'episodeNumber' => $number, 'title' => $title, 'airDate' => '2020-12-0' . ((int) $number % 9 + 1), 'episodeFileId' => $file['id'] ?? 0];
        }

        return $listed;
    }
}
