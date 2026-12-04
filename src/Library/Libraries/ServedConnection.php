<?php

declare(strict_types=1);

namespace App\Library\Libraries;

/**
 * A connection and the libraries it serves, named by their config.json keys.
 *
 * The keys say which connection it is across a restore, because a database built anew can give
 * one row id to another connection. The ids are this database's, and the fill records in
 * runtime.db, which no restore replaces, are kept by them.
 */
final readonly class ServedConnection
{
    /**
     * @param array<string, int> $libraries The row id of each library it serves, by its
     *                                      {@see libraryKey()}.
     * @param bool $server Whether it is a media server rather than a media manager.
     * @param array<string, list<string>>|null $paths The live paths of each library that name a
     *                                                media server, by the library's
     *                                                {@see libraryKey()}. Null for a media
     *                                                manager, and where they could not be read.
     */
    public function __construct(
        public string $key,
        public int    $id,
        public string $type,
        public array  $libraries,
        public bool   $server,
        public ?array $paths = null,
    ) {}

    /**
     * A library's name in {@see $libraries}. The prefix keeps a key of digits a string, and one
     * with no config key is named by its row id.
     */
    public static function libraryKey(string $configKey, int $id): string
    {
        return $configKey !== '' ? 'key:' . $configKey : 'id:' . $id;
    }

    /**
     * The connection as a restore parks it. The paths are left out when there are none to give.
     *
     * @return array{key: string, id: int, type: string, libraries: array<string, int>, server: bool, paths?: array<string, list<string>>}
     */
    public function toArray(): array
    {
        $row = ['key' => $this->key, 'id' => $this->id, 'type' => $this->type, 'libraries' => $this->libraries, 'server' => $this->server];

        return $this->paths === null ? $row : $row + ['paths' => $this->paths];
    }

    /** The connection {@see toArray()} wrote, or null for anything else. */
    public static function fromArray(mixed $row): ?self
    {
        if (!is_array($row) || !is_string($row['key'] ?? null) || !is_int($row['id'] ?? null) || !is_string($row['type'] ?? null)
            || !is_bool($row['server'] ?? null) || !is_array($row['libraries'] ?? null)) {
            return null;
        }
        $libraries = [];
        foreach ($row['libraries'] as $key => $id) {
            if (!is_string($key) || !is_int($id)) {
                return null;
            }
            $libraries[$key] = $id;
        }

        $paths = null;
        if (array_key_exists('paths', $row)) {
            if (!is_array($row['paths'])) {
                return null;
            }
            $paths = [];
            foreach ($row['paths'] as $key => $libraryPaths) {
                if (!is_string($key) || !is_array($libraryPaths) || array_filter($libraryPaths, is_string(...)) !== $libraryPaths) {
                    return null;
                }
                $paths[$key] = array_values($libraryPaths);
            }
        }

        return new self($row['key'], $row['id'], $row['type'], $libraries, $row['server'], $paths);
    }
}
