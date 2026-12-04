<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** A live file of the library with the episodes it holds, as the app knows them. */
final readonly class WatchFile
{
    /**
     * @param list<array<string, list<string>>> $episodes One set of provider ids per episode of the
     *        file, in the file's order. A set holds what the episode map is sure of.
     */
    public function __construct(
        public string $path,
        public int $titleId,
        public int $mediaItemId,
        public array $episodes,
    ) {}

    /**
     * The provider ids of one of the items a server splits the file into.
     *
     * A server that splits the file as the app does has one episode per item, and one that keeps
     * the file whole has all of them. Any other split says nothing.
     *
     * @return array<string, list<string>>
     */
    public function idsOfPart(int $part, int $parts): array
    {
        if ($parts === count($this->episodes)) {
            return $this->episodes[$part] ?? [];
        }

        $ids = [];
        foreach ($parts === 1 ? $this->episodes : [] as $episode) {
            foreach ($episode as $service => $values) {
                $ids[$service] = [...$ids[$service] ?? [], ...$values];
            }
        }

        return $ids;
    }

    /**
     * Which of a server's items of this file holds the episode with these ids, or null when none does.
     * One item of a file of several episodes does only when the ids are of every one, because a mark
     * of one episode is none of the others, and a server may hold an item the app does not know.
     *
     * @param array<string, list<string>> $ids
     */
    public function partOf(array $ids, int $parts): ?int
    {
        $held = array_filter($this->episodes, static fn(array $episode): bool => self::shareAnId($episode, $ids));
        $first = array_key_first($held);
        if ($first === null) {
            return null;
        }
        if ($parts === count($this->episodes)) {
            return $first;
        }

        return $parts === 1 && count($held) === count($this->episodes) ? 0 : null;
    }

    /**
     * Whether two sets name one episode. They do when some provider gives both the same id.
     *
     * @param array<string, list<string>> $a
     * @param array<string, list<string>> $b
     */
    public static function shareAnId(array $a, array $b): bool
    {
        return array_any($a, static fn(array $ids, string $service): bool => array_intersect($ids, $b[$service] ?? []) !== []);
    }

    /**
     * Whether two sets name different episodes: a provider gives both an id, and none is the same.
     *
     * @param array<string, list<string>> $a
     * @param array<string, list<string>> $b
     */
    public static function disagree(array $a, array $b): bool
    {
        return !self::shareAnId($a, $b)
            && array_any($a, static fn(array $ids, string $service): bool => $ids !== [] && ($b[$service] ?? []) !== []);
    }
}
