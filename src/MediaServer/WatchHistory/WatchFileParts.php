<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Config\Model\PathMapper;
use App\Core\Utils\PathNormalizer;

/**
 * Which items a media server keeps for each file, in the order of their numbers.
 *
 * Plex makes one item of every episode a file holds, so a file name alone does not find one.
 */
final readonly class WatchFileParts
{
    /** @param array<string, list<WatchItem>> $byPath items by the file as this app spells it */
    private function __construct(private array $byPath) {}

    /** @param list<WatchItem> $items */
    public static function of(array $items, PathMapper $mapper): self
    {
        $byPath = [];
        foreach ($items as $item) {
            foreach (self::localPaths($item, $mapper) as $path) {
                $byPath[$path][$item->remoteId] = $item;
            }
        }

        return new self(array_map(static function (array $held): array {
            usort($held, static fn(WatchItem $a, WatchItem $b): int => [$a->season, $a->episode, $a->remoteId] <=> [$b->season, $b->episode, $b->remoteId]);

            return $held;
        }, $byPath));
    }

    /** @return list<string> an item's files as this app spells them */
    public static function localPaths(WatchItem $item, PathMapper $mapper): array
    {
        return array_values(array_unique(array_map(
            PathNormalizer::normalize(...),
            array_filter(array_map($mapper->toLocal(...), $item->paths), is_string(...)),
        )));
    }

    /** @return list<WatchItem> */
    public function at(string $path): array
    {
        return $this->byPath[$path] ?? [];
    }

    /** @return array{int, int} the item's place among the items of the file, and how many there are */
    public function placeOf(WatchItem $item, string $path): array
    {
        $held = $this->at($path);
        $place = array_find_key($held, static fn(WatchItem $other): bool => $other->remoteId === $item->remoteId);

        return [$place ?? 0, max(1, count($held))];
    }
}
