<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Config\SettingsRegistry;

/**
 * The change keys of the items a media server pass read, which Get Recent Changes from Managers
 * and Servers compares with the changes a later part of its run names.
 *
 * Jellyfin and Emby give a change no stamp, and key it by the item's ID and etag, which every save
 * of the item changes. A walk that keeps the key of each item it read therefore tells a change it
 * read, whose key it holds, from a save the server made after the walk passed the item, whose key
 * it does not hold, so a later part counts the first as seen and leaves the second to the next run.
 *
 * Each key is kept as a 64-bit hash, so a walk of a large library costs about 40 bytes an item,
 * and at most {@see SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT} keys are kept, about 20 MB. A
 * key past the limit is not kept, which leaves its change to the next run as if no walk had read
 * it. Two keys share a hash with a chance of about one in 2^64 for each pair, far below anything a
 * library reaches.
 */
final class MediaServerReadKeys
{
    /** @var array<int, true> */
    private array $hashes = [];

    /**
     * Keeps `$key`, unless {@see SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT} keys are kept
     * already or the key is empty.
     */
    public function note(string $key): void
    {
        if ($key === '' || count($this->hashes) >= SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT) {
            return;
        }
        $this->hashes[self::hash($key)] = true;
    }

    /** Whether a pass read the item version `$key` names. */
    public function holds(string $key): bool
    {
        return $key !== '' && isset($this->hashes[self::hash($key)]);
    }

    /** Adds the keys `$other` holds, up to {@see SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT}. */
    public function absorb(self $other): void
    {
        foreach ($other->hashes as $hash => $kept) {
            if (count($this->hashes) >= SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT) {
                return;
            }
            $this->hashes[$hash] = $kept;
        }
    }

    public function count(): int
    {
        return count($this->hashes);
    }

    private static function hash(string $key): int
    {
        $unpacked = unpack('q', hash('xxh3', $key, true));

        return is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
    }
}
