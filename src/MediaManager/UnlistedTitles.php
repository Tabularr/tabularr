<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The titles that media managers answered that they do not have, over one pass or over every pass
 * of a run, by the name of the connection, because another connection of the same type may have them.
 *
 * Some of them were most likely never looked for at the right place, because a missing or wrong path
 * mapping makes a manager answer that it has none of a library folder's titles, or none of any. A
 * pass notes both, and {@see connectionsWithoutAny()} and {@see foldersWithoutAny()} then say which
 * still hold once every pass of the run is counted: a connection that had a title in another pass
 * does not lack all of them, whatever the first pass found.
 *
 * A name of digits alone is an integer as an array key, so the keys of every list here are
 * `array-key`, and a reader that shows one makes it a string again.
 */
class UnlistedTitles
{
    /** What a lane's counts name the titles a connection does not have by, before the connection's name. */
    private const string COUNT = 'notListed:';

    /** The same for a connection that had none of the titles of a pass. */
    private const string NONE = 'listsNothing:';

    /** The same for a connection that had a title in a pass, or failed to answer for one. */
    private const string SOME = 'listsOthers:';

    /** What such counts name a library folder by, before the connection's name and the folder as JSON. */
    private const string FOLDER = 'folder:';

    /** @var array<array-key, int> connection name to how many titles it does not have */
    private array $counts = [];

    /** @var array<array-key, true> the connections that had none of the titles of a pass */
    private array $none = [];

    /** @var array<array-key, true> the connections that had a title in a pass, or failed to answer for one */
    private array $some = [];

    /** @var array<array-key, array<array-key, int>> connection name to library folder to how many titles it holds, none of which the connection has */
    private array $folders = [];

    /** Counts one title the connection answered that it does not have. */
    public function add(string $connection, int $titles = 1): self
    {
        $this->counts[$connection] = ($this->counts[$connection] ?? 0) + $titles;

        return $this;
    }

    /** Notes that the connection answered for every title of a pass that it does not have it. */
    public function noteNone(string $connection): self
    {
        $this->none[$connection] = true;

        return $this;
    }

    /** Notes that the connection had a title of a pass, or did not answer for one, so it does not lack every title of the run. */
    public function noteSome(string $connection): self
    {
        $this->some[$connection] = true;

        return $this;
    }

    /** Notes that the connection answered for each of the `$titles` titles of a library folder that it does not have it. */
    public function noteFolder(string $connection, string $folder, int $titles): self
    {
        $this->folders[$connection][$folder] = $titles;

        return $this;
    }

    /** Adds what another pass found. */
    public function absorb(self $other): self
    {
        foreach ($other->counts as $connection => $titles) {
            $this->add((string) $connection, $titles);
        }
        $this->none += $other->none;
        $this->some += $other->some;
        foreach ($other->folders as $connection => $folders) {
            $this->folders[$connection] = $folders + ($this->folders[$connection] ?? []);
        }

        return $this;
    }

    /** How many titles there are, over every connection. */
    public function total(): int
    {
        return array_sum($this->counts);
    }

    /** @return array<array-key, int> connection name to how many titles it does not have */
    public function byConnection(): array
    {
        return $this->counts;
    }

    /** @return array<array-key, int> each connection that has none of the titles it was asked about, with how many those were */
    public function connectionsWithoutAny(): array
    {
        return array_intersect_key($this->counts, array_diff_key($this->none, $this->some));
    }

    /**
     * The library folders of which a connection has no title, with how many titles each holds. A
     * connection that has no title at all is in {@see connectionsWithoutAny()} and not here.
     *
     * @return array<array-key, array<array-key, int>> by connection name, then by folder
     */
    public function foldersWithoutAny(): array
    {
        return array_diff_key($this->folders, $this->connectionsWithoutAny());
    }

    /** @return array<array-key, int> connection name to how many titles it does not have besides those of the two lists above */
    public function others(): array
    {
        $others = array_diff_key($this->counts, $this->connectionsWithoutAny());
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
     * {@see fromCounts()}. A connection's name may hold any character, so it ends its name there,
     * and a folder and its connection are one JSON list.
     *
     * @return array<string, int>
     */
    public function toCounts(): array
    {
        $counts = [];
        foreach ($this->counts as $connection => $titles) {
            $counts[self::COUNT . $connection] = $titles;
        }
        foreach (array_keys($this->none) as $connection) {
            $counts[self::NONE . $connection] = 1;
        }
        foreach (array_keys($this->some) as $connection) {
            $counts[self::SOME . $connection] = 1;
        }
        foreach ($this->folders as $connection => $folders) {
            foreach ($folders as $folder => $titles) {
                $name = Json::encodeValue([(string) $connection, (string) $folder]);
                if ($name !== null) {
                    $counts[self::FOLDER . $name] = $titles;
                }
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
            $count = Cast::toInt($count);
            if (str_starts_with($name, self::COUNT)) {
                $titles->add(substr($name, strlen(self::COUNT)), $count);
            } elseif (str_starts_with($name, self::NONE)) {
                $titles->noteNone(substr($name, strlen(self::NONE)));
            } elseif (str_starts_with($name, self::SOME)) {
                $titles->noteSome(substr($name, strlen(self::SOME)));
            } elseif (str_starts_with($name, self::FOLDER)) {
                $folder = Json::decodeArrayOrEmpty(substr($name, strlen(self::FOLDER)));
                if (count($folder) === 2) {
                    $titles->noteFolder(Cast::toString($folder[0] ?? ''), Cast::toString($folder[1] ?? ''), $count);
                }
            }
        }

        return $titles;
    }
}
