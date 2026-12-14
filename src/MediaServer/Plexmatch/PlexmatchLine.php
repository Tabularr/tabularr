<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;

/** One episode line: the file, by its path in the series folder, and the episode Plex is told it holds. */
final readonly class PlexmatchLine
{
    public function __construct(public string $path, public int $season, public int $episode) {}

    /** The line as Plex reads it. */
    public function text(): string
    {
        return 'ep: ' . EpisodeCode::plexmatch($this->season, $this->episode) . ': ' . $this->path;
    }

    /** The season and the number as one comparable value. */
    public function place(): string
    {
        return $this->season . ':' . $this->episode;
    }

    /** The same file at another number, one that does not read leaving the line as it is. */
    public function numbered(string $place): self
    {
        return preg_match('/\A(\d{1,5}):(\d{1,5})\z/', $place, $numbers) === 1 ? new self($this->path, (int) $numbers[1], (int) $numbers[2]) : $this;
    }

    public function at(string $path): self
    {
        return new self($path, $this->season, $this->episode);
    }

    /**
     * The lines once a file, or a folder of files, is at another path below the series folder.
     *
     * @param list<self> $lines
     * @param string $new '' for a file that left the series folder.
     * @return list<self>
     */
    public static function moved(array $lines, string $old, string $new): array
    {
        $moved = [];
        foreach ($lines as $line) {
            $rest = match (true) {
                $line->path === $old                     => '',
                str_starts_with($line->path, $old . '/') => substr($line->path, strlen($old)),
                default                                  => null,
            };
            if ($rest === null || $old === '') {
                $moved[] = $line;
            } elseif ($new !== '') {
                $moved[] = $line->at($new . $rest);
            }
        }
        usort($moved, static fn(self $a, self $b): int => strnatcmp($a->path, $b->path));

        return $moved;
    }

    /** @param list<self> $lines */
    public static function toJson(array $lines): string
    {
        return Json::encodeStored(array_map(static fn(self $line): array => [$line->path, $line->season, $line->episode], $lines)) ?? '[]';
    }

    /** @return list<self> */
    public static function fromJson(string $json): array
    {
        $lines = [];
        foreach (Json::decodeStoredArrayOrEmpty($json) as $row) {
            if (is_array($row) && is_string($row[0] ?? null) && is_int($row[1] ?? null) && is_int($row[2] ?? null)) {
                $lines[] = new self($row[0], $row[1], $row[2]);
            }
        }

        return $lines;
    }
}
