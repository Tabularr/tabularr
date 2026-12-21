<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The host names the app refused a visit under, for the Security page's notice.
 *
 * {@see HostNameGuard} records a name, and the page adds or dismisses it. It is a file under the
 * runtime directory because every FrankenPHP worker thread has its own objects. It holds the
 * {@see SettingsRegistry::REFUSED_HOST_NAMES_LIMIT} most recently refused names and counts the
 * older ones it let go, so a client that sends a new name on every request cannot grow it or keep
 * a later name off the page.
 */
final readonly class RefusedHostNames
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::REFUSED_HOST_NAMES;

    public function __construct(
        private string $path,
    ) {}

    /**
     * Records `$name` as the most recently refused. A full list lets its oldest name go and
     * counts it. A name the list holds already moves to the end, so a name still in use stays.
     */
    public function record(string $name): RefusedHostNameEntry
    {
        $entry = RefusedHostNameEntry::Known;
        $written = $this->edit(static function (array $names, int $older) use ($name, &$entry): ?array {
            if ($name === '') {
                return null;
            }
            if (in_array($name, $names, true)) {
                if ($names[array_key_last($names)] === $name) {
                    return null;
                }

                return [[...array_values(array_diff($names, [$name])), $name], $older];
            }
            $names[] = $name;
            $entry = RefusedHostNameEntry::Added;
            if (count($names) > SettingsRegistry::REFUSED_HOST_NAMES_LIMIT) {
                $names = array_slice($names, -SettingsRegistry::REFUSED_HOST_NAMES_LIMIT);
                $entry = RefusedHostNameEntry::AddedPastLimit;
                $older++;
            }

            return [$names, $older];
        });

        return $written ? $entry : RefusedHostNameEntry::Known;
    }

    /** Removes `$name`, and answers whether the list held it. An emptied list counts no older names. */
    public function forget(string $name): bool
    {
        return $this->edit(static function (array $names, int $older) use ($name): ?array {
            if (!in_array($name, $names, true)) {
                return null;
            }
            $names = array_values(array_diff($names, [$name]));

            return [$names, $names === [] ? 0 : $older];
        });
    }

    /**
     * The names recorded, oldest first.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return $this->read()[0];
    }

    /** How many older refused names the list let go to make room, since it was last empty. */
    public function olderCount(): int
    {
        return $this->read()[1];
    }

    /** @return array{list<string>, int} */
    private function read(): array
    {
        $raw = @file_get_contents($this->path);

        return $raw === false ? [[], 0] : self::decode($raw);
    }

    /**
     * Applies `$change` to the list and the older count under an exclusive lock. A change that
     * returns null writes nothing. A list that cannot be read or written costs the notice, never
     * the request.
     *
     * @param \Closure(list<string>, int): (array{list<string>, int}|null) $change
     */
    private function edit(\Closure $change): bool
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0775, true);
        }
        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            $raw = stream_get_contents($handle);
            [$names, $older] = self::decode($raw === false ? '' : $raw);
            $changed = $change($names, $older);
            if ($changed === null) {
                return false;
            }
            $encoded = Json::encodeValue(['names' => $changed[0], 'older' => $changed[1]]);
            if ($encoded === null) {
                return false;
            }
            ftruncate($handle, 0);
            rewind($handle);

            return fwrite($handle, $encoded) !== false;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{list<string>, int} */
    private static function decode(string $raw): array
    {
        $document = Json::decodeObjectOrEmpty($raw);
        $names = [];
        foreach (Cast::toList($document['names'] ?? []) as $name) {
            $name = Cast::toString($name);
            if (AppHostNames::isHostName($name)) {
                $names[] = $name;
            }
        }

        return [array_values(array_unique($names)), max(0, Cast::toInt($document['older'] ?? 0))];
    }
}
