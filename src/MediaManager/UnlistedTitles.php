<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The titles that media managers answered that they do not have, over one pass or over every pass
 * of a run, by the name of the connection and the library folder each title lies in, because
 * another connection of the same type may have them.
 *
 * Some of them were most likely never looked for at the right place, because a missing or wrong path
 * mapping makes a manager answer that it has none of a library folder's titles, or none of any. A
 * pass notes both, and {@see connectionsWithoutAny()} and {@see foldersWithoutAny()} then say which
 * still hold once every pass of the run is counted: a connection that had a title in another pass
 * does not lack all of them, and a library folder in which another pass found a title is not one
 * the connection has none of. A pass also notes how many of such titles the manager holds under
 * another path, and which, because the manager's own list proves the mapping wrong for those.
 *
 * Each title is counted in its library folder, so a folder named in one pass and the titles a
 * later pass found in the same folder are counted together, and no title of a named folder is
 * said to be in another one.
 *
 * A name of digits alone is an integer as an array key, so the keys of every list here are
 * `array-key`, and a reader that shows one makes it a string again.
 */
class UnlistedTitles
{
    /** What a lane's counts name the titles a connection does not have by, before the connection and the folder as JSON. */
    private const string COUNT = 'notListed:';

    /** The same for a connection that had none of the titles of a pass. */
    private const string NONE = 'listsNothing:';

    /** The same for a connection that had a title in a pass, or failed to answer for one, and the library folder it lies in. */
    private const string SOME = 'listsOthers:';

    /** What such counts name a library folder by of which the connection has none, before the connection and the folder as JSON. */
    private const string FOLDER = 'folder:';

    /** The same for the titles the connection holds under another path, before the connection, the folder, and those paths as JSON. */
    private const string ELSEWHERE = 'elsewhere:';

    /** @var array<array-key, array<array-key, int>> connection name to library folder to how many titles there it does not have */
    private array $counts = [];

    /** @var array<array-key, true> the connections that had none of the titles of a pass */
    private array $none = [];

    /** @var array<array-key, array<array-key, true>> the connections that had a title in a pass, or failed to answer for one, with the library folders those lie in */
    private array $some = [];

    /** @var array<array-key, array<array-key, true>> connection name to the library folders a pass found it has none of */
    private array $folders = [];

    /** @var array<array-key, array<array-key, array{int, array<string, true>}>> connection name to library folder, '' for every folder, to how many titles it holds under another path, and those paths */
    private array $elsewhere = [];

    /** Counts titles of a library folder, '' for none, that the connection answered it does not have. */
    public function add(string $connection, int $titles = 1, string $folder = ''): self
    {
        $this->counts[$connection][$folder] = ($this->counts[$connection][$folder] ?? 0) + $titles;

        return $this;
    }

    /** Notes that the connection answered for every title of a pass that it does not have it. */
    public function noteNone(string $connection): self
    {
        $this->none[$connection] = true;

        return $this;
    }

    /**
     * Notes that the connection had a title of a pass, or did not answer for one, in each of these
     * library folders, so it lacks neither every title of the run nor every title of those folders.
     */
    public function noteSome(string $connection, string ...$folders): self
    {
        $this->some[$connection] ??= [];
        foreach ($folders as $folder) {
            $this->some[$connection][$folder] = true;
        }

        return $this;
    }

    /** Notes that the connection answered for every title of a library folder that it does not have it. */
    public function noteFolder(string $connection, string $folder): self
    {
        $this->folders[$connection][$folder] = true;

        return $this;
    }

    /**
     * Notes that the connection holds `$titles` of the titles of a library folder, or of every
     * title it was asked about where `$folder` is '', under the paths `$at` of its own.
     *
     * @param list<string> $at
     */
    public function noteElsewhere(string $connection, string $folder, int $titles, array $at): self
    {
        [$held, $paths] = $this->elsewhere[$connection][$folder] ?? [0, []];
        $this->elsewhere[$connection][$folder] = [$held + $titles, $paths + array_fill_keys($at, true)];

        return $this;
    }

    /** Adds what another pass found. */
    public function absorb(self $other): self
    {
        foreach ($other->counts as $connection => $folders) {
            foreach ($folders as $folder => $titles) {
                $this->add((string) $connection, $titles, (string) $folder);
            }
        }
        $this->none += $other->none;
        foreach ($other->some as $connection => $folders) {
            $this->noteSome((string) $connection, ...array_map(strval(...), array_keys($folders)));
        }
        foreach ($other->folders as $connection => $folders) {
            $this->folders[$connection] = ($this->folders[$connection] ?? []) + $folders;
        }
        foreach ($other->elsewhere as $connection => $folders) {
            foreach ($folders as $folder => [$titles, $at]) {
                $this->noteElsewhere((string) $connection, (string) $folder, $titles, array_map(strval(...), array_keys($at)));
            }
        }

        return $this;
    }

    /** How many titles there are, over every connection. */
    public function total(): int
    {
        return array_sum($this->byConnection());
    }

    /** @return array<array-key, int> connection name to how many titles it does not have */
    public function byConnection(): array
    {
        return array_map(array_sum(...), $this->counts);
    }

    /** @return array<array-key, int> each connection that has none of the titles it was asked about, with how many those were */
    public function connectionsWithoutAny(): array
    {
        return array_intersect_key($this->byConnection(), array_diff_key($this->none, $this->some));
    }

    /**
     * The library folders of which a connection has no title, with how many titles each holds. A
     * connection that has no title at all is in {@see connectionsWithoutAny()} and not here.
     *
     * @return array<array-key, array<array-key, int>> by connection name, then by folder
     */
    public function foldersWithoutAny(): array
    {
        $named = [];
        foreach (array_diff_key($this->folders, $this->connectionsWithoutAny()) as $connection => $folders) {
            foreach (array_diff_key($folders, $this->some[$connection] ?? []) as $folder => $marked) {
                $titles = $this->counts[$connection][$folder] ?? 0;
                if ($titles > 0) {
                    $named[$connection][$folder] = $titles;
                }
            }
        }

        return $named;
    }

    /**
     * How many of the titles of a library folder {@see foldersWithoutAny()} names, or of a
     * connection {@see connectionsWithoutAny()} names where `$folder` is '', the connection holds
     * under another path, and those paths of its own, sorted. Null where it holds none there.
     *
     * @return array{int, list<string>}|null
     */
    public function elsewhere(string $connection, string $folder = ''): ?array
    {
        $found = $this->elsewhere[$connection][$folder] ?? null;
        if ($found === null || $found[0] < 1) {
            return null;
        }
        $at = array_map(strval(...), array_keys($found[1]));
        sort($at);

        return [$found[0], $at];
    }

    /** @return array<array-key, int> connection name to how many titles it does not have besides those of the two lists above */
    public function others(): array
    {
        $others = array_diff_key($this->byConnection(), $this->connectionsWithoutAny());
        foreach ($this->foldersWithoutAny() as $connection => $folders) {
            $others[$connection] = ($others[$connection] ?? 0) - array_sum($folders);
        }

        return array_filter($others, static fn(int $titles): bool => $titles > 0);
    }

    /** Whether a connection has none of the titles of the run or of a library folder, which a missing or wrong path mapping is the usual cause of. */
    public function hintsAtAPathMapping(): bool
    {
        return $this->connectionsWithoutAny() !== [] || $this->foldersWithoutAny() !== [];
    }

    /**
     * These titles as the counts a lane's summary carries, which are numbers by name, see
     * {@see fromCounts()}. A connection's name and a folder may hold any character, so each name
     * holds them as one JSON list after its prefix.
     *
     * @return array<string, int>
     */
    public function toCounts(): array
    {
        $counts = [];
        $put = static function (string $prefix, array $names, int $value) use (&$counts): void {
            $name = Json::encodeValue(array_map(Cast::toString(...), $names), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($name !== null) {
                $counts[$prefix . $name] = $value;
            }
        };
        foreach ($this->counts as $connection => $folders) {
            foreach ($folders as $folder => $titles) {
                $put(self::COUNT, [$connection, $folder], $titles);
            }
        }
        foreach (array_keys($this->none) as $connection) {
            $put(self::NONE, [$connection], 1);
        }
        foreach ($this->some as $connection => $folders) {
            $put(self::SOME, [$connection], 1);
            foreach (array_keys($folders) as $folder) {
                $put(self::SOME, [$connection, $folder], 1);
            }
        }
        foreach ($this->folders as $connection => $folders) {
            foreach (array_keys($folders) as $folder) {
                $put(self::FOLDER, [$connection, $folder], 1);
            }
        }
        foreach ($this->elsewhere as $connection => $folders) {
            foreach ($folders as $folder => [$titles, $at]) {
                $put(self::ELSEWHERE, [$connection, $folder, ...array_keys($at)], $titles);
            }
        }

        return $counts;
    }

    /**
     * The titles {@see toCounts()} wrote among the counts of a lane or of a saved pass. A value of
     * another shape is none of them.
     */
    public static function fromCounts(mixed $counts): self
    {
        $titles = new self();
        foreach (is_array($counts) ? $counts : [] as $name => $count) {
            $name = (string) $name;
            $prefix = array_find([self::COUNT, self::NONE, self::SOME, self::FOLDER, self::ELSEWHERE], static fn(string $prefix): bool => str_starts_with($name, $prefix));
            if ($prefix === null) {
                continue;
            }
            $names = array_map(Cast::toString(...), array_values(Json::decodeArrayOrEmpty(substr($name, strlen($prefix)))));
            $count = Cast::toInt($count);
            match (true) {
                $prefix === self::COUNT && count($names) === 2 => $titles->add($names[0], $count, $names[1]),
                $prefix === self::NONE && count($names) === 1 => $titles->noteNone($names[0]),
                $prefix === self::SOME && count($names) === 1 => $titles->noteSome($names[0]),
                $prefix === self::SOME && count($names) === 2 => $titles->noteSome($names[0], $names[1]),
                $prefix === self::FOLDER && count($names) === 2 => $titles->noteFolder($names[0], $names[1]),
                $prefix === self::ELSEWHERE && count($names) >= 3 => $titles->noteElsewhere($names[0], $names[1], $count, array_slice($names, 2)),
                default => null,
            };
        }

        return $titles;
    }
}
