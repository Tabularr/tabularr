<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

use App\Config\Model\PathMapper;
use App\Core\Utils\ListWords;
use App\MediaServer\WatchHistory\WatchFileParts;
use App\MediaServer\WatchHistory\WatchItem;

/**
 * The series of one answer of a media server that two of its libraries show in two episode orders:
 * among the files both libraries list, the key the server keeps an episode's marks under stands at
 * one file in a library and at another file in the other. A key that is an item's own id is shared
 * with no other item, and files only one library lists, such as a second copy of an episode in a
 * library of its own, are left out.
 */
final readonly class LibrariesInTwoOrders
{
    /**
     * @param list<string> $seriesIds The server's ids of the series that libraries show in two orders, one per library.
     * @param list<string> $libraryIds The libraries that hold those series.
     * @param list<string> $titles The names of those series, each once.
     * @param list<array{string, string}> $pairs The libraries that disagree, two at a time.
     * @param array<string, list<string>> $showing The libraries that show each episode of those series, by its key.
     */
    private function __construct(
        public array $seriesIds,
        public array $libraryIds,
        public array $titles,
        private array $pairs,
        private array $showing,
    ) {}

    /** @param array<array-key, list<WatchItem>> $bySeries the episodes of each series, by the server's id of the series */
    public static function of(array $bySeries, PathMapper $mapper): self
    {
        /** @var array<string, array<string, array<string, true>>> $held paths by library and by key */
        $held = [];
        /** @var array<string, array<string, true>> $listed paths by library */
        $listed = [];
        /** @var array<string, array<string, array<string, true>>> $seriesOf series by library and by key */
        $seriesOf = [];
        foreach ($bySeries as $seriesId => $items) {
            foreach ($items as $item) {
                foreach (WatchFileParts::localPaths($item, $mapper) as $path) {
                    $listed[$item->libraryId][$path] = true;
                    if ($item->stateKey !== $item->remoteId) {
                        $held[$item->libraryId][$item->stateKey][$path] = true;
                        $seriesOf[$item->libraryId][$item->stateKey][(string) $seriesId] = true;
                    }
                }
            }
        }
        $split = [];
        $pairs = [];
        $libraries = array_map(strval(...), array_keys($held));
        foreach ($libraries as $at => $one) {
            foreach (array_slice($libraries, $at + 1) as $other) {
                $both = array_intersect_key($listed[$one], $listed[$other]);
                foreach ($held[$one] as $key => $paths) {
                    $here = array_keys(array_intersect_key($paths, $both));
                    $there = array_keys(array_intersect_key($held[$other][$key] ?? [], $both));
                    sort($here);
                    sort($there);
                    if ($here !== [] && $there !== [] && $here !== $there) {
                        $split += $seriesOf[$one][$key] + $seriesOf[$other][$key];
                        $pairs[$one . "\0" . $other] = [$one, $other];
                    }
                }
            }
        }
        $seriesIds = array_map(strval(...), array_keys($split));
        $libraryIds = [];
        $titles = [];
        $showing = [];
        foreach ($seriesIds as $seriesId) {
            foreach ($bySeries[$seriesId] ?? [] as $item) {
                $libraryIds[$item->libraryId] = true;
                $titles[$item->title] = true;
                if ($item->paths !== []) {
                    $showing[$item->stateKey][$item->libraryId] = true;
                }
            }
        }

        return new self(
            $seriesIds,
            array_map(strval(...), array_keys($libraryIds)),
            array_map(strval(...), array_keys($titles)),
            array_values($pairs),
            array_map(static fn(array $ids): array => array_map(strval(...), array_keys($ids)), $showing),
        );
    }

    /**
     * The libraries that show the episode of this key, none where no library shows it.
     *
     * @return list<string>
     */
    public function librariesShowing(string $key): array
    {
        return $this->showing[$key] ?? [];
    }

    /**
     * Which library shows the series in which order, as a sentence says it after the series' names:
     * the one library that differs from the others where there is one, else each of them.
     *
     * @param callable(string): string $name A library's name by its id.
     */
    public function orders(callable $name): string
    {
        $classes = [];
        foreach ($this->libraryIds as $library) {
            $joined = false;
            foreach ($classes as $at => $members) {
                if (!array_any($members, fn(string $member): bool => $this->disagree($library, $member))) {
                    $classes[$at][] = $library;
                    $joined = true;
                    break;
                }
            }
            if (!$joined) {
                $classes[] = [$library];
            }
        }
        if (count($classes) === 2 && count($classes[0]) === 1 && count($classes[1]) === 1) {
            return sprintf('in one episode order in the library %s and in another in the library %s', $name($classes[0][0]), $name($classes[1][0]));
        }
        $alone = array_values(array_filter($classes, static fn(array $members): bool => count($members) === 1));
        if (count($classes) === 2 && count($alone) === 1) {
            $others = $classes[0] === $alone[0] ? $classes[1] : $classes[0];

            return sprintf('in another episode order in the library %s than in the libraries %s', $name($alone[0][0]), ListWords::joined(self::named($others, $name)));
        }

        return sprintf('in different episode orders in the libraries %s', ListWords::joined(self::named($this->libraryIds, $name)));
    }

    /**
     * @param list<string> $libraryIds
     * @param callable(string): string $name
     * @return list<string>
     */
    private static function named(array $libraryIds, callable $name): array
    {
        return array_map(static fn(string $id): string => $name($id), $libraryIds);
    }

    private function disagree(string $one, string $other): bool
    {
        return array_any($this->pairs, static fn(array $pair): bool => $pair === [$one, $other] || $pair === [$other, $one]);
    }
}
